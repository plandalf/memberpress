=== Plandalf for MemberPress ===
Contributors: plandalf
Tags: memberpress, checkout, memberships, order bumps, subscriptions
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.3.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell MemberPress memberships through Plandalf checkout. MemberPress keeps members and access; Plandalf takes the payment.

== Description ==

Since 0.2.0 the plugin connects with OAuth and PKCE. The authorized account supplies the host and SDK URL, so there are no keys to paste.

Early access. Set it up on a staging site first, and replace a live membership checkout only after your own test purchase and member access check pass.

Plandalf for MemberPress puts your Plandalf checkout where the MemberPress signup form used to be. Buyers pay on Plandalf, with your order bumps, discount codes and checkout design. The moment Plandalf confirms the payment, the plugin gives them the membership in MemberPress.

* **MemberPress keeps** members, memberships, access rules, protected content, groups, emails and the account page.
* **Plandalf runs** the checkout, prices, discounts, order bumps, tax, invoices, payments and renewals.
* **Any number of Plandalf prices can grant one membership:** monthly, yearly or a launch price.
* **New buyers pay first** and choose their password afterwards. Logged-in members are recognised automatically.
* **Every payment is recorded in MemberPress** as a normal transaction, numbered with its Plandalf invoice.

Setup guide: https://plandalf.com/docs/websites/memberpress

= Needs =

* MemberPress 1.12.4 or later, active.
* A Plandalf account with Stripe connected.
* Your site on HTTPS, so Plandalf can send it purchase events.

= External service =

This plugin connects your site to Plandalf (https://plandalf.com), which runs the checkout and takes payments.

* **When you connect,** you sign in to Plandalf and approve the site, and Plandalf gives the site an access token for your account. The plugin then registers `/wp-json/plandalf/v1/events` so Plandalf can send it signed purchase events.
* **When you manage memberships,** the plugin reads your Plandalf checkouts and prices, creates prices from memberships, and stores which prices grant which memberships.
* **On membership pages,** the plugin loads the Plandalf checkout script from Plandalf. For logged-in members it passes a signed token with their WordPress user ID, email and name so the purchase goes onto their account.
* **Once a day,** it asks Plandalf for the state of subscriptions that are about to renew.
* **When a member cancels** from the MemberPress account page, it asks Plandalf to cancel the subscription.

Plandalf terms: https://plandalf.com/terms-of-service
Plandalf privacy policy: https://plandalf.com/privacy-policy

== Installation ==

1. Upload `plandalf-memberpress.zip` in **Plugins → Add New → Upload Plugin** and activate it.
2. Open **MemberPress → Plandalf** and click **Connect with Plandalf**.
3. Choose your checkout design, then create or link a Plandalf price for each membership.

== Frequently Asked Questions ==

= Do I have to change my MemberPress rules or content? =

No. The plugin only replaces the signup form and records purchases as MemberPress transactions and subscriptions.

= What happens to members who already pay through a MemberPress gateway? =

They keep billing as before. Plandalf handles new purchases, so both can run side by side.

= Do MemberPress coupons work? =

Yes, on memberships linked to a Plandalf price. Keep editing coupons in MemberPress: each save copies the coupon to Plandalf, and Plandalf > Coupons > Sync all coupons copies the ones you already have. A coupon that changes the trial, or takes a different amount off the first payment than off renewals, stays MemberPress-only; its Plandalf column says why.

= What does deleting the plugin remove? =

Its settings, event log and schedule, and this site's event endpoint in Plandalf. Members, transactions and subscriptions in MemberPress stay.

== Changelog ==

= 0.3.5 =
* Fix: With MemberPress 1.14, a sale outside your site's main currency was saved with the main currency's label. It now keeps its own currency.
* Fix: The daily check can now add a missed renewal for those sales too.

= 0.3.4 =
* Fix: With MemberPress 1.14.4, every wp-admin page failed with a critical error after the site connected to Plandalf.
* Needs MemberPress 1.12.4 or later. Versions 1.12.0 to 1.12.3 can't record a Plandalf payment, so the plugin now asks you to update MemberPress.
* Fix: The plugin no longer fails on MemberPress editions that leave coupons out.

= 0.3.1 =
* New: MemberPress coupons work at Plandalf checkout. Saving a coupon copies it to Plandalf for the prices linked to its memberships, with the same amount off, usage limit and expiry date. Renaming a coupon updates the same Plandalf discount.
* New: MemberPress > Plandalf > Coupons lists every coupon with its Plandalf status, and Sync all coupons copies the ones you already have. The Coupons list in MemberPress gets a Plandalf column.
* A coupon that is unpublished, trashed, expired, used up or not started yet is turned off in Plandalf. The daily check syncs every coupon again.
* Coupons that change the trial, or take a different amount off the first payment than off renewals, stay MemberPress-only.
* Needs the Plandalf release with linked discounts (plandalf/numi#706).

= 0.3.0 =
* New: Sell on another website. A checkout on a different site (a marketing site, for example) can send the buyer into their account here after payment. Plandalf signs the checkout's access button link for that purchase; the plugin checks it, then has the buyer set a password, log in or go straight on.
* New: A buyer who was signed in when the checkout made a fresh account can add the purchase to the signed-in account.
* New: docs/examples/required-form-gate.php sends members who bought through Plandalf to a required Gravity Forms form until they submit it.
* Status checks on the thank-you page send the invoice in the request body and are rate-limited.

= 0.2.2 =
* Fix: Deleting the plugin while it was connected failed with an error. It now removes the site's event address in Plandalf and its own settings.
* Fix: Disconnect stayed stuck when Plandalf had already rejected the site's access, for example after you removed it under Authorized apps. The site now forgets the connection. If Plandalf is only unreachable, the connection stays so you can try again.
* Fix: After a site changed Plandalf accounts, a new member whose invoice number matched an older member's transaction got only a one-day confirmation and lost access the next day. Payments and refunds now match the buyer's own transactions.

= 0.2.1 =
* Fix: Reconnect kept the site connected but cleared the checkout design, so every membership page fell back to the MemberPress signup form. Reconnecting to the same account now keeps it.
* MemberPress lists the payment method as "Checkout (Plandalf)" instead of "Plandalf (Plandalf)".
* Setup and membership tab text no longer mention upsells or promos, which membership pages don't support yet.

= 0.2.0 =
* Early access release: connect, checkout design, price links with drift, embedded, popup and full-screen checkout, signed purchase events, guest accounts with first-password setup, renewals, cancellations, refunds and a daily check.
