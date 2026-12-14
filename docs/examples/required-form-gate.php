<?php
/**
 * Plugin Name: Required form after purchase (Plandalf)
 * Description: Members who buy through Plandalf must submit one Gravity Forms form before they can see any other page.
 * Version: 0.1.0
 *
 * Copy to wp-content/mu-plugins/ and set the two constants in wp-config.php:
 *
 *   define('PLANDALF_REQUIRED_FORM_ID', 3);      // the Gravity Forms form id
 *   define('PLANDALF_REQUIRED_FORM_PAGE', 123);  // the page that shows it
 *
 * Also set each membership's Access URL (MemberPress → Memberships → Advanced)
 * to that page, so buyers land there after setting a password or logging in.
 *
 * Once a member submits the form they are never asked again. The check runs
 * on the server on every page load, so turning off JavaScript doesn't skip it.
 * The form page must require login (a MemberPress rule or Gravity Forms'
 * "require user to be logged in"), so the submission belongs to the member.
 */
defined('ABSPATH') || exit;

const PLANDALF_FORM_PENDING = '_plandalf_required_form_pending';
const PLANDALF_FORM_DONE = '_plandalf_required_form_done';

/** A purchase from Plandalf marks the member, unless they already submitted. */
add_action('plandalf_mepr_granted', static function ($txn, array $event): void {
    $invoice = (array) ($event['data']['object'] ?? []);
    if (($invoice['billing_reason'] ?? '') === 'subscription_cycle') {
        return;
    }

    $user_id = (int) ($txn->user_id ?? 0);
    if ($user_id && ! get_user_meta($user_id, PLANDALF_FORM_DONE, true)) {
        update_user_meta($user_id, PLANDALF_FORM_PENDING, time());
    }
}, 10, 2);

/** A purchase moved into the signed-in account counts as theirs. */
add_action('plandalf_mepr_claimed', static function (int $user_id): void {
    if (! get_user_meta($user_id, PLANDALF_FORM_DONE, true)) {
        update_user_meta($user_id, PLANDALF_FORM_PENDING, time());
    }
});

/** Signed-in submission of the required form clears the mark. */
function plandalf_required_form_completed(int $user_id): void
{
    if ($user_id) {
        delete_user_meta($user_id, PLANDALF_FORM_PENDING);
        update_user_meta($user_id, PLANDALF_FORM_DONE, time());
    }
}

add_action('gform_after_submission', static function ($entry, $form): void {
    if (defined('PLANDALF_REQUIRED_FORM_ID') && (int) ($form['id'] ?? 0) === (int) PLANDALF_REQUIRED_FORM_ID) {
        plandalf_required_form_completed(get_current_user_id());
    }
}, 10, 2);

/** Same, for a site that completes the step another way (or a test form). */
add_action('plandalf_required_form_completed', static function ($user_id = null): void {
    plandalf_required_form_completed((int) ($user_id ?: get_current_user_id()));
});

/** Until then, every front-end page sends the member to the form. */
add_action('template_redirect', static function (): void {
    if (! defined('PLANDALF_REQUIRED_FORM_PAGE') || ! is_user_logged_in()) {
        return;
    }

    $user_id = get_current_user_id();
    if (! get_user_meta($user_id, PLANDALF_FORM_PENDING, true) || current_user_can('manage_options')) {
        return;
    }

    $page = (int) PLANDALF_REQUIRED_FORM_PAGE;
    if (is_page($page)) {
        return;
    }

    wp_safe_redirect(get_permalink($page));
    exit;
}, 1);

/** Prefill name and email in the form from the account. */
add_filter('gform_field_value_plandalf_email', static fn () => wp_get_current_user()->user_email);
add_filter('gform_field_value_plandalf_first_name', static fn () => wp_get_current_user()->first_name);
add_filter('gform_field_value_plandalf_last_name', static fn () => wp_get_current_user()->last_name);
