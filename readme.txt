=== CartBay - Abandoned Cart Recovery for WooCommerce ===
Contributors: wpanchorbay, forhadkhan
Tags: woocommerce abandoned cart, abandoned carts, abandoned cart recovery, recover abandoned cart, follow up emails
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
WC requires at least: 9.8
WC tested up to: 11.4
Stable tag: 1.2.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Recover WooCommerce abandoned carts with a focused, consent-based sequence of up to 3 emails. No custom tables. Set up in minutes.

== Description ==

[Product Page](https://wpanchorbay.com/plugins/cartbay-abandoned-cart-recovery-for-woocommerce/) | [Documentation](https://docs.wpanchorbay.com/cartbay/) | [Support](https://wordpress.org/support/plugin/cartbay-abandoned-cart-recovery-for-woocommerce/)

Every abandoned cart is a shopper who already wanted to buy. **CartBay** brings them back with a simple, focused abandoned cart recovery workflow for WooCommerce: it captures consented checkout emails, detects when a cart goes quiet, and sends a recovery email sequence of up to 3 steps through your existing WooCommerce email setup.

CartBay is built for performance and privacy. It stores everything in **WooCommerce-native order objects** - no custom database tables to bloat your site, and full compatibility with WooCommerce **HPOS** (High-Performance Order Storage). Setup takes under 5 minutes with the built-in wizard, and the whole plugin is open source with un-minified, human-readable code included in the package.

[youtube https://www.youtube.com/watch?v=XnECWpfgf8U]

= How CartBay works =

1. A shopper reaches checkout and sees a clear, consent-based recovery checkbox (classic **and** WooCommerce Block Checkout).
2. When they consent and a valid email is available, CartBay captures the cart as a recovery session.
3. After your configurable inactivity timeout, the session is marked abandoned.
4. CartBay schedules up to **3 recovery emails** with delays you control, sent through WooCommerce's native email system.
5. Each email can include a secure restore link that rebuilds the shopper's exact cart, an unsubscribe link, and an optional coupon code.
6. When the shopper completes checkout, CartBay matches the order back to the abandoned session, attributes the recovered revenue, and cancels any remaining emails.

= Key features =

* **Consent-first email capture** on both classic checkout and the WooCommerce Block Checkout
* **Abandonment detection** via Action Scheduler with a configurable timeout
* **Recovery sequence of up to 3 emails** with per-step delays and a switch for each one, sent through your existing WooCommerce/WordPress mail (your SMTP)
* **Fully editable emails** - customize each email's subject, heading, preheader, body, button text, and additional content in the native WooCommerce email editor, using your store's WooCommerce logo, colors, and footer, with live preview and test send
* **Secure cart restore** - a hashed-token restore link rebuilds the exact cart, including variable product attributes
* **One-click unsubscribe** backed by a hashed suppression list, so opted-out shoppers are never emailed again
* **Coupon in recovery emails** - reference a coupon you created in WooCommerce and include it in your emails as plain text
* **Accurate recovery tracking** - completed orders are matched back to abandoned sessions with recovered-revenue attribution
* **Analytics overview** - tracked, abandoned, and recovered carts, abandoned cart value, recovered revenue, and recovery rate, with 7/30/90-day filters
* **Session list** - filter recovery sessions by status and inspect individual captured carts and their recovery progress
* **Setup wizard** for guided first-run configuration in a few minutes
* **Email delivery health checks** (SMTP detection) plus a built-in **Send Test Email** tool
* **Test Mode** with a one-click Trigger Test Flow that schedules a sample recovery email about 30 seconds out, so you can preview an email and its restore link before going live
* **Privacy-conscious storage** - data stays on your site in WooCommerce-native records; no custom tables, HPOS compatible

= What CartBay does NOT do (by design) =

CartBay intentionally stays focused on doing one job well. It does **not** include:

* SMS or push notifications
* A/B testing
* Exit-intent popups

= If you run an older WooCommerce 11.0 or 11.1 store =

WooCommerce 11.0 added an experimental **Abandoned cart recovery** email, and WooCommerce 11.2 removed it. WooCommerce core has no cart recovery today, so on current versions CartBay is the only recovery email your shoppers receive.

If a store still runs WooCommerce 11.0 or 11.1 with that option switched on, CartBay stops the WooCommerce email while CartBay's capture is enabled, so no shopper is emailed twice. If you turn CartBay's capture off, the WooCommerce email is left as you configured it.

= Upgrade to CartBay Pro =

Everything above is included in the free plugin. **CartBay Pro** is an optional licensed add-on that installs on top of CartBay and adds:

* **Dynamic recovery coupons** - a unique, single-use, expiring coupon generated for each cart session, instead of one static code
* **Auto-apply on restore** - each coupon is restricted to the shopper's own email and applied automatically when they return via the restore link (subscription carts excluded)
* **Advanced recovery analytics** - restore-link clicks, click-to-recovery rate, failed restores, and per-step email performance, plus CSV export of sessions and recovery emails
* **Licensed automatic updates** delivered outside WordPress.org and tied to your license key
* **License management** in Settings and the setup wizard, plus a REST API for programmatic activation

*On the roadmap for Pro:* a visual drag-and-drop email builder, and more. Learn more at https://wpanchorbay.com/plugins/cartbay-abandoned-cart-recovery-for-woocommerce/.

= Open source and privacy-friendly =

CartBay is fully GPL, contains no obfuscated code, and ships its JavaScript source in the package. The free plugin does **not** phone home to any WPAnchorBay licensing service and makes no external API calls - capture requests go only to your own site's local REST endpoint. See the FAQ below for exactly what data is stored and where.

== Installation ==

**Prerequisites:**

* [WordPress](https://wordpress.org/) 6.6 or higher
* [WooCommerce](https://wordpress.org/plugins/woocommerce/) 9.8 or higher, installed and active
* PHP 8.0 or higher

1. Install CartBay from **Plugins > Add New**, or upload the plugin ZIP under **Plugins > Add New > Upload Plugin**.
2. Activate the plugin.
3. Open the setup wizard at **WooCommerce > CartBay** and follow the guided steps.
4. Configure your consent text, abandonment timing, recovery emails, and email delivery, then launch the campaign.
5. Before going live, use **Send Test Email** under **WooCommerce > CartBay > Notifications** to confirm your site can deliver mail.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

Yes. CartBay requires WooCommerce 9.8 or higher and WordPress 6.6 or higher.

= WooCommerce 11.0 added its own abandoned cart email. Do I still need CartBay? =

Yes. WooCommerce 11.0 included an experimental abandoned cart email, and WooCommerce 11.2 removed it. WooCommerce core has no cart recovery today, so recovering abandoned carts needs a plugin such as CartBay.

CartBay captures the shopper's email at checkout, with their explicit consent, before any order exists, then runs a sequence of up to three emails with delays you set, rebuilds their actual cart when they return, and reports the revenue recovered.

= Will CartBay and WooCommerce's old email send two emails to the same shopper? =

No. This only matters on WooCommerce 11.0 or 11.1 with the experimental **Abandoned cart recovery** option switched on. While CartBay's capture is enabled, CartBay stops that email using the `woocommerce_abandoned_cart_recovery_suppress` filter that WooCommerce provided. Turning CartBay's capture off leaves the WooCommerce email as you configured it.

If you would rather run both on those versions, add this to your theme or a small plugin:

`add_filter( 'cartbay_suppress_woocommerce_recovery_email', '__return_false' );`


= Does CartBay work with the Block Checkout? =

Yes. CartBay natively supports both the classic checkout and the WooCommerce Block Checkout. On Block Checkout the consent field appears in the contact section as a WooCommerce additional checkout field.

= Where do I edit the recovery emails? =

Open **WooCommerce > CartBay > Templates** and click **Edit in WooCommerce** for the email you want to change. Each recovery email is a native WooCommerce email, so you can edit its subject, heading, preheader, body, button text, and additional content, and it automatically uses your store's WooCommerce email logo, colors, and footer - with the same preview and test-send tools as your other WooCommerce emails. Supported placeholders include `{restore_url}`, `{coupon_code}`, `{coupon_expiry}`, and `{unsubscribe_url}`.

= Can I send only the first reminder? =

Yes. Open **WooCommerce > CartBay > Recovery Sequence**, untick **Send this reminder** for emails 2 and 3, and save. The same switch is the **Enable this email notification** box of each recovery email in WooCommerce. New abandoned carts then get one email. Emails already waiting for a reminder you turned off are cancelled when they fall due. If you turn a reminder back on, new abandoned carts get it again, and so do emails already queued for it that are not due yet.

= Does CartBay use a separate database? =

No. CartBay strictly uses WooCommerce-native order storage and is fully compatible with WooCommerce HPOS (High-Performance Order Storage). There are no custom database tables.

= How do coupons work? =

CartBay Free lets you reference a coupon you created in **WooCommerce > Marketing > Coupons** and include it in your recovery emails as plain text for the shopper to enter at checkout. Automatically generated, unique, single-use expiring coupons that auto-apply at checkout are part of CartBay Pro.

= Does CartBay work with WooCommerce Subscriptions? =

Yes. Capture and recovery work normally. CartBay Free does not auto-apply coupons; any coupon code you configure is included in the recovery email as plain text for the shopper to enter at checkout.

= How do I test CartBay before going live? =

Enable **Test Mode** in **WooCommerce > CartBay > Settings**, then use **Trigger Test Flow** in the **Templates** section to schedule a sample recovery email about 30 seconds out and preview the email and its restore link. Use Test Mode on staging or during controlled QA, and disable it for normal production monitoring.

= Does CartBay contact external services? =

No. The free plugin does not contact WPAnchorBay licensing services or any third-party API. CartBay sends recovery emails through your WordPress/WooCommerce mail setup and sends capture requests only to your own site's local REST API endpoint at `/wp-json/cartbay/v1/capture`.

= Why didn't my recovery email send? =

CartBay hands recovery emails to WordPress and WooCommerce for delivery - it does not send email itself. If a send fails, the cause is almost always your site's mail configuration (no SMTP plugin, misconfigured SMTP credentials, or your host blocking PHP `mail()`), not CartBay. Use the built-in **Send Test Email** tool in the setup wizard or under **WooCommerce > CartBay > Notifications** to check your configuration, and see https://docs.wpanchorbay.com/cartbay/getting-started/email-delivery-setup/ for help setting up reliable delivery (SMTP/transactional email and SPF, DKIM, and DMARC records).

= What does "Sent" mean in Notifications? =

`Sent` means WordPress/WooCommerce accepted the email for delivery. It does not by itself guarantee inbox delivery - that still depends on your SMTP configuration, domain authentication, and the receiving mailbox.

= What personal data does CartBay store? =

When a shopper gives consent at checkout, CartBay stores the email address, a cart snapshot, the checkout source, timestamps, notification history, and recovery metadata in WooCommerce-native order records. Restore and unsubscribe tokens are stored only as SHA-256 hashes, never in raw form. This data stays on your WordPress site unless your mail provider processes outgoing recovery emails. You can enable **Delete Data on Uninstall** in Settings to remove CartBay data when the plugin is deleted.

= Where can I get support? =

Documentation is at https://docs.wpanchorbay.com/cartbay/. For questions, please use the plugin's support forum on WordPress.org.

== Screenshots ==

1. CartBay respects each shopper's choice about whether to allow their cart to be saved.
2. CartBay automatically sends recovery emails to shoppers who abandon their carts before completing a purchase.
3. Recovery analytics overview including tracked, abandoned, and recovered carts, abandoned cart value, recovered revenue, and recovery rate, with 7/30/90-day filters.
4. Configure consent-based cart capture for both Classic Checkout and WooCommerce Block Checkout.
5. Set up a three-step cart recovery email sequence with customizable delays between each email.
6. Customize recovery email templates using WooCommerce's native email settings.
7. Get started quickly with a guided setup wizard for fast, first-time configuration.

== Source Code ==

CartBay is fully open source under GPL-2.0-or-later and contains no obfuscated code. The plugin's JavaScript is written in an un-minified, human-readable form and is **included in this package** under the `src/` directory:

* `src/capture/index.js` - classic checkout capture (compiled to `assets/js/cartbay-capture.js`).
* `src/block/index.js` - block checkout capture (compiled to `assets/js/cartbay-block.js`).

The compiled files in `assets/js/` are generated from these sources with the official WordPress build tooling (@wordpress/scripts, which uses webpack). The build tooling and configuration are also included in this package as `package.json` and `webpack.config.js`.

To regenerate the compiled assets from source, run these commands in the plugin directory:

`npm install`
`npm run build`

== Changelog ==

= 1.2.1 =
* Improved: opening a recovery link no longer changes the email at checkout for a shopper who is logged in or already has an email saved at checkout.
* Improved: with CartBay logging switched off, warnings such as a blocked flood of link requests are written to the WooCommerce log again.
* Improved: shoppers now see the confirmation after they unsubscribe, and the reason when a recovery link has expired or is broken. Most themes did not show it before.
* Improved: the Logs and Overview tables are readable on phones, and "Cancel restore link" is visible when you reach it with the keyboard.

= 1.2.0 =
* New: **Cancel restore link** on the Overview screen. The links already emailed for that cart stop working, and no more reminders are sent for it.
* Improved: recovery email delays in minutes now start at 15, and the setup wizard and Recovery Sequence screen tell you when a delay was raised. Saving keeps at least 15 minutes between one email and the next.
* Improved: with CartBay logging switched off, only errors are written to the WooCommerce log.
* Improved: links from earlier recovery emails keep working on stores with more than 100 saved carts.
* Updated: tested with WooCommerce 11.4.
* Updated: the contributor list.

= 1.1.7 =
* Improved: removing consent at checkout is now more reliable. If the request does not get through, CartBay tries again, also on the next visit to the checkout, and an expired page no longer blocks it.
* Improved: an unsubscribe link keeps working after the saved cart is deleted, and always blocks the address the email was sent to. This applies to emails sent from this version on.
* Improved: an order that waits on hold for payment, such as a bank transfer or cheque, no longer claims a cart the shopper started after ordering.
* Added: a limit of 3 open carts per email address in 24 hours, which reduces unwanted reminders when someone enters another person's address. Developers can change this with the `cartbay_max_open_carts_per_email` filter.
* Improved: matching a paid order loads fewer saved carts on busy stores.
* Fixed: Trigger Test Flow could show "Some prices have changed" on stores with prices including tax.
* Fixed: on stores without High-Performance Order Storage, deleting CartBay with data removal turned on could permanently delete shop orders (WooCommerce older than 11.4), or leave saved carts and their email addresses behind. Update before deleting CartBay.

= 1.1.6 =
* Added: a **Send this reminder** switch for each step on the Recovery Sequence screen, and an On/Off column on the Templates screen.
* Improved: a recovery email you turned off in WooCommerce, or all sending turned off in CartBay, now also stops emails that were already scheduled. Each one is cancelled when it falls due. If you unticked **Enable this email notification** before this update, your store stops sending that email now.
* Improved: recovered revenue is more accurate. One order recovers one cart, completing a paid order no longer claims a newer cart, test carts never count, and restore links are tracked on Block Checkout when the shopper pays with a different email.
* Improved: restoring a cart no longer adds items twice, handles non-Latin variation names, works again after the cart was emptied, and shows the price notice only when a price changed.
* Improved: the saved cart follows the consent box more closely, including when it is unticked during a save or starts unticked on the block checkout. Removing a saved cart has its own request limit.
* Improved: background jobs no longer run twice, and expired carts are cleaned up faster on busy stores.
* Fixed: running the setup wizard again turned every coupon off, and each reactivation added another copy of the email templates.
* Fixed: sending email 2 or 3 could record email 1 as sent, and unsubscribing from a test email stopped later test flows.

= 1.1.5 =
* Updated: tested with WordPress 7.2.
* Fixed: the WordPress personal data eraser and exporter now include shoppers who unsubscribed.
* Improved: the consent answer is no longer shown on the order confirmation page or in customer emails.
* Improved: opening a recovery link keeps the email already set at checkout for a logged-in customer or a guest who has one.
* Improved: unsubscribing no longer lets a recovered cart's record be pruned, and the data retention setting is kept between 7 and 90 days.
* Improved: the setup wizard's email step shows the "No SMTP plugin detected" warning once.
* Improved: the recovery sequence settings and the setup wizard now say that the shortest delay is 15 minutes.
* Improved: the suggested privacy policy text now describes how recovered carts and unsubscribe records are kept.

= 1.1.4 =
* Updated: tested with WooCommerce 11.3.

= 1.1.3 =
* Improved: recovery emails are no longer sent to a shopper who pays before the abandonment timer runs.
* Enhanced: orders placed with bank transfer or cheque, which stay on hold, now stop recovery emails.
* Improved: before each recovery email CartBay checks again that the address has not ordered since, and skips the email with a reason in the log if it has.
* Improved: after a purchase, the next cart in the same browser starts a fresh session, so it can be recovered on its own.
* Enhanced: a background cleanup task now unschedules correctly.
* Updated: the readme now says that WooCommerce removed its own abandoned cart recovery in 11.2.

= 1.1.2 =
* Fixed: a recovery email that failed to send was counted as pending, so Emails Failed stayed at 0 and nothing showed that your store could not send mail until every retry was used up. A failed send now counts under Emails Failed straight away, including while it waits to be retried, and Pending Queue counts only the emails that have not been tried yet.
* Fixed: the unsubscribe link in an earlier recovery email stopped working once a later email in the sequence was sent, because each send replaced the previous unsubscribe token. Every unsubscribe link now stays valid.

= 1.1.1 =
* Improved: the Overview and reporting screens stay fast on stores that have built up a lot of recovery sessions.
* Improved: the email delivery check now tells you which email plugin it found.
* Added: CartBay now works alongside the [abandoned cart recovery](https://wpanchorbay.com/woocommerce-abandoned-cart-recovery/) built into WooCommerce 11, so a shopper never receives reminder emails from both.
* Fixed: the email delivery check could tell you your email was set up correctly on a store that had no email service at all, and hid the warning you needed to see.
* Fixed: the consent box at checkout could start already ticked even when you had not chosen that. It now stays unticked unless you set it to Checked yourself, so shoppers opt in on their own. A pre-ticked box is not valid consent under GDPR.
* Fixed: shoppers you had excluded from recovery emails did not show up under the Suppressed filter, and were left behind if you deleted CartBay. Existing ones are corrected automatically when you update.
* Fixed: the Abandonment Timeout is now checked wherever it is saved, not only in your browser. A value outside the supported 5 to 1440 minutes could make CartBay treat every cart as abandoned straight away. Existing values are corrected when you update.
* Fixed: deleting CartBay could hang in a rare case where a recovery session could not be removed.
* For developers: the `cart` field on the `/cartbay/v1/capture` endpoint is now optional and advisory. Cart contents and totals have always been read from the shopper's real cart on your server, never from the request. The WooCommerce 11 suppression can be switched off with the `cartbay_suppress_woocommerce_recovery_email` filter.

= 1.1.0 =
* Recovery emails no longer include a coupon by default. Turn a coupon on per email under **WooCommerce > CartBay > Recovery Sequence** when you want one. Existing setups are preserved.
* Added coupon setup checks on the **Offers** screen: warns when an email includes a coupon but no code is set, or when the configured code has no matching WooCommerce coupon, has expired, has reached its usage limit, or is restricted to specific email addresses.
* Recovery emails now automatically leave out a coupon that is missing or no longer valid (no matching coupon, expired, or usage-exhausted) at send time, so shoppers never receive a code that fails at checkout.
* Smarter cart restore: restoring now merges into the shopper's current cart, clamps each quantity to available stock, and reports per-item outcomes.
* Test emails now send from your WooCommerce store sender, so they match the From name and address of real recovery emails.
* The setup wizard now lets you choose the default state of the checkout consent checkbox.
* Added a developer filter, `cartbay_offers_coupon_notice_relevant`, so extensions can control the new Offers notices.
* Fixed recovery emails showing an empty "Expires ." line when the coupon had no expiry date.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.1 =
A shopper who opens someone else's recovery link keeps their own email at checkout.

= 1.2.0 =
New: cancel a shopper's restore link from the Overview screen. Clearer delay limits, and a quieter log when logging is off.

= 1.1.7 =
Important: fixes a bug where deleting CartBay with data removal on could delete shop orders on stores without HPOS. Update before you delete the plugin. Consent removal and unsubscribe are also more reliable.

= 1.1.6 =
Recovery emails you unticked in WooCommerce now really stop, and turning sending off cancels scheduled emails. Check your settings after updating.

= 1.1.5 =
Tested with WordPress 7.2, with small privacy, restore and display fixes.

= 1.1.4 =
Tested with WooCommerce 11.3.

= 1.1.3 =
Shoppers who pay before the abandonment timer runs, or whose order is on hold, no longer receive recovery emails. CartBay also re-checks for an order before every email it sends. Recommended for all stores.

= 1.1.2 =
Recovery emails that fail to send now show under Emails Failed right away instead of looking pending, so a store with broken email delivery can tell. Unsubscribe links in earlier emails also keep working after later emails are sent.

= 1.1.1 =
Maintenance release. The email delivery check no longer tells you your email is fine when it is not, the consent box at checkout stays unticked unless you choose otherwise, excluded shoppers now show up, and the reporting screens stay fast on busy stores.

= 1.1.0 =
New coupon setup checks and safer coupon handling on the Offers screen, smarter cart restore, and recovery emails no longer include a coupon by default. Existing configurations are preserved.

= 1.0.0 =
Initial release of CartBay - abandoned cart recovery for WooCommerce.
