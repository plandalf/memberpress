<?php

defined('ABSPATH') || exit;

/**
 * Mirrors MemberPress coupons into Plandalf as discounts, so a code a member
 * already has works at the Plandalf checkout.
 *
 * MemberPress stays the place to edit coupons. Every save pushes the coupon
 * to Plandalf with a link naming it (memberpress / this site / coupon / id);
 * Plandalf finds the discount by that link, so renaming a code changes the
 * same discount. A coupon that is drafted, trashed, expired, used up or
 * can't be expressed as a Plandalf discount is switched off in Plandalf.
 *
 * Memberships become Plandalf prices through their links, so a coupon only
 * applies to the Plandalf prices that grant the memberships it is valid for.
 */
class Plandalf_Mepr_Coupons
{
    public const TYPE = 'coupon';

    /** Last sync result: {id?: int, code?: string, state: synced|off|error, unsupported?: true, message?: string, at: int}. */
    public const META = '_plandalf_discount';

    public const COLUMN = 'plandalf';

    public static function register(): void
    {
        // Fires from MemberPress's own save handler after the coupon's
        // settings are stored, so the terms we send are current.
        add_action('mepr-coupon-save-meta', [self::class, 'sync']);
        add_action('transition_post_status', [self::class, 'status_changed'], 10, 3);
        add_action('before_delete_post', [self::class, 'deleting']);
        add_action(Plandalf_Mepr_Reconcile::HOOK, [self::class, 'sync_all'], 20);

        // MemberPress rebuilds the coupon columns from scratch on this filter,
        // so add ours after it.
        add_filter('manage_edit-'.MeprCoupon::$cpt.'_columns', [self::class, 'columns'], 20);
        add_action('manage_'.MeprCoupon::$cpt.'_posts_custom_column', [self::class, 'cell'], 10, 2);
    }

    /** Push one coupon, or switch it off in Plandalf when it shouldn't redeem there. */
    public static function sync(MeprCoupon $coupon): void
    {
        if (! Plandalf_Mepr_Settings::is_connected() || ! $coupon->ID || get_post_status($coupon->ID) === 'auto-draft') {
            return;
        }

        $terms = self::terms($coupon);
        $inactive = is_wp_error($terms) ? $terms->get_error_message() : self::inactive_reason($coupon);

        if ($inactive !== null) {
            self::switch_off($coupon->ID, $inactive, is_wp_error($terms));

            return;
        }

        $discount = Plandalf_Mepr_Api::from_settings()->upsert_discount($terms + [
            'status' => 'active',
            'link' => self::object($coupon),
        ]);

        if (is_wp_error($discount)) {
            self::record($coupon->ID, ['state' => 'error', 'message' => $discount->get_error_message()]);

            return;
        }

        self::record($coupon->ID, [
            'id' => (int) $discount['id'],
            'code' => (string) $discount['code'],
            'state' => 'synced',
        ]);
    }

    /**
     * Push every coupon: the import button and the daily safety net.
     *
     * @return array{synced: int, off: int, failed: int, errors: array<int, string>}
     */
    public static function sync_all(): array
    {
        $result = ['synced' => 0, 'off' => 0, 'failed' => 0, 'errors' => []];
        if (! Plandalf_Mepr_Settings::is_connected()) {
            return $result;
        }

        foreach (self::coupons() as $post) {
            self::sync(new MeprCoupon($post->ID));
            $state = self::state($post->ID);
            if (($state['state'] ?? '') === 'synced') {
                $result['synced']++;
            } elseif (($state['state'] ?? '') === 'error') {
                $result['failed']++;
                $result['errors'][] = $post->post_title.': '.($state['message'] ?? '');
            } else {
                $result['off']++;
            }
        }

        return $result;
    }

    /** Trashing or drafting a coupon switches it off. Publishing is handled by the save. */
    public static function status_changed(string $new, string $old, WP_Post $post): void
    {
        if ($post->post_type !== MeprCoupon::$cpt || $new === $old || $new === 'publish' || $old === 'new') {
            return;
        }

        self::sync(new MeprCoupon($post->ID));
    }

    public static function deleting(int $post_id): void
    {
        if (get_post_type($post_id) === MeprCoupon::$cpt && Plandalf_Mepr_Settings::is_connected()) {
            self::switch_off($post_id, __('Deleted in MemberPress.', 'plandalf-memberpress'), false);
        }
    }

    /**
     * The coupon as a Plandalf discount, or why it can't be one.
     *
     * @return array<string, mixed>|WP_Error
     */
    public static function terms(MeprCoupon $coupon): array|WP_Error
    {
        $code = trim((string) get_the_title($coupon->ID));
        if ($code === '') {
            return self::unsupported(__('It has no code.', 'plandalf-memberpress'));
        }

        $type = (string) $coupon->discount_type;
        $amount = (float) $coupon->discount_amount;
        $frequency = 'forever';

        if ($coupon->discount_mode === 'trial-override') {
            return self::unsupported(__('It changes the trial, which a Plandalf discount can\'t do.', 'plandalf-memberpress'));
        }

        if ($coupon->discount_mode === 'first-payment') {
            $first_type = (string) $coupon->first_payment_discount_type;
            $first_amount = (float) $coupon->first_payment_discount_amount;

            if ($amount > 0 && ($first_type !== $type || abs($first_amount - $amount) > 0.001)) {
                return self::unsupported(__('It takes a different amount off the first payment and renewals; a Plandalf discount takes one amount.', 'plandalf-memberpress'));
            }
            if ($amount <= 0) {
                [$type, $amount, $frequency] = [$first_type, $first_amount, 'once'];
            }
        }

        if ($amount <= 0) {
            return self::unsupported(__('It takes nothing off.', 'plandalf-memberpress'));
        }

        $price_ids = [];
        foreach (array_map('intval', (array) $coupon->valid_products) as $membership_id) {
            $price_ids = array_merge($price_ids, Plandalf_Mepr_Links::linked_price_ids($membership_id));
        }
        $price_ids = array_values(array_unique($price_ids));
        if (! $price_ids) {
            return self::unsupported(__('None of its memberships are linked to a Plandalf price yet.', 'plandalf-memberpress'));
        }

        $terms = [
            'code' => $code,
            'name' => $code,
            'frequency' => $frequency,
            'limited_price_ids' => $price_ids,
            'usage_limit' => (int) $coupon->usage_amount > 0 ? (int) $coupon->usage_amount : null,
            'reusable' => (int) $coupon->usage_per_user_count !== 1,
            'expires_at' => $coupon->should_expire && (int) $coupon->expires_on > 0 ? gmdate('c', (int) $coupon->expires_on) : null,
            'external_ref' => 'memberpress:'.Plandalf_Mepr_Links::site().':coupon:'.$coupon->ID,
        ];

        if ($type === 'percent') {
            return $terms + ['discount_type' => 'percent', 'percent_off' => min(100.0, $amount)];
        }

        return $terms + [
            'discount_type' => 'fixed',
            'amount_off_cents' => (int) round($amount * 100),
            'currency' => strtolower((string) MeprOptions::fetch()->currency_code),
        ];
    }

    /** Why a coupon that maps fine still shouldn't redeem right now, or null. */
    public static function inactive_reason(MeprCoupon $coupon): ?string
    {
        if (get_post_status($coupon->ID) !== 'publish') {
            return __('Not published in MemberPress.', 'plandalf-memberpress');
        }
        if ($coupon->should_start && (int) $coupon->starts_on > time()) {
            return __('Starts later; it syncs once it starts.', 'plandalf-memberpress');
        }
        if ($coupon->should_expire && (int) $coupon->expires_on > 0 && (int) $coupon->expires_on <= time()) {
            return __('Expired.', 'plandalf-memberpress');
        }
        if ((int) $coupon->usage_amount > 0 && (int) $coupon->usage_count >= (int) $coupon->usage_amount) {
            return __('Used up.', 'plandalf-memberpress');
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function state(int $coupon_id): array
    {
        $state = get_post_meta($coupon_id, self::META, true);

        return is_array($state) ? $state : [];
    }

    /** @return array<int, WP_Post> */
    public static function coupons(): array
    {
        if (! class_exists('MeprCoupon')) {
            return [];
        }

        return get_posts([
            'post_type' => MeprCoupon::$cpt,
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'numberposts' => -1,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);
    }

    /** @param array<string, string> $columns */
    public static function columns(array $columns): array
    {
        $columns[self::COLUMN] = __('Plandalf', 'plandalf-memberpress');

        return $columns;
    }

    public static function cell(string $column, int $post_id): void
    {
        if ($column !== self::COLUMN) {
            return;
        }

        [$label, $detail] = self::describe($post_id);
        echo esc_html($label);
        if ($detail !== '') {
            printf('<br><span class="description">%s</span>', esc_html($detail));
        }
    }

    /** @return array{0: string, 1: string} short state and its reason, for lists */
    public static function describe(int $coupon_id): array
    {
        if (! Plandalf_Mepr_Settings::is_connected()) {
            return [__('Not connected', 'plandalf-memberpress'), ''];
        }

        $state = self::state($coupon_id);

        return match ($state['state'] ?? '') {
            'synced' => [__('Works at Plandalf checkout', 'plandalf-memberpress'), ''],
            'off' => [
                empty($state['unsupported']) ? __('Off in Plandalf', 'plandalf-memberpress') : __('MemberPress only', 'plandalf-memberpress'),
                (string) ($state['message'] ?? ''),
            ],
            'error' => [__('Sync failed', 'plandalf-memberpress'), (string) ($state['message'] ?? '')],
            default => [__('Not synced yet', 'plandalf-memberpress'), ''],
        };
    }

    private static function switch_off(int $coupon_id, string $reason, bool $unsupported): void
    {
        $state = self::state($coupon_id);

        if (! empty($state['code']) && ($state['state'] ?? '') === 'synced') {
            $result = Plandalf_Mepr_Api::from_settings()->delete_discount((string) $state['code']);
            if (is_wp_error($result) && (int) ($result->get_error_data()['status'] ?? 0) !== 404) {
                self::record($coupon_id, ['state' => 'error', 'message' => $result->get_error_message()] + $state);

                return;
            }
        }

        self::record($coupon_id, array_filter([
            'id' => $state['id'] ?? null,
            'code' => $state['code'] ?? null,
            'state' => 'off',
            'unsupported' => $unsupported ?: null,
            'message' => $reason,
        ], static fn ($value) => $value !== null));
    }

    /** @param array<string, mixed> $state */
    private static function record(int $coupon_id, array $state): void
    {
        update_post_meta($coupon_id, self::META, $state + ['at' => time()]);
    }

    private static function unsupported(string $reason): WP_Error
    {
        return new WP_Error('plandalf_unsupported', $reason);
    }

    /** @return array<string, string> */
    private static function object(MeprCoupon $coupon): array
    {
        return [
            'system' => Plandalf_Mepr_Links::SYSTEM,
            'site' => Plandalf_Mepr_Links::site(),
            'external_type' => self::TYPE,
            'external_id' => (string) $coupon->ID,
            'external_name' => (string) get_the_title($coupon->ID),
            'external_url' => admin_url('post.php?post='.$coupon->ID.'&action=edit'),
        ];
    }
}
