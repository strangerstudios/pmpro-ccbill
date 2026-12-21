=== Paid Memberships Pro - CCBill Add On ===
Contributors: strangerstudios
Tags: paid memberships pro, payment gateway, ccbill
Requires at least: 6.0
Tested up to: 7.2
Stable tag: 1.3.1

Adds the ability to accept payments using the CCBill Payment Gateway

== Description ==

Adds CCBill as a payment gateway to your list of accepted payment gateways. CCBill makes use of an off-site payment method process. This Add On is currently in Beta. 

[Read the full documentation for the CCBill Add On](https://www.paidmembershipspro.com/add-ons/ccbill-payment-gateway/)

= Official Paid Memberships Pro Add On =

This is an official Add On for [Paid Memberships Pro](https://www.paidmembershipspro.com), the most complete member management and membership subscriptions plugin for WordPress.

== Installation ==

1. Make sure you have the Paid Memberships Pro plugin installed and activated.
1. Upload the `pmpro-ccbill` directory to the `/wp-content/plugins/` directory of your site.
1. Activate the plugin through the 'Plugins' menu in WordPress.

Navigate to Memberships > Settings > Payment Gateways & SSL and select the CCBill payment gateway. You will then need to fill out the required account credentials to connect your website to the payment gateway.

== Frequently Asked Questions ==

= I found a bug in the plugin. =

Please post it in the GitHub issue tracker here: https://github.com/strangerstudios/pmpro-ccbill/issues

= I need help installing, configuring, or customizing the plugin. =

Please visit our premium support site at http://www.paidmembershipspro.com for more documentation and our support forums.

== Changelog ==
= 1.3.1 - 2026-12-21 =
* SECURITY: Improved webhook verification. Webhooks that don't come from CCBill's IP addresses are only accepted when they can be confirmed through DataLink, and new sales are only completed when the amount paid matches the order. Thanks to Zen for the report. #79, #80 (@andrewlimaza)
* ENHANCEMENT: Webhooks forwarded by Cloudflare are now recognized automatically. Sites behind another proxy or CDN should pass the visitor's IP address to WordPress, or use the new `pmpro_ccbill_webhook_forwarded_ip` filter, so new sales can be completed. #79 (@andrewlimaza)

= 1.3 - 2026-12-11 =
* BUG FIX: Fixed an issue where the next payment date never moved forward after a renewal, so members who had renewed lost access immediately when they cancelled instead of at the end of their paid period. The next payment date is now taken from CCBill's next billing date. #78 (@dwanjuki)
* BUG FIX: Fixed an issue where CCBill could resend the NewSaleSuccess webhook for a completed checkout and the checkout would run again, cancelling the member's new subscription at CCBill while their membership stayed active. Webhooks for orders that have already been processed are now skipped. #71 (@dwanjuki)
* BUG FIX: Fixed an issue where tax was only charged on the initial payment and not on CCBill rebills. When tax is set up, the recurring price sent to CCBill now includes tax. This applies to new checkouts only. #74 (@dparker1005)
* BUG FIX: Fixed an issue where renewal orders recorded the tax charged by CCBill as part of the subtotal. When the renewal amount is the subscription's billing amount plus tax, the tax is now saved separately. #75 (@andrewlimaza)
* BUG FIX: Fixed an issue where cancellations, refunds and subscription syncs could fail with "The merchant has not been set up to use the Datalink system" when the DataLink user was set up on the main CCBill account. Requests now work whether the DataLink user is set up on the main account or on a subaccount. #70 (@andrewlimaza)
* BUG FIX: Fixed an issue where the member's refund email was sent to the admin who processed the refund instead of the member. #72 (@dparker1005)
* BUG FIX: Fixed an issue where an invalid response from CCBill to a refund request was reported as a successful refund. The refund now fails and a note is added to the order. #72 (@dparker1005)
* BUG FIX: Fixed an issue where the Add On replaced Paid Memberships Pro's setup check with its own, so sites using another gateway were shown as not set up and missing required pages were not flagged. The CCBill settings are now only checked when CCBill is the active gateway. #73 (@dparker1005)
* ENHANCEMENT: When CCBill declines a refund, the order note now includes CCBill's error code and what it means. #76 (@andrewlimaza)

= 1.2 - 2026-10-27 =
* SECURITY: Webhook requests are now only processed if they come from CCBill's IP addresses or can be confirmed through DataLink. If your site is behind a proxy or CDN, make sure your DataLink credentials are set. #68 (@dparker1005)
* SECURITY: Moved the webhook debug log to the Paid Memberships Pro restricted uploads directory so it can't be accessed directly. Customer details in the log are now masked and passwords are never logged. #69 (@andrewlimaza)
* SECURITY: Resolved Plugin Check security findings, including unslashing gateway settings before saving them and blocking direct access to plugin files. #67 (@dparker1005)
* ENHANCEMENT: Added the `pmpro_ccbill_webhook_logfile` filter to change the webhook log location and the `pmpro_ccbill_webhook_log_redacted_keys` filter to change which webhook fields are masked in the log. #69 (@andrewlimaza)

= 1.1 - 2026-09-11 =
* BUG FIX: Fixed an issue where checkouts could fail to assign a membership level when the checkout level data was missing from the order. The level is now determined from the order's stored membership ID. #63 (@andrewlimaza)
* BUG FIX: Fixed an issue where cancellations, sync with gateway, and refunds would not use the sub account number when one was set. #65 (@andrewlimaza)
* BUG FIX: Fixed an issue where the webhook account number check could fail due to whitespace in the saved settings. Settings are now trimmed on save. #64 (@andrewlimaza)
* ENHANCEMENT: Added additional webhook logging for successful and failed checkouts to help with troubleshooting. #63 (@andrewlimaza)
* ENHANCEMENT: Now passing the level ID to CCBill at checkout and flagging a mismatch in the webhook log. #63 (@andrewlimaza)

= 1.0.2 - 2025-07-10 =
* ENHANCEMENT: Improved support for Paid Memberships Pro 3.5+ and payment gateway settings. (@JarrydLong)

= 1.0.1 - 2025-05-07 =
* BUG FIX: Fixed an issue where checkout would not complete orders from "token" status even if payments are successful.
* BUG FIX: Better supported sandbox mode checkouts to work with subscriptions and one-time payments.

= 1.0 - 2025-04-14 =
* ENHANCEMENT: Added refund logic for CCBill. This allows you to process refunds directly from the Paid Memberships Pro dashboard.
* ENHANCEMENT: Added support for "Sync with Gateway" functionality.
* BUG FIX: Fixed an issue where cancellations would always cancel immediately. This now correctly gives the member the remaining days of their membership when cancelling.
* BUG FIX: Fixed minor warnings for PHP 8.0+ environments.
* REFACTOR: Refactored Add On code to work how other gateways work and utilize the newer Paid Memberships Pro codebase.

= 0.5.1 - 2024-08-14 =
* BUG FIX: Fixed an issue where recurring orders would show an incorrect date. (Thanks @misfist)

= 0.5 - 2024-07-15 =
* ENHANCEMENT: Added improved support for renewals and renewal failures. (Thanks @misfist for your contribution)
* ENHANCEMENT: Added support for "Expired" webhook event types, when a subscription has expired. (@andrewlimaza)
* REFACTOR: Adjusted the HTML for the checkout button to support newer versions of PMPro and improved accessibility. (@kimcoleman)

= 0.4.2 - 2023-10-05 =
* BUG FIX: Fixed an issue where the initialPeriod was incorrectly set for levels with an expiration.

= 0.4.1 - 2023-08-15 =
* BUG FIX: Fixed an issue where webhook wasn't being verified correctly.

= 0.4 - 2023-07-27 =
* SECURITY: Fixed a minor issue to verify the webhook received is related to the correct CCBill account.

= 0.3 - 2023-05-05 =
* BUG FIX: Fixed issue where cancellations in PMPro were not being sent to CCBill.
* BUG FIX: Fixed issue where "failed cancellation" emails may be incorrectly sent.
* BUG FIX: Handling undefined variable in cancellation webhook code.

= 0.2 - 2023-04-09 =
* BUG FIX: Only cancel relevant URL on sub cancellation.
* BUG FIX: Fixed calculation of the initialPeriod value passed to CCBill.
* BUG FIX: Fixed errors in the webhook code.

= 0.1 - 2022-10-05 =
* Initial Release