# Plandalf for MemberPress: WordPress checkout plugin

Sell MemberPress memberships through Plandalf checkout. The plugin connects to
Plandalf's public API and receives signed purchase events to grant membership access.

[Download v0.3.6](https://github.com/plandalf/memberpress/releases/tag/v0.3.6) · [Setup guide](https://plandalf.com/docs/websites/memberpress) · [Integration overview](https://plandalf.com/platforms/memberpress)

**Early access:** set it up on a staging site first, and replace a live checkout only after your own test purchase and member access check pass.

![MemberPress settings linking Gold Monthly and Lifetime Pass memberships to Plandalf prices](docs/images/membership-price-mapping.png)

*Captured from the running plugin on a local WordPress test site, 4 October 2026.*

## OAuth connection

Since 0.2.0 the plugin uses OAuth authorization code with S256 PKCE. The account selected during consent supplies its checkout host, domain and SDK URL. Manual API-key and host entry have been removed.

Access and refresh tokens are encrypted in WordPress using the site's authentication salt and excluded from autoload. Expired tokens refresh at the original issuer. Disconnect revokes the connection and its tokens. Customer identity is signed by Plandalf through the OAuth API; WordPress does not hold its signing key.

Version 0.1.0 used the legacy API-key flow; 0.1.0 sites must reconnect after updating.

![OAuth-only MemberPress connection screen](docs/images/oauth-connection.png)

*Real local WordPress screen, 4 October 2026.*

[OAuth setup and backend contract](docs/oauth.md)

## What the plugin does

- Replaces linked MemberPress signup forms with your Plandalf checkout design.
- Maps multiple billing prices, such as monthly and yearly, to one membership.
- Applies signed purchase events and records the corresponding MemberPress transactions.
- Handles subscription renewal, cancellation and refund events, with duplicate-delivery protection.
- Provides new buyers with a password-setup handoff after membership fulfilment.
- Copies MemberPress coupons to Plandalf discounts, so their codes work at Plandalf checkout.

## Checkout on another site

Buyers can pay on a different site (a marketing domain, for example) and get their membership here. In the Plandalf checkout editor, set the access button on the checkout's last page to **Link Type → Member account (after purchase)**, or leave an External URL button empty. After payment Plandalf gives that button a signed link for the purchase:

```
https://members.example.com/?plandalf_handoff=<invoice number>#plandalf_token=<payload>.<signature>
```

The plugin checks the signature against this site's event secret, the site, the invoice and the one-hour expiry, then forwards the buyer to the MemberPress thank-you page. Sites that redirect with their own script can still send the buyer there themselves:

```js
document.addEventListener('plandalf:purchase', function (event) {
  var invoice = event.detail.invoice || {};
  var url = new URL('https://members.example.com/thank-you/');
  url.searchParams.set('plandalf_invoice', invoice.invoice_number);
  url.searchParams.set('trans_num', invoice.invoice_number);
  url.hash = 'plandalf_ref=' + encodeURIComponent(invoice.ulid);
  window.location.assign(url.toString());
});
```

The invoice's private id goes after `#`, so it never appears in this site's access logs. The thank-you page then sends the buyer on:

| Buyer | Next step |
|---|---|
| New email | Choose a password, then the membership's Access URL |
| Existing account, signed out | Log in, then the Access URL |
| Signed in as the buyer | The Access URL |
| Signed in with another account, and checkout made a new one | Option to add the purchase to the signed-in account |
| Signed in with an unrelated account | Option to switch account |

A matching checkout email never logs anyone in. To make buyers fill in a form before anything else, see `docs/examples/required-form-gate.php`.

MemberPress continues to manage protected content, membership rules and member accounts. Payments use the processor connected to Plandalf.


## Requirements

- WordPress 6.4 or later and PHP 8.2 or later.
- An active MemberPress installation, 1.12.4 or later (local checks used MemberPress 1.12.6).
- A Plandalf account with a connected Stripe account.
- An HTTPS WordPress site reachable by Plandalf for purchase-event delivery.

## Installation

Download the **plandalf-memberpress ZIP release asset** and upload it through
**WordPress → Plugins → Add New → Upload Plugin**. GitHub's automatic source archives
include development files; use the packaged asset for installation.

Activate the plugin, open **MemberPress → Plandalf**, connect your account, choose a
checkout design, and create or link the prices that grant each membership.

Read the [MemberPress setup guide](https://plandalf.com/docs/websites/memberpress) for requirements, real screenshots, price mapping and buyer verification. The [integration overview](https://plandalf.com/platforms/memberpress) and [launch post](https://plandalf.com/blog/2026-10-04-plandalf-memberpress-wordpress-checkout-plugin) explain what early access covers.

## Development

This repository is the standalone plugin source. From its root:

```sh
npm test
npm run build
```

No npm dependencies are needed. The build requires Node.js 22 or later and `zip`.
It writes `dist/plandalf-memberpress.zip` and a versioned copy. Only runtime files
are packaged; tests, development instructions and build tooling are excluded.

To use the checkout in a development WordPress installation:

```sh
ln -s "$PWD" /path/to/wordpress/wp-content/plugins/plandalf-memberpress
```

The PHP integration suite requires WordPress and MemberPress. Run it from that
WordPress installation with this repository installed as the active plugin:

```sh
wp eval-file wp-content/plugins/plandalf-memberpress/tests/run.php
```

Each test rolls back its database transaction. API requests are intercepted and
outgoing mail is captured. These tests do not establish hosted API compatibility,
real email delivery or a completed buyer journey. CI runs PHP syntax checks,
JavaScript tests and packaging; it does not install the commercial MemberPress plugin.

## Release status

Version 0.3.6 is an early-access release. The hosted Plandalf deployment includes site
connection, catalog links, linked discounts, subscription and webhook APIs. Before
replacing a live checkout, complete a test purchase, password setup, email delivery and
protected-content access check on your own staging site.

Campaign mappings currently report `checkout_enabled: false`; timer-driven membership
pricing is not ready. The plugin skips post-payment upsell pages. Existing MemberPress
subscriptions continue through their original payment gateway.

## Questions

**Does it migrate existing subscribers?** No. Existing MemberPress subscriptions keep their original gateway.

**Does the plugin include MemberPress?** No. Install and license MemberPress separately. This is a Plandalf plugin, not an official MemberPress product.

**Are checkout upsells and deadline-based membership prices supported?** Post-payment upsell pages are skipped, and campaign-based membership price changes remain unavailable.

**Where should I report problems?** Open a [GitHub issue](https://github.com/plandalf/memberpress/issues) with versions, reproduction steps and sanitized errors. Never post API keys, webhook secrets or customer data.

## Releasing

Update `Version:` and `PLANDALF_MEPR_VERSION` in `plandalf-memberpress.php`,
`Stable tag:` and the changelog in `readme.txt`, and the package version in
`package.json`. The builder rejects mismatched versions.

Run the checks above, then attach the two ZIP files and `SHA256SUMS` from `dist/`
to a GitHub release for the reviewed commit. Keep the release as a draft until the
hosted setup and buyer journey checks have passed.

## License

GPLv2 or later, as declared in the plugin header and WordPress readme.
