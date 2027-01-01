# Changelog

All notable changes to CartBay are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
Versioning: [Semantic Versioning](https://semver.org/)

## [Unreleased]

## [1.2.1] - 2027-01-02

### Changed
- The restored email fills the checkout's billing email only for a guest WooCommerce knows no email for. WooCommerce passes `null` to `woocommerce_checkout_get_value`, so before this the restored email also replaced the email of a logged-in shopper, or of a guest who already had an email saved at checkout, on the classic checkout.
- With CartBay logging switched off, warnings are written to the WooCommerce log again, next to errors. Information messages are not.
- The notices for an unsubscribe and for an expired, invalid or empty restore link are printed on the page the visitor lands on. They were only queued for WooCommerce before, and the home page of most themes never prints them.
- On screens below 782px, log rows on the Logs screen can be expanded, and the first column of the Logs and Overview tables no longer prints its label over its value.
- The Overview screen's "Cancel restore link" becomes visible when it receives keyboard focus.

## [1.2.0] - 2027-01-02

Tested with WordPress 7.2 and WooCommerce 11.4.

### Added
- Cancel restore link, on the Overview screen's session list. It expires every link already emailed for that cart, cancels its remaining reminders, and is written to the log when logging is on. An old link then shows the expired-link page.

### Changed
- The delay input's minimum follows the chosen unit, so minutes start at 15. When a saved delay is raised, the setup wizard and Recovery Sequence screen now say so.
- Saving the delays now keeps at least 15 minutes between one recovery email and the next. Before, a gap of 1 to 14 minutes was accepted.
- With CartBay logging switched off, information and warning messages are no longer written to the WooCommerce log. Errors still are.
- A link from an earlier recovery email is now found by its own hash, so it no longer stops working when a store has more than 100 saved carts.
- The `readme.txt` contributor list is now `wpanchorbay` and `forhadkhan`.

## [1.1.7] - 2026-12-29

Tested with WordPress 7.2 and WooCommerce 11.3.

### Added
- A limit of 3 open carts per email address in 24 hours. Test carts and carts that already led to an order do not count.

### Changed
- Removing consent at checkout is more reliable, on both the classic and the block checkout. If the request does not get through, CartBay keeps it in the browser and tries again, also on the next visit to the checkout, for up to 90 days. An expired page no longer blocks it. Ticking the box again saves the cart anew.
- An unsubscribe link keeps working after the saved cart is deleted, and always blocks the address the email was sent to. If the cart now belongs to another address, that address keeps getting its reminders. This applies to emails sent from this version on. When the email on a saved cart changes, older unsubscribe tokens for that cart are removed.
- An order that waits on hold for payment, such as a bank transfer or cheque, no longer claims a cart the shopper started after ordering. The next cart in the same browser starts a new session. An order that was cancelled and later paid is treated the same way.
- Matching a paid order loads saved carts in small batches, which helps busy stores.

### Fixed
- Trigger Test Flow could show "Some prices have changed" on stores with prices that include tax.
- On stores without High-Performance Order Storage, deleting CartBay with data removal turned on could permanently delete shop orders, or leave saved carts and their email addresses behind. Update before deleting CartBay.

### Developer
- New filter `cartbay_max_open_carts_per_email` (default 3; 0 removes the limit).
- The `/cartbay/v1/capture` endpoint answers 429 `rate_limited` with `Retry-After: 600` when an address is over the limit. The checkout scripts then wait 10 minutes before trying again.
- The unsubscribe link has a new `cartbay_optout` argument that holds an encrypted value.
- Unpaid orders store the matched session in the order meta `_cartbay_matched_session_id`. Uninstall with data removal deletes it, and the rate limit transients too.

## [1.1.6] - 2026-12-28

### Added
- A **Send this reminder** switch for each step on the Recovery Sequence screen. It is the same setting as **Enable this email notification** in the WooCommerce email settings.
- A **Sending** column (On or Off) on the Templates screen.
- A warning when all three reminders are off. The setup wizard marks a reminder that is turned off.

### Changed
- The main sending switch is now called **Send recovery emails**.
- A recovery email turned off in WooCommerce, or all sending turned off in CartBay, now also stops emails that were already scheduled. Each one is cancelled when it falls due. If **Enable this email notification** was unticked before this update, the store stops sending that email now. No new job is scheduled for a reminder that is off.
- Coupon checks on the Offers screen skip reminders that are off.
- Trigger Test Flow will not start when Email 1 is off, and says why.
- Recovered revenue is more accurate. One order recovers one cart, completing a paid order no longer claims a newer cart, and test carts never count. Restore links are tracked on the block checkout when the shopper pays with a different email. The buyer's other saved carts are marked as ordered, and an order is not credited to a cart started after payment.
- Restoring a cart no longer adds items twice. It adds only the missing quantity, also when other plugins add data to cart items. It handles non-Latin variation names, works again after the cart was emptied, and shows the price notice only when a price changed.
- The saved cart follows the consent box more closely. On the block checkout, a box set to start unticked no longer returns ticked. Unticking during a save deletes the cart.
- Request limits now count in a fixed window from the first request. Removing a saved cart has its own, higher limit.
- Background jobs no longer run twice, and existing duplicates are removed on update. The daily cleanup of expired carts can now remove up to 2,000 a run instead of 100.

### Fixed
- Running the setup wizard again turned every coupon off.
- Each reactivation added another copy of the email templates.
- Sending email 2 or 3 could record email 1 as sent.
- Unsubscribing from a test email suppressed the admin's address and stopped later test flows.

### Developer
- Trigger Test Flow returns the REST error `cartbay_reminder_disabled` (400) when Email 1 is off.
- The session event `email_skipped` has the new reasons `email_disabled` and `sequence_disabled`.

## [1.1.5] - 2026-12-09

Tested with WordPress 7.2.

### Changed
- The consent answer is no longer shown on the order confirmation page or in customer emails.
- Opening a recovery link keeps the billing email already set at checkout for a logged-in customer or a guest who has one.
- Unsubscribing no longer lets a recovered cart's record be pruned. The daily cleanup always uses 7 to 90 days.
- The setup wizard shows the "No SMTP plugin detected" warning once.
- The Recovery Sequence screen and the setup wizard now say that the shortest delay is 15 minutes.
- The suggested privacy policy text now describes how recovered carts and unsubscribe records are kept.

### Fixed
- The WordPress personal data eraser and exporter now include shoppers who unsubscribed. The eraser says that it keeps a hashed suppression record.
- On stores without High-Performance Order Storage, the 7, 30 and 90 day figures were not limited to the chosen period. The search for inactive carts also did not skip shoppers who had already ordered.

### Developer
- "Tested up to" is declared only in `readme.txt`, no longer in the main plugin file.
- Database upgrades wait until WooCommerce has registered its order types.

## [1.1.4] - 2026-11-15

Tested with WordPress 7.1 and WooCommerce 11.3.

### Added
- A WPAnchorBay Black Friday 2026 deal banner for administrators, shown from 12 November to 20 December 2026 (UTC). It can be closed, comes back on set dates, and makes no external requests. It shows on the Plugins screen and on the screens of WPAnchorBay plugins, not on the Dashboard by default. It never shows with CartBay Pro or in the setup wizard. If CartBay is the only WPAnchorBay plugin, it shows only on the CartBay settings tab and stays closed once closed.
- A sale line at the foot of the CartBay settings tab, for users without CartBay Pro who can manage WooCommerce, during the same dates. It links to the deals page on wpanchorbay.com.

### Developer
- Banner filters: `wpab_banner_show`, `wpab_banner_wc_tabs`, `wpab_banner_show_on_dashboard` and `wpab_banner_show_on_screen`.
- Closing the banner is stored in the user meta `wpab_banner_dismissed`. Uninstall with data removal deletes it when no other WPAnchorBay plugin remains.
- The banner fonts come with their SIL Open Font License.

## [1.1.3] - 2026-11-09

Tested with WooCommerce 11.2.

### Changed
- A shopper who pays before the abandonment timer runs no longer gets recovery emails, and the cart does not count as abandoned or recovered.
- Orders on hold, such as bank transfer or cheque, now stop recovery emails. They do not count as recovered revenue.
- Before each recovery email, CartBay checks again that the address has not ordered since. If it has, the email is skipped and the reason is logged.
- After a purchase, the next cart in the same browser starts a new session, so it can be recovered on its own.
- The cleanup of old sessions now also cancels their pending jobs.
- The readme now says that WooCommerce removed its own abandoned cart recovery in 11.2.

### Developer
- New filter `cartbay_ordered_order_statuses` (default: processing, completed, on-hold).
- The session event `email_skipped` has the new reason `already_ordered`. The order found is stored in `_cartbay_ordered_order_id`.

## [1.1.2] - 2026-10-22

Tested with WooCommerce 11.2.

### Fixed
- A recovery email that failed to send was counted as pending, so Emails Failed stayed at 0 until every retry was used up. It now counts under Emails Failed at once, and Pending Queue counts only emails not tried yet. The tooltips say so.
- The unsubscribe link in an earlier email stopped working once a later email was sent. Earlier links now keep working after later emails are sent.

## [1.1.1] - 2026-09-09

Tested with WordPress 7.1 and WooCommerce 11.0.

### Added
- CartBay now works alongside the abandoned cart recovery built into WooCommerce 11. While CartBay capture is on, the WooCommerce email is suppressed, so a shopper does not get reminders from both.
- A warning on the Sessions table when it shows only the most recent sessions (up to 1,000).
- A "Detected via" row in the delivery table on the Notifications screen.

### Changed
- The Overview and reporting screens stay fast on stores with many recovery sessions.
- The email delivery check now says which email plugin it found, on the Notifications screen and in the setup wizard.
- The Abandonment Timeout field states its 5 to 1440 minute range.
- The plugin links now point to the CartBay page on wpanchorbay.com.

### Fixed
- The delivery check could report that email was set up on a store with no email service, and hid the warning.
- The consent box at checkout could start ticked without that being chosen. It is now ticked only when the default is Checked. Invalid stored values are reset to Unchecked.
- Excluded shoppers did not show under the Suppressed filter, and were left behind if CartBay was deleted. Existing records are corrected on update.
- The Abandonment Timeout was checked only in the browser. It is now checked wherever it is saved, and existing values are corrected on update.
- Deleting CartBay could hang if a recovery session could not be removed.

### Developer
- The `cart` field on `/cartbay/v1/capture` is now optional and advisory. Cart contents and totals are read from the shopper's cart on the server.
- New filter `cartbay_suppress_woocommerce_recovery_email` (default true).
- The order status `wc-cartbay-suppressed` is renamed to `wc-cartbay-suppress`.

## [1.1.0] - 2026-07-24

Tested with WordPress 7.0 and WooCommerce 10.9.

### Added
- **Consent Checkbox Default State** in the setup wizard: Unchecked (recommended) or Checked, with a note about GDPR.
- Coupon checks on the Offers screen. They warn when an email includes a coupon but no code is set, or the code has no matching WooCommerce coupon, has expired, has reached its usage limit or is limited to certain email addresses. They also note a code that no email uses, and cart limits such as minimum spend, products or categories.
- A demo video in the readme.

### Changed
- Recovery emails no longer include a coupon by default. The update also turns off the third email's coupon on stores still using the untouched default sequence. Changed setups are kept. A coupon can be turned on per email under **WooCommerce → CartBay → Recovery Sequence**.
- A coupon that is missing, expired or used up is left out of the email when it is sent.
- Restoring a cart merges it into the current cart and limits each quantity to the stock. Notices say what was added, what was only partly in stock, what is unavailable and whether prices changed. Opening the same link again in the same browser session goes straight to checkout.
- Test emails are sent from the WooCommerce store sender, like real recovery emails. The result shows on its own line, with a link to the WooCommerce email settings.
- Trigger Test Flow uses a real product that is published, in stock and can be bought.

### Fixed
- Recovery emails showed an empty "Expires ." line when the coupon had no expiry date.

### Developer
- New filter `cartbay_offers_coupon_notice_relevant`.
- The session events `cart_restored`, `cart_restore_partial` and `cart_restore_failed` record the restore outcome, and `_cartbay_restore_result` stores the details.
- The session event `coupon_suppressed` records a coupon left out of an email.

## [1.0.0] - 2026-07-20

Initial public release on WordPress.org.

### Added
- Guest and logged-in checkout email capture with explicit consent (classic checkout)
- Block Checkout consent field via `woocommerce_register_additional_checkout_field()`
- Cart abandonment detection via Action Scheduler (configurable timeout)
- 3-step recovery email sequence with configurable delays (WC_Email-based)
- Optional static coupon code included in recovery emails
- Secure restore link with a 64-character hashed token and 48-hour TTL
- Cart rebuild from the stored session on restore-link click (including variable product attributes)
- One-click unsubscribe with a hashed suppression list
- Recovery detection via order hooks, with recovered-revenue attribution
- Analytics overview: tracked, abandoned, and recovered carts, recovered revenue, and recovery rate (7/30/90-day filter)
- Session list with status filter and search, and a Logs screen for CartBay log entries
- Setup wizard for guided configuration
- Test mode with a sample recovery email after about 30 seconds
- Email delivery health checks (SMTP detection) and a built-in test-email tool
- Rate-limited public capture and restore endpoints
- HPOS (High-Performance Order Storage) compatibility declared
- PSR-4 autoloading with no custom database tables (WooCommerce-native order storage)
- Translation-ready (`cartbay-abandoned-cart-recovery-for-woocommerce` text domain)

[Unreleased]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.2.1...HEAD
[1.2.1]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.7...v1.2.0
[1.1.7]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.6...v1.1.7
[1.1.6]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.5...v1.1.6
[1.1.5]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.4...v1.1.5
[1.1.4]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/releases/tag/v1.1.0
[1.0.0]: https://github.com/wpanchorbay/cartbay-abandoned-cart-recovery-for-woocommerce/tree/c280f9c
