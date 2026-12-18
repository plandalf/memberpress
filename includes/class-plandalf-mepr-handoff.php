<?php

defined('ABSPATH') || exit;

/**
 * Where a buyer goes after paying, wherever the checkout ran.
 *
 * The checkout can be on another site (a marketing domain) as long as it
 * sends the buyer to this site's thank-you page with the invoice number and,
 * after `#`, the invoice's private id (`plandalf_ref`). The private id is a
 * random ULID only the buyer's browser receives from checkout; it never
 * reaches this server's access logs because it travels in the URL fragment.
 *
 * When the purchase is granted we remember, against a hash of that id, who
 * got the membership and where they should land. The thank-you page asks
 * purchase-status with the id and is told the next step:
 *
 *   new account, signed out      → set_password_url (once; see Password_Setup)
 *   existing account, signed out → login_url, which continues to the destination
 *   signed in as the buyer       → next_url
 *   signed in as someone else    → claim (when the purchase made a fresh, unused
 *                                  account) or switch_url
 *
 * Plandalf can also build the link itself, signed (BuildHandoffUrlAction in
 * Plandalf): `/?plandalf_handoff=<number>#plandalf_token=<payload>.<sig>`.
 * forward() sends that to the thank-you page (the browser keeps the `#`
 * part), and the token, once its signature, site and expiry check out,
 * stands in for the private id.
 *
 * Existing accounts always sign in with their own password: a checkout email
 * is never verified, so matching it must never log anyone in.
 */
class Plandalf_Mepr_Handoff
{
    public const TTL_SECONDS = HOUR_IN_SECONDS;

    private const HOLD = 'plandalf_mepr_handoff_';

    private const RATE = 'plandalf_mepr_rate_';

    public const RATE_LIMIT = 1000;

    private const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

    public static function register(): void
    {
        add_action('template_redirect', [self::class, 'forward'], 0);
        add_action('rest_api_init', static function (): void {
            register_rest_route('plandalf/v1', '/claim-purchase', [
                'methods' => 'POST',
                'callback' => [self::class, 'claim_request'],
                'permission_callback' => 'is_user_logged_in',
                'args' => [
                    'ref' => ['required' => false, 'type' => 'string'],
                    'token' => ['required' => false, 'type' => 'string'],
                ],
            ]);
        });
    }

    /**
     * A signed link from Plandalf lands on the home page with the invoice
     * number; send it on to the MemberPress thank-you page. Location has no
     * fragment, so the browser carries the link's `#plandalf_token` over.
     */
    public static function forward(): void
    {
        if (! isset($_GET['plandalf_handoff'])) {
            return;
        }

        $number = sanitize_text_field(wp_unslash($_GET['plandalf_handoff']));
        if ($number === '' || strlen($number) > 64) {
            return;
        }

        $url = add_query_arg(['plandalf_invoice' => $number, 'trans_num' => $number], MeprOptions::fetch()->thankyou_page_url());
        nocache_headers();
        wp_safe_redirect($url, 302, 'Plandalf');
        exit;
    }

    /**
     * The private invoice id from a signed Plandalf link, if the link is
     * genuine, meant for this site and this invoice, and not expired.
     */
    public static function verify_token(string $token, string $invoice, ?int $now = null): ?string
    {
        $secret = (string) (Plandalf_Mepr_Settings::get('endpoint')['secret'] ?? '');
        $parts = explode('.', $token);
        if ($secret === '' || count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$payload, $signature] = $parts;
        $expected = self::base64url(hash_hmac('sha256', 'plandalf-handoff.'.$payload, $secret, true));
        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        if (! is_array($claims) || ($claims['v'] ?? null) !== 1) {
            return null;
        }

        $fresh = is_int($claims['exp'] ?? null) && $claims['exp'] >= ($now ?? time());
        $ours = is_string($claims['site'] ?? null) && strtolower($claims['site']) === Plandalf_Mepr_Links::site();
        $same_invoice = $invoice !== '' && hash_equals((string) ($claims['num'] ?? ''), $invoice);
        $ref = (string) ($claims['inv'] ?? '');

        return $fresh && $ours && $same_invoice && strlen($ref) >= 20 ? $ref : null;
    }

    /** The private id from a request: a signed token, else the bare id. */
    public static function ref_from(string $invoice, string $ref, string $token): string
    {
        if ($token !== '') {
            return (string) self::verify_token($token, $invoice);
        }

        return $ref;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Remember a granted purchase for its thank-you page.
     */
    public static function remember(string $invoice_id, string $number, WP_User $user, MeprProduct $membership): void
    {
        if (strlen($invoice_id) < 20 || $number === '') {
            return;
        }

        set_transient(self::key($invoice_id), [
            'number' => $number,
            'user_id' => (int) $user->ID,
            'membership_id' => (int) $membership->ID,
        ], self::TTL_SECONDS);
    }

    /** @return array{number: string, user_id: int, membership_id: int}|null */
    public static function find(string $ref): ?array
    {
        if (strlen($ref) < 20) {
            return null;
        }

        $held = get_transient(self::key($ref));

        return is_array($held) && isset($held['number'], $held['user_id']) ? $held : null;
    }

    /**
     * The next step for the buyer holding this purchase's private id.
     *
     * @return array<string, mixed>
     */
    public static function status(string $invoice, string $ref): array
    {
        $handoff = self::find($ref);
        if (! $handoff || $invoice === '' || ! hash_equals((string) $handoff['number'], $invoice)) {
            return ['applied' => false];
        }

        $destination = self::destination($handoff);
        $user = wp_get_current_user();

        if (! $user->exists()) {
            $link = Plandalf_Mepr_Password_Setup::claim($ref);
            if ($link) {
                return ['applied' => true, 'set_password_url' => $link];
            }

            return ['applied' => true, 'login_url' => self::login_url($destination)];
        }

        if ((int) $user->ID === (int) $handoff['user_id']) {
            return ['applied' => true, 'next_url' => $destination];
        }

        if (self::claimable($handoff, $user)) {
            return ['applied' => true, 'claim' => true];
        }

        // wp_logout_url() returns an HTML-escaped URL; this one goes to JavaScript.
        return ['applied' => true, 'switch_url' => html_entity_decode(wp_logout_url(self::login_url($destination)))];
    }

    public static function claim_request(WP_REST_Request $request): WP_REST_Response
    {
        $ref = (string) $request->get_param('ref');
        $token = (string) $request->get_param('token');
        if ($token !== '') {
            $ref = (string) self::verify_token($token, (string) $request->get_param('invoice'));
        }

        $result = self::claim($ref, wp_get_current_user());
        if (is_wp_error($result)) {
            return new WP_REST_Response(['error' => $result->get_error_message()], 409);
        }

        $response = new WP_REST_Response(['claimed' => true, 'next_url' => $result], 200);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Move a purchase that made a fresh account into the signed-in account,
     * then delete the fresh one. Only allowed for an account this purchase
     * created that nobody has used: no password chosen, no other purchases,
     * no capabilities beyond a member's.
     *
     * @return string|WP_Error The destination to send the buyer to.
     */
    public static function claim(string $ref, WP_User $into): string|WP_Error
    {
        $handoff = self::find($ref);
        if (! $handoff || ! $into->exists()) {
            return new WP_Error('plandalf_claim', __('This purchase can no longer be moved. Contact the site with your invoice number.', 'plandalf-memberpress'));
        }
        if (! self::claimable($handoff, $into)) {
            return new WP_Error('plandalf_claim', __('This purchase belongs to an account that is already in use, so it cannot be moved.', 'plandalf-memberpress'));
        }

        $from = (int) $handoff['user_id'];
        $fresh = get_userdata($from);
        [$transactions, $subscriptions] = self::purchase_records($handoff, $from);

        foreach ($subscriptions as $subscription) {
            $subscription->user_id = $into->ID;
            $subscription->store();
        }
        foreach ($transactions as $txn) {
            $txn->user_id = $into->ID;
            $txn->store();
        }

        Plandalf_Mepr_Password_Setup::claim($ref);

        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_delete_user($from);

        $handoff['user_id'] = (int) $into->ID;
        set_transient(self::key($ref), $handoff, self::TTL_SECONDS);

        /**
         * Fires after a purchase moves from the account checkout made to the signed-in one.
         *
         * @param  int  $into_user_id
         * @param  int  $from_user_id  Already deleted.
         * @param  array{number: string, user_id: int, membership_id: int}  $handoff
         */
        do_action('plandalf_mepr_claimed', (int) $into->ID, $from, $handoff);

        $membership = get_the_title((int) $handoff['membership_id']);
        $site = MeprUtils::blogname();
        wp_mail(
            $into->user_email,
            /* translators: %s: site name */
            sprintf(__('[%s] Purchase added to your account', 'plandalf-memberpress'), $site),
            /* translators: 1: membership name, 2: invoice number */
            sprintf(__('You added %1$s (invoice %2$s) to this account while signed in.', 'plandalf-memberpress'), $membership, $handoff['number'])
        );
        if ($fresh && strcasecmp($fresh->user_email, $into->user_email) !== 0) {
            wp_mail(
                $fresh->user_email,
                /* translators: %s: site name */
                sprintf(__('[%s] Your purchase moved to another account', 'plandalf-memberpress'), $site),
                /* translators: 1: membership name, 2: invoice number */
                sprintf(__('%1$s (invoice %2$s) was added to the account the buyer was signed in to, and the account made at checkout was removed. If this wasn\'t you, reply to this email.', 'plandalf-memberpress'), $membership, $handoff['number'])
            );
        }

        return self::destination($handoff);
    }

    /**
     * Count one purchase-status or claim request from this address.
     * Private ids can't be guessed, but nothing should get unlimited tries.
     */
    public static function over_limit(): bool
    {
        /**
         * The visitor's address for rate limiting. Behind a proxy, return the real client address.
         *
         * @param  string  $address
         */
        $address = (string) apply_filters('plandalf_mepr_client_ip', sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));
        $key = self::RATE.hash('sha256', $address);
        $count = (int) get_transient($key) + 1;
        set_transient($key, $count, self::RATE_WINDOW);

        return $count > self::RATE_LIMIT;
    }

    /** @param  array{number: string, user_id: int, membership_id: int}  $handoff */
    private static function claimable(array $handoff, WP_User $into): bool
    {
        $from = get_userdata((int) $handoff['user_id']);
        if (! $from || (int) $from->ID === (int) $into->ID) {
            return false;
        }

        $never_signed_in = get_user_meta($from->ID, Plandalf_Mepr_Password_Setup::META_REDIRECT, true) !== '';
        $just_made = strtotime($from->user_registered.' UTC') >= time() - self::TTL_SECONDS;
        $plain_member = ! $from->has_cap('edit_posts');

        global $wpdb;
        $mepr_db = new MeprDb;
        $all = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE user_id = %d", $mepr_db->transactions, $from->ID)));
        $ours = array_map(static fn ($txn) => (int) $txn->id, self::purchase_records($handoff, (int) $from->ID)[0]);
        sort($all);
        sort($ours);
        $only_this_purchase = $ours !== [] && $all === $ours;

        return $never_signed_in && $just_made && $plain_member && $only_this_purchase;
    }

    /**
     * This purchase's MemberPress records on one account: the invoice's
     * transactions, and for subscriptions the subscription and its
     * confirmation transaction.
     *
     * @param  array{number: string, user_id: int, membership_id: int}  $handoff
     * @return array{0: array<int, MeprTransaction>, 1: array<int, MeprSubscription>}
     */
    private static function purchase_records(array $handoff, int $user_id): array
    {
        global $wpdb;
        $mepr_db = new MeprDb;
        $transactions = [];
        $subscriptions = [];

        foreach (Plandalf_Mepr_Fulfillment::transactions_for_invoice((string) $handoff['number'], $user_id) as $txn) {
            $transactions[(int) $txn->id] = $txn;
            $subscription = $txn->subscription();
            if ($subscription instanceof MeprSubscription && (int) $subscription->user_id === $user_id) {
                $subscriptions[(int) $subscription->id] = $subscription;
            }
        }

        foreach ($subscriptions as $subscription) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM %i WHERE subscription_id = %d AND user_id = %d",
                $mepr_db->transactions,
                $subscription->id,
                $user_id
            ));
            foreach ($ids as $id) {
                $transactions[(int) $id] ??= new MeprTransaction((int) $id);
            }
        }

        return [array_values($transactions), array_values($subscriptions)];
    }

    /**
     * The membership's Access URL, else the account page. Always on this site.
     *
     * @param  array{number: string, user_id: int, membership_id: int}  $handoff
     */
    public static function destination(array $handoff): string
    {
        $account = MeprOptions::fetch()->account_page_url();
        $membership = new MeprProduct((int) $handoff['membership_id']);
        $url = (string) ($membership->access_url ?: $account);

        /**
         * Where a buyer lands after paying (and after setting a password or signing in).
         *
         * @param  string  $url
         * @param  array{number: string, user_id: int, membership_id: int}  $handoff
         */
        $url = (string) apply_filters('plandalf_mepr_after_purchase_url', $url, $handoff);

        return wp_validate_redirect($url, $account ?: home_url('/'));
    }

    private static function login_url(string $destination): string
    {
        $login = MeprOptions::fetch()->login_page_url('redirect_to='.rawurlencode($destination));

        return $login ?: wp_login_url($destination);
    }

    private static function key(string $invoice_id): string
    {
        return self::HOLD.hash('sha256', $invoice_id);
    }
}
