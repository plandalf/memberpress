<?php

defined('ABSPATH') || exit(1);

use Plandalf_Test as T;

/** @param array<string, mixed> $attributes */
function plandalf_test_coupon(string $code, array $attributes = []): MeprCoupon
{
    $coupon = new MeprCoupon;
    $coupon->post_title = $code;
    $coupon->post_status = $attributes['post_status'] ?? 'publish';
    $coupon->discount_type = 'percent';
    $coupon->discount_amount = 20;
    $coupon->discount_mode = 'standard';
    foreach ($attributes as $key => $value) {
        if ($key !== 'post_status') {
            $coupon->{$key} = $value;
        }
    }
    $coupon->store();

    return new MeprCoupon($coupon->ID);
}

/** Fake Plandalf's discounts endpoint; returns the POSTed bodies. */
function plandalf_test_discounts_api(int $status = 200): void
{
    T::route('/api/v1/discounts', function (array $args, $body) use ($status) {
        if (($args['method'] ?? 'GET') === 'DELETE') {
            return [200, ['ok' => true]];
        }

        return $status === 200
            ? [200, ['id' => 77, 'code' => $body['code'], 'links' => [$body['link']]]]
            : [$status, ['message' => 'Another Plandalf coupon already uses the code '.$body['code'].'.']];
    });
}

/** @return array<int, array<string, mixed>> */
function plandalf_test_discount_requests(string $method = 'POST'): array
{
    return array_values(array_filter(
        T::$requests,
        static fn ($r) => str_contains($r['url'], '/api/v1/discounts') && $r['method'] === $method
    ));
}

T::add('coupons: a percent coupon syncs scoped to the prices that grant its memberships', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold, 501);
    $silver = T::membership('Silver', 19);
    T::linked($silver, 601);
    $unlinked = T::membership('Bronze', 9);

    $coupon = plandalf_test_coupon('SAVE20', ['valid_products' => [$gold->ID, $silver->ID, $unlinked->ID], 'usage_amount' => 50]);
    Plandalf_Mepr_Coupons::sync($coupon);

    $sent = plandalf_test_discount_requests();
    T::same(1, count($sent), 'one push');
    $body = $sent[0]['body'];
    T::same('SAVE20', $body['code']);
    T::same('percent', $body['discount_type']);
    T::same(20, (int) $body['percent_off']);
    T::same('forever', $body['frequency']);
    T::same([501, 601], $body['limited_price_ids']);
    T::same(50, $body['usage_limit']);
    T::same('active', $body['status']);
    T::same('memberpress', $body['link']['system']);
    T::same('coupon', $body['link']['external_type']);
    T::same((string) $coupon->ID, $body['link']['external_id']);
    T::same(Plandalf_Mepr_Links::site(), $body['link']['site']);

    $state = Plandalf_Mepr_Coupons::state($coupon->ID);
    T::same('synced', $state['state']);
    T::same(77, $state['id']);
    T::same('SAVE20', $state['code']);
});

T::add('coupons: a dollar coupon on the first payment only becomes a fixed one-time discount', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold);

    $coupon = plandalf_test_coupon('WELCOME10', [
        'valid_products' => [$gold->ID],
        'discount_mode' => 'first-payment',
        'discount_amount' => 0,
        'first_payment_discount_type' => 'dollar',
        'first_payment_discount_amount' => 10,
        'usage_per_user_count' => 1,
        'should_expire' => true,
        'expires_on' => time() + DAY_IN_SECONDS,
    ]);
    Plandalf_Mepr_Coupons::sync($coupon);

    $body = plandalf_test_discount_requests()[0]['body'];
    T::same('fixed', $body['discount_type']);
    T::same(1000, $body['amount_off_cents']);
    T::same(strtolower((string) MeprOptions::fetch()->currency_code), $body['currency']);
    T::same('once', $body['frequency']);
    T::false($body['reusable'], 'one use per member');
    T::true(! empty($body['expires_at']), 'expiry sent');
});

T::add('coupons: coupons Plandalf can\'t express stay out of Plandalf, with the reason', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold);

    $cases = [
        'trial' => plandalf_test_coupon('TRIAL', ['valid_products' => [$gold->ID], 'discount_mode' => 'trial-override', 'trial_days' => 14]),
        'split' => plandalf_test_coupon('SPLIT', [
            'valid_products' => [$gold->ID], 'discount_mode' => 'first-payment',
            'first_payment_discount_type' => 'percent', 'first_payment_discount_amount' => 50,
        ]),
        'unlinked' => plandalf_test_coupon('NOLINK', ['valid_products' => [T::membership('Bronze', 9)->ID]]),
        'zero' => plandalf_test_coupon('ZERO', ['valid_products' => [$gold->ID], 'discount_amount' => 0]),
    ];

    foreach ($cases as $name => $coupon) {
        Plandalf_Mepr_Coupons::sync($coupon);
        $state = Plandalf_Mepr_Coupons::state($coupon->ID);
        T::same('off', $state['state'], $name);
        T::true($state['unsupported'] ?? false, $name);
        T::same('MemberPress only', Plandalf_Mepr_Coupons::describe($coupon->ID)[0], $name);
    }
    T::same([], plandalf_test_discount_requests(), 'nothing pushed');
});

T::add('coupons: trashing a synced coupon switches it off in Plandalf', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold);
    $coupon = plandalf_test_coupon('SAVE20', ['valid_products' => [$gold->ID]]);
    Plandalf_Mepr_Coupons::sync($coupon);

    wp_trash_post($coupon->ID);

    $deletes = plandalf_test_discount_requests('DELETE');
    T::same(1, count($deletes), 'one delete');
    T::contains('/api/v1/discounts/SAVE20', $deletes[0]['url']);
    T::same('off', Plandalf_Mepr_Coupons::state($coupon->ID)['state']);
});

T::add('coupons: expired, used up and future coupons are not pushed', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold);

    $expired = plandalf_test_coupon('OLD', ['valid_products' => [$gold->ID], 'should_expire' => true, 'expires_on' => time() - 60]);
    $used = plandalf_test_coupon('USED', ['valid_products' => [$gold->ID], 'usage_amount' => 2, 'usage_count' => 2]);
    $future = plandalf_test_coupon('SOON', ['valid_products' => [$gold->ID], 'should_start' => true, 'starts_on' => time() + DAY_IN_SECONDS]);

    foreach ([$expired, $used, $future] as $coupon) {
        Plandalf_Mepr_Coupons::sync($coupon);
        T::same('off', Plandalf_Mepr_Coupons::state($coupon->ID)['state'], get_the_title($coupon->ID));
    }
    T::same([], plandalf_test_discount_requests('POST'));
    T::same([], plandalf_test_discount_requests('DELETE'), 'never synced, nothing to switch off');
});

T::add('coupons: a refused code is recorded as a failed sync', function () {
    T::connect();
    plandalf_test_discounts_api(422);
    $gold = T::membership('Gold', 29);
    T::linked($gold);
    $coupon = plandalf_test_coupon('TAKEN', ['valid_products' => [$gold->ID]]);

    Plandalf_Mepr_Coupons::sync($coupon);

    $state = Plandalf_Mepr_Coupons::state($coupon->ID);
    T::same('error', $state['state']);
    T::contains('already uses the code TAKEN', $state['message']);
});

T::add('coupons: sync all counts what works, what is off and what failed', function () {
    T::connect();
    plandalf_test_discounts_api();
    $gold = T::membership('Gold', 29);
    T::linked($gold);
    plandalf_test_coupon('ONE', ['valid_products' => [$gold->ID]]);
    plandalf_test_coupon('TWO', ['valid_products' => [$gold->ID], 'discount_amount' => 5]);
    plandalf_test_coupon('DRAFTED', ['valid_products' => [$gold->ID], 'post_status' => 'draft']);

    $result = Plandalf_Mepr_Coupons::sync_all();

    T::true($result['synced'] >= 2, 'synced');
    T::true($result['off'] >= 1, 'drafted is off');
    T::same(0, $result['failed']);
});

T::add('coupons: nothing syncs while the site is not connected', function () {
    Plandalf_Mepr_Settings::update(['oauth' => [], 'organization' => []]);
    $coupon = plandalf_test_coupon('SAVE20');
    Plandalf_Mepr_Coupons::sync($coupon);

    T::same([], T::$requests);
    T::same([], Plandalf_Mepr_Coupons::state($coupon->ID));
});

T::add('coupons: the Plandalf column survives MemberPress rebuilding the coupon columns', function () {
    $columns = apply_filters('manage_edit-'.MeprCoupon::$cpt.'_columns', ['cb' => '', 'title' => 'Title']);

    T::true(isset($columns['coupon-discount']), 'MemberPress columns present');
    T::same('Plandalf', $columns[Plandalf_Mepr_Coupons::COLUMN] ?? null);
});
