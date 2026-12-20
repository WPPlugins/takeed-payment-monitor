=== Takeed Payment Monitor for WooCommerce ===
Contributors: anishamdi
Tags: woocommerce, payments, orders, monitoring, alerts
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A read-only inbox of orders where the money and the order status disagree, on any payment gateway. It only alerts: it never changes an order.

== Description ==

**Takeed Payment Monitor** finds the WooCommerce orders where the payment and the order status do not agree: a customer who paid but whose order is still "Pending payment", an order that was cancelled while the card was charged, a gateway reference used twice, an unpaid order that WooCommerce is about to cancel, a gateway that stopped confirming payments. It works with any payment gateway, because it only reads what WooCommerce already stores on the order.

**It only reads. It never acts.** The plugin never changes an order, a status, stock or a refund, and it never talks to a payment gateway. It lists what looks wrong, with the order, the gateway, the amount, the reason, the age and a link, so that you decide. Dismissing, snoozing or resolving a finding changes only the plugin's own list.

**The five checks (all local, all free)**

1. **Paid but not processed.** The order has a gateway transaction ID or a paid date, but its status is still pending, on hold, failed or cancelled for more than N minutes (default 30).
2. **Cancelled but charged.** The order is cancelled or failed, a transaction ID exists, and no refund is recorded.
3. **Duplicate transaction ID.** The same gateway reference is on two or more orders.
4. **Pending order about to be cancelled.** An unpaid pending order is close to the "Hold stock" time after which WooCommerce cancels it, so you can look before it happens.
5. **Gateway silence.** A gateway received orders in the last hours but completed no payment, although it usually completes several (a simple baseline of the previous 7 days, per gateway). Cash on delivery, bank transfer and cheque are not watched.

**The inbox**

* **WooCommerce > Payment Monitor**: findings sorted by the money at risk, biggest first.
* Filters by gateway, by check and by status (open, snoozed, dismissed, resolved).
* **Dismiss**, **Snooze 7 days**, **Mark resolved** on each finding, and **Reopen**.
* A finding is never listed twice. It closes by itself when the order is fixed. If the same problem comes back, it is listed again.
* Optional **daily email** with the open findings, to an address you choose (off by default).
* A **Scan now** button, and a scan every 15 minutes in the background (WooCommerce's Action Scheduler), 200 orders at a time, so it is light even on big stores. A scan that is interrupted continues where it stopped.

**Also**

* Works with HPOS (custom order tables) and with posts storage, and with the classic and the block checkout.
* No external request, no account, no tracking, no ads, nothing to configure to start.
* Translation ready (WordPress language packs, for example Arabic and French), right-to-left admin.
* Free and complete. Access is limited to users who can manage WooCommerce.
* Hooks for developers (see the FAQ): a separate add-on can add checks, alerts and other scan intervals.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Open **WooCommerce > Payment Monitor**. The first scan starts within a minute; click **Scan now** to start it right away.
3. Optional: open the **Settings** tab to change the delays, switch checks off or turn on the daily email.

== Frequently Asked Questions ==

= Does it change my orders, refund customers or cancel anything? =

No. It has no code that changes an order, a status, stock or a refund, and it never calls a payment gateway. The only things it writes are its own list of findings and its own settings.

= Does it send my data anywhere? =

No. There is no external request. The optional daily email goes through your site's own mail setup (wp_mail) to the address you enter.

= Which gateways does it support? =

All of them. The checks read the transaction ID, the paid date, the status and the refunds that WooCommerce stores on every order, whatever the gateway.

= Why is a failed payment listed as "Cancelled but charged"? =

Some gateways save a reference even for a declined payment. If the money was never taken, click **Dismiss**. If the same reference is on an order you want to ignore for good, a developer can use the `takpm_ignore_transaction_id` filter.

= Why does a subscription renewal show as a duplicate transaction ID? =

Some plugins copy the reference of the first payment to the renewal orders. Return `true` from the `takpm_ignore_transaction_id` filter for such references.

= Why is a pending order listed before it is cancelled? =

WooCommerce cancels unpaid pending orders from checkout after the "Hold stock (minutes)" time (WooCommerce > Settings > Products > Inventory), only when stock management is on. The inbox warns you 15 minutes before (you can change it), so you can check whether the customer did pay. If stock management is off, this check never lists anything.

= How does the gateway silence check know what is usual? =

For each gateway it counts the payments completed in the 7 days before the last 6 hours. If that gives at least 2 payments for a window of 6 hours, and the gateway received at least 3 orders in the window but completed no payment, it reports the gateway. The window and the thresholds can be changed in the settings and with filters.

= How often does it scan, and is it heavy? =

Every 15 minutes, by default the orders of the last 30 days, 200 per background step. It only reads. A step of 200 orders takes about as long as opening a few order screens.

= Can it handle partial payments? =

WooCommerce has no partial payment of its own, so the whole total counts as paid. Partial refunds are handled: the money at risk is the total minus what was refunded. A deposit or instalment plugin can give the amount really paid with the `takpm_paid_amount` filter.

= What do the buttons do? =

**Dismiss** hides the finding while the problem lasts. **Snooze 7 days** hides it for a week, then lists it again if the problem is still there. **Mark resolved** closes it; it opens again if what is wrong changes. All three change only the plugin's list, never an order.

= For developers: which hooks are there? =

Filters: `takpm_checks` (add a check: callable receiving the order snapshot and the context, returning a finding or null), `takpm_check_labels`, `takpm_reason_message`, `takpm_snapshot`, `takpm_paid_amount`, `takpm_unpaid_statuses`, `takpm_scanned_statuses`, `takpm_ignore_transaction_id`, `takpm_offline_gateways`, `takpm_silence_min_orders`, `takpm_silence_min_expected`, `takpm_silence_baseline_days`, `takpm_cancelled_charged_grace`, `takpm_scan_batch_size` (can only lower the 200), `takpm_scan_interval` (seconds, 900 by default), `takpm_keep_resolved_days`, `takpm_admin_tabs`.

Actions: `takpm_finding_created` and `takpm_finding_resolved` (to send an alert to a chat or an email), `takpm_scan_completed`, `takpm_inbox_after_summary`, `takpm_settings_after_form`, `takpm_render_tab_{tab}`.

A finding has one row per check and order, so the same finding is never created twice.

= How do I remove everything? =

Delete the plugin: its table, its settings and its scheduled actions are removed. Your orders are not touched, as they never were.

== External services ==

None. This plugin makes no external request and uses no third-party service. It does not contact the plugin author, payment gateways or any other server.

== Screenshots ==

1. The inbox: orders where the money and the status disagree, sorted by the money at risk, with filters and Dismiss, Snooze and Mark resolved on each.
2. The inbox in a right-to-left admin (Arabic, Hebrew, Persian): the layout mirrors.
3. Settings: the checks, the delays and the optional daily email.

== Privacy ==

The plugin stores in your WordPress database: its settings, and a table of findings with, for each finding, the order number, the gateway, the amount and currency, the reason, the dates and its state. It stores no customer name, email address, phone number or address, does not use cookies and does not track visitors. It makes no external request.

The optional daily email contains order numbers, gateways, amounts and links to the order screens. It is sent through your site's mail setup to the address you enter in the settings, and is off by default.

Deleting the plugin removes its table, its settings and its scheduled actions. Orders are not touched.

== Changelog ==

= 1.0.0 =
* First release: five read-only checks (paid but not processed, cancelled but charged, duplicate transaction ID, pending order about to be cancelled, gateway silence), the inbox with filters, Dismiss, Snooze and Mark resolved, a scan every 15 minutes in batches of 200, an optional daily email, HPOS and checkout blocks.

== Upgrade Notice ==

= 1.0.0 =
First release.
