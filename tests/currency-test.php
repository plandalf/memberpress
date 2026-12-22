<?php

defined('ABSPATH') || exit;

use Plandalf_Test as T;

/** MemberPress 1.14 added the field; 1.12 has none and must keep working without it. */
function currency_test_expected(string $currency): ?string
{
    return isset((new MeprTransaction)->currency) ? $currency : null;
}

/** @return array<int, string|null> the saved currency of each of the member's payments */
function currency_test_saved(int $user_id): array
{
    $payments = array_filter(T::transactions($user_id), static fn ($t) => $t->txn_type === 'payment');

    return array_values(array_map(static fn ($t) => $t->currency ?? null, $payments));
}

/** @return array<string, mixed> */
function currency_test_renewal(array $first, string $number, int $days): array
{
    return array_replace($first, [
        'id' => 'in_'.$number, 'number' => $number, 'billing_reason' => 'subscription_cycle', 'refunded' => false, 'livemode' => false,
        'subscription' => array_replace($first['subscription'], ['current_period_end' => time() + $days * DAY_IN_SECONDS]),
    ]);
}

T::add('currency: a one-off sale keeps its own currency', function () {
    T::connect();
    $invoice = T::invoice(T::membership('Lifetime', 199, 'lifetime'), ['recurring' => false, 'currency' => 'eur']);
    T::same('applied', T::deliver(T::event('invoice.paid', $invoice))->get_data()['status']);
    T::same([currency_test_expected('EUR')], currency_test_saved(get_user_by('email', $invoice['customer']['email'])->ID));
});

T::add('currency: a subscription and its renewals keep their own currency', function () {
    T::connect();
    $first = T::invoice(T::membership('Gold', 29), ['currency' => 'eur']);
    T::deliver(T::event('invoice.paid', $first));
    T::same('applied', T::deliver(T::event('invoice.paid', currency_test_renewal($first, 'INV-EUR-2', 60)))->get_data()['status']);
    $sub = MeprSubscription::get_one_by_subscr_id($first['subscription']['id']);
    T::same([currency_test_expected('EUR'), currency_test_expected('EUR')], currency_test_saved((int) $sub->user_id));
    T::same(currency_test_expected('EUR'), isset($sub->currency) ? $sub->currency : null);
});

T::add('currency: a sale in the main currency, or with no usable currency, uses the main one', function () {
    T::connect();
    $main = strtoupper((string) MeprOptions::fetch()->currency_code);
    foreach ([strtolower($main), '', 'not-a-currency'] as $currency) {
        $invoice = T::invoice(T::membership('Lifetime', 199, 'lifetime'), ['recurring' => false, 'currency' => $currency]);
        T::deliver(T::event('invoice.paid', $invoice));
        T::same([currency_test_expected($main)], currency_test_saved(get_user_by('email', $invoice['customer']['email'])->ID), $currency);
    }
});

T::add('currency: the daily check adds a missed renewal only in the subscription\'s own currency', function () {
    T::connect();
    $first = T::invoice(T::membership('Gold', 29), ['currency' => 'eur']);
    T::deliver(T::event('invoice.paid', $first));
    $sub = MeprSubscription::get_one_by_subscr_id($first['subscription']['id']);
    $recover = static fn (array $invoice) => Plandalf_Mepr_Fulfillment::with_lock(static fn () => Plandalf_Mepr_Fulfillment::recover_paid_invoice(Plandalf_Mepr_Plugin::gateway(), $sub, $invoice));

    $missed = currency_test_renewal($first, 'INV-EUR-MISSED', 60);
    T::same('unresolved', $recover(array_replace($missed, ['currency' => 'gbp'])), 'another currency');
    if (currency_test_expected('EUR') !== null) {
        T::same('renewed', $recover($missed), 'its own currency');
        T::same(['EUR', 'EUR'], currency_test_saved((int) $sub->user_id));
    }
});
