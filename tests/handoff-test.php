<?php

defined('ABSPATH') || exit(1);

use Plandalf_Test as T;

function handoff_status(array $invoice, ?string $ref = null, ?string $number = null): array
{
    $request = new WP_REST_Request('GET', '/plandalf/v1/purchase-status');
    $request->set_param('invoice', $number ?? $invoice['number']);
    if ($ref !== '') {
        $request->set_param('ref', $ref ?? $invoice['id']);
    }

    return Plandalf_Mepr_Events::purchase_status($request)->get_data();
}

function handoff_buy(MeprProduct $membership, array $overrides = []): array
{
    $invoice = T::invoice($membership, $overrides);
    T::same('applied', T::deliver(T::event('invoice.paid', $invoice))->get_data()['status']);

    return $invoice;
}

T::add('handoff: without the private id the endpoint says nothing about an invoice', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    wp_set_current_user(0);

    T::same(['applied' => false], handoff_status($invoice, ''), 'no ref');
    T::same(['applied' => false], handoff_status($invoice, '01JWRONGWRONGWRONGWRONGWRO'), 'wrong ref');
    T::same(['applied' => false], handoff_status($invoice, null, 'INV-00000'), 'ref for a different invoice number');
});

T::add('handoff: a new buyer sets a password once, then is sent to log in', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29, 'months', ['access_url' => home_url('/intake/')]));
    wp_set_current_user(0);

    T::contains('action=reset_password', handoff_status($invoice)['set_password_url'] ?? '');
    $again = handoff_status($invoice);
    T::false(isset($again['set_password_url']), 'link handed out once');
    T::contains('redirect_to='.rawurlencode(home_url('/intake/')), $again['login_url'] ?? '');
});

T::add('handoff: an existing member who is signed out is sent to log in, never logged in', function () {
    T::connect();
    self_user('member@example.com');
    $invoice = handoff_buy(T::membership('Gold', 29, 'months', ['access_url' => home_url('/intake/')]), ['customer' => ['email' => 'member@example.com']]);
    wp_set_current_user(0);

    $status = handoff_status($invoice);
    T::false(isset($status['set_password_url']));
    T::false(isset($status['next_url']));
    T::contains('redirect_to='.rawurlencode(home_url('/intake/')), $status['login_url'] ?? '');
    T::same(0, get_current_user_id(), 'still signed out');
});

T::add('handoff: the signed-in buyer goes straight to the Access URL', function () {
    T::connect();
    $id = self_user('member2@example.com');
    $invoice = handoff_buy(T::membership('Gold', 29, 'months', ['access_url' => home_url('/intake/')]), ['customer' => ['email' => 'member2@example.com']]);
    wp_set_current_user($id);

    T::same(['applied' => true, 'next_url' => home_url('/intake/')], handoff_status($invoice));
});

T::add('handoff: an off-site Access URL falls back to the account page', function () {
    T::connect();
    $id = self_user('member3@example.com');
    $invoice = handoff_buy(T::membership('Gold', 29, 'months', ['access_url' => 'https://evil.example/phish']), ['customer' => ['email' => 'member3@example.com']]);
    wp_set_current_user($id);

    $next = handoff_status($invoice)['next_url'] ?? '';
    T::false(str_contains($next, 'evil.example'), 'never redirects off-site');
});

T::add('handoff: a renewal is not a handoff', function () {
    T::connect();
    $membership = T::membership('Gold', 29);
    $first = handoff_buy($membership);
    $renewal = T::invoice($membership, ['billing_reason' => 'subscription_cycle', 'customer' => $first['customer'], 'subscription' => $first['subscription']]);
    T::deliver(T::event('invoice.paid', $renewal));
    wp_set_current_user(0);

    T::same(['applied' => false], handoff_status($renewal));
});

T::add('handoff: signed in as someone else, a fresh account from this purchase can be claimed', function () {
    T::connect();
    $me = self_user('signed-in@example.com');
    wp_set_current_user(0);
    $invoice = handoff_buy(T::membership('Gold', 29, 'months', ['access_url' => home_url('/intake/')]), ['customer' => ['email' => 'typo@example.com']]);
    $fresh = get_user_by('email', 'typo@example.com');
    T::true($fresh instanceof WP_User, 'checkout made a fresh account');
    wp_set_current_user($me);

    T::same(['applied' => true, 'claim' => true], handoff_status($invoice));

    $result = Plandalf_Mepr_Handoff::claim($invoice['id'], wp_get_current_user());
    T::same(home_url('/intake/'), $result);
    T::false(get_userdata($fresh->ID), 'fresh account deleted');
    T::same(2, count(T::transactions($me)), 'payment and subscription confirmation now on the signed-in account');
    T::same($me, (int) MeprSubscription::get_one_by_subscr_id($invoice['subscription']['id'])->user_id, 'subscription moved');
    T::same(1, count(T::mail_to('signed-in@example.com')), 'signed-in account told');
    T::true((bool) array_filter(T::mail_to('typo@example.com'), fn ($m) => str_contains($m['subject'], 'moved')), 'checkout email told');
    T::same(['applied' => true, 'next_url' => home_url('/intake/')], handoff_status($invoice), 'now theirs');
    T::same(1, did_action('plandalf_mepr_claimed'), 'sites can react to the move');
});

T::add('handoff: an account already in use can never be claimed', function () {
    T::connect();
    $owner = self_user('owner@example.com');
    $invoice = handoff_buy(T::membership('Gold', 29), ['customer' => ['email' => 'owner@example.com']]);
    $before = count(T::transactions($owner));
    $attacker = self_user('attacker@example.com');
    wp_set_current_user($attacker);

    $status = handoff_status($invoice);
    T::false(isset($status['claim']), 'no claim offered');
    T::contains('action=logout&redirect_to=', $status['switch_url'] ?? '');
    T::true(is_wp_error(Plandalf_Mepr_Handoff::claim($invoice['id'], wp_get_current_user())), 'claim refused');
    T::same($before, count(T::transactions($owner)), 'purchase untouched');
});

T::add('handoff: a fresh account that already chose a password can no longer be claimed', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    $fresh = get_user_by('email', $invoice['customer']['email']);
    delete_user_meta($fresh->ID, Plandalf_Mepr_Password_Setup::META_REDIRECT);
    wp_set_current_user(self_user('someone-else@example.com'));

    T::true(is_wp_error(Plandalf_Mepr_Handoff::claim($invoice['id'], wp_get_current_user())));
    T::true(get_userdata($fresh->ID) instanceof WP_User, 'account kept');
});

T::add('handoff: the claim endpoint needs a signed-in user and the private id', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    wp_set_current_user(self_user('claimer@example.com'));

    $request = new WP_REST_Request('POST', '/plandalf/v1/claim-purchase');
    $request->set_param('ref', '01JWRONGWRONGWRONGWRONGWRO');
    T::same(409, Plandalf_Mepr_Handoff::claim_request($request)->get_status(), 'wrong ref refused');

    wp_set_current_user(0);
    $routes = rest_get_server()->get_routes();
    $permission = $routes['/plandalf/v1/claim-purchase'][0]['permission_callback'];
    T::false($permission(), 'signed-out requests refused');
});

T::add('handoff: purchase-status is rate limited per address', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    set_transient('plandalf_mepr_rate_'.hash('sha256', '203.0.113.9'), Plandalf_Mepr_Handoff::RATE_LIMIT, 600);

    $request = new WP_REST_Request('GET', '/plandalf/v1/purchase-status');
    $request->set_param('invoice', $invoice['number']);
    $request->set_param('ref', $invoice['id']);
    T::same(429, Plandalf_Mepr_Events::purchase_status($request)->get_status());
    unset($_SERVER['REMOTE_ADDR']);
});

function handoff_signed(array $claims, ?string $secret = null): string
{
    $payload = rtrim(strtr(base64_encode((string) wp_json_encode($claims)), '+/', '-_'), '=');
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', 'plandalf-handoff.'.$payload, $secret ?? T::SECRET, true)), '+/', '-_'), '=');

    return $payload.'.'.$signature;
}

function handoff_claims(array $invoice, array $overrides = []): array
{
    return array_merge(['v' => 1, 'inv' => $invoice['id'], 'num' => $invoice['number'], 'site' => Plandalf_Mepr_Links::site(), 'exp' => time() + 600], $overrides);
}

T::add('signed link: a genuine token stands in for the private id', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    wp_set_current_user(0);

    $request = new WP_REST_Request('POST', '/plandalf/v1/purchase-status');
    $request->set_param('invoice', $invoice['number']);
    $request->set_param('token', handoff_signed(handoff_claims($invoice)));

    T::contains('action=reset_password', Plandalf_Mepr_Events::purchase_status($request)->get_data()['set_password_url'] ?? '');
});

T::add('signed link: forged, expired, other-site and other-invoice tokens are refused', function () {
    T::connect();
    $invoice = handoff_buy(T::membership('Gold', 29));
    $number = $invoice['number'];

    T::same($invoice['id'], Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice)), $number), 'genuine');
    T::same(null, Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice), 'whsec_someone_else'), $number), 'wrong secret');
    T::same(null, Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice, ['exp' => time() - 1])), $number), 'expired');
    T::same(null, Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice, ['site' => 'evil.example'])), $number), 'other site');
    T::same(null, Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice)), 'INV-00000'), 'other invoice');
    T::same(null, Plandalf_Mepr_Handoff::verify_token(handoff_signed(handoff_claims($invoice, ['v' => 2])), $number), 'unknown version');
    T::same(null, Plandalf_Mepr_Handoff::verify_token('not-a-token', $number), 'garbage');

    $tampered = handoff_signed(handoff_claims($invoice));
    [$payload, $signature] = explode('.', $tampered);
    $other = rtrim(strtr(base64_encode((string) wp_json_encode(handoff_claims($invoice, ['inv' => '01JATTACKERATTACKERATTACKE']))), '+/', '-_'), '=');
    T::same(null, Plandalf_Mepr_Handoff::verify_token($other.'.'.$signature, $number), 'payload swapped under an old signature');
});

T::add('signed link: claiming with a token works like the private id', function () {
    T::connect();
    $me = self_user('token-claimer@example.com');
    wp_set_current_user(0);
    $invoice = handoff_buy(T::membership('Gold', 29), ['customer' => ['email' => 'token-typo@example.com']]);
    wp_set_current_user($me);

    $request = new WP_REST_Request('POST', '/plandalf/v1/claim-purchase');
    $request->set_param('invoice', $invoice['number']);
    $request->set_param('token', handoff_signed(handoff_claims($invoice, ['exp' => time() - 5])));
    T::same(409, Plandalf_Mepr_Handoff::claim_request($request)->get_status(), 'expired token refused');

    $request->set_param('token', handoff_signed(handoff_claims($invoice)));
    T::same(200, Plandalf_Mepr_Handoff::claim_request($request)->get_status());
    T::false(get_user_by('email', 'token-typo@example.com'), 'checkout account removed');
});
