=== BudgiePay for WooCommerce ===
Contributors: budgiepay
Tags: woocommerce, usdt, usdc, stablecoin, crypto payments
Requires at least: 6.2
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.3.1
License: MIT

Accept USDT and USDC in WooCommerce. Orders are marked paid only once the transfer is final on-chain.

== Description ==

Adds a BudgiePay payment method to WooCommerce. Customers choose USDT on TRON, USDT on BNB Smart Chain or USDC on Polygon (plus additional networks your business has turned on), and pay on a hosted page with the exact amount and a QR code.

Orders move to processing only when the payment is paid or overpaid, the final states. Underpaid orders go on hold and expired payments cancel the order. Works with the block checkout and HPOS.

== Installation ==

1. Upload the plugin zip under Plugins > Add New > Upload Plugin and activate it.
2. Go to WooCommerce > Settings > Payments > BudgiePay (USDT, USDC).
3. Paste an API key with payments:read and payments:write from the BudgiePay dashboard.
4. Add a webhook endpoint in the dashboard with the URL shown in the settings and paste its signing secret.

== Frequently Asked Questions ==

= Can I test without real money? =
Yes. Paste a Demo key (it starts with bk_test_) from the dashboard. Its payment page has buttons to mark the payment paid, overpaid or expired, and your orders move exactly as they would for a real payment. Demo orders get a note saying no real money was received. Swap in a Live key when you are ready.

= Which store currencies work? =
USD (and USDT/USDC). Stablecoins are charged 1:1 with no exchange rate.

= Can the plugin send money out of my account? =
No. It only creates and reads payment requests. API keys cannot request withdrawals.

== Changelog ==

= 0.3.1 =
* The webhook receiver replies with JSON, which BudgiePay now requires to count a delivery.

= 0.3.0 =
* Demo keys: test the whole checkout without real money. Orders paid in demo get a note saying so.

= 0.2.0 =
* Webhooks answer at once; the order is updated in the background from the payment's current state, fetched from the API.
* A paid order is never moved back to on-hold or cancelled by a late or repeated event.
* Secret rotation: the webhook secret setting accepts several secrets, comma-separated ("new,old").

= 0.1.0 =
* First release.
