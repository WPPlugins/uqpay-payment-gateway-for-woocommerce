=== UQPAY Payment Gateway for WooCommerce ===
Contributors: zumryuqpay
Tags: woocommerce, payment gateway, credit card, qr code, uqpay
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 7.0
WC tested up to: 11.3

Accept card and QR wallet payments via UQPAY hosted checkout on your WooCommerce store.

== Description ==

UQPAY Payment Gateway enables merchants to accept card payments (Visa, Mastercard, Amex, UnionPay) and QR code payments (Alipay, WeChat Pay, GrabPay, PayNow, Touch 'n Go, and more). Customers are redirected to UQPAY's hosted checkout page where they choose their preferred payment method — card or QR code.

**Features:**

* Credit/Debit card payments with 3D Secure support
* QR code payments (Alipay, WeChat Pay, GrabPay, PayNow, and more)
* Payment method selection handled on UQPAY's hosted checkout page
* The checkout shows the card and QR wallet brands activated on your UQPAY account
* PCI DSS compliant (SAQ A) — card data never touches your server
* Test/Sandbox mode
* WooCommerce Blocks checkout and classic checkout supported
* WooCommerce HPOS compatible
* Webhook support with HMAC-SHA512 verification
* WooCommerce refund integration
* Optional sub-account ID, to take payments for a UQPAY sub-account

**Webhook IP Addresses:**

If your site uses a firewall, whitelist these IPs:

* Sandbox: 52.76.137.90, 52.221.8.28
* Production: 18.143.59.64, 54.179.248.205, 13.250.234.88, 18.136.58.213, 56.10.39.6

== Installation ==

1. Upload the `uqpay-payment-gateway-for-woocommerce` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to WooCommerce → Settings → Payments
4. Enable and configure "UQPAY Payment Gateway"
5. Enter your Client ID, API Key, and Webhook Secret from the UQPAY Dashboard
6. Set your Webhook URL in the UQPAY Dashboard to the URL shown on the settings page, usually: `https://yourstore.com/wc-api/uqpay_webhook`
7. Save the settings. The settings page then shows which payment brands appear at checkout.

== Frequently Asked Questions ==

= Where do I get my API credentials? =

Log in to your UQPAY Dashboard and navigate to Settings → Developer.

= Can I take payments for a UQPAY sub-account? =

Yes. Keep the main account's Client ID, API Key and Webhook Secret, and enter the sub-account's ID in "Sub-account ID (optional)". Use the long account ID (for example `18523f72-f4de-4f9c-bb8e-ec7d1c4f32be`), not the short ID that starts with "CB". Payments, refunds and the payment logos at checkout then use that sub-account. Each order remembers the account it was paid with, so older orders can still be refunded after you change or clear this setting.

The sub-account needs active payment products and a payment balance in your store currency. If payments fail with "Invalid order currency", ask UQPAY to set these up.

= Is this PCI compliant? =

Yes. Customers are redirected to UQPAY's hosted payment page, where they enter their card details. Card numbers, CVVs, and expiry dates never touch your server. This qualifies for PCI DSS SAQ A.

= Which payment logos are shown at checkout? =

The plugin asks UQPAY which online payment products are active on your account and shows the matching brands: Visa, Mastercard, American Express and UnionPay cards, then Alipay, WeChat Pay and PayNow (PayNow only for SGD orders). The title follows them: "Card or QR code", "Credit or debit card" or "Pay by QR code". If the list cannot be loaded, the checkout shows your UQPAY payment option without brand logos (titled "Pay with UQPAY" unless you set your own Title). If two checks in a row find no active online payment products on your account, the checkout still shows your UQPAY payment option, without brand logos, and an admin notice asks you to check your products with UQPAY. UQPAY is never removed from the checkout by default; developers can opt in to hiding it with the `uqpay_hide_gateway_without_online_products` filter. A custom Title setting is always kept, and orders, emails and the thank-you page always show the saved Title ("Pay with UQPAY" by default).

The list is cached for 6 hours and refreshed in the background (WP-Cron), so the checkout never waits for UQPAY. Saving the settings refreshes it immediately. If WP-Cron does not run on your site, the brand logos are no longer shown after 24 hours and the settings page says so. Your API key needs the `payment:product:read` permission.

= Does this support WooCommerce Blocks checkout? =

Yes. Both the modern Blocks checkout and the classic/shortcode checkout are fully supported.

= Is there a live demo? =

Yes. Visit [demo.lemonveil.com](https://demo.lemonveil.com) to see the plugin in action on a real WooCommerce store using test mode.

== Screenshots ==

1. UQPAY hosted checkout page — customers choose between Apple Pay, credit/debit card, or QR wallet payments such as Alipay.
2. Wide range of supported payment methods including Alipay HK, DANA, GCash, Touch 'n Go, GrabPay, PayNow, UnionPay, WeChat Pay, KakaoPay, TossPay, NaverPay, and more.
3. Order received page after a successful UQPAY payment, with the payment method clearly attributed to UQPAY.
4. Plugin settings in WooCommerce — branding, webhook URL, and API credentials.
5. Plugin settings — sandbox/test mode toggle, test credentials, and advanced debug logging options.

== External services ==

This plugin relies on the **UQPAY payment platform** (provided by UQPAY Pte. Ltd.) to process online transactions. UQPAY is a third-party payment service provider that handles card and QR wallet payments on behalf of the merchant. Without this service, the plugin cannot function — no payments can be created, processed, or refunded.

The plugin connects to UQPAY's services in the following ways:

**1. UQPAY Payment API**

The plugin communicates with the UQPAY Payment API to create payment intents, query payment status, and issue refunds.

* Live endpoint: `https://api.uqpay.com/api`
* Sandbox/test endpoint: `https://api-sandbox.uqpaytech.com/api`

What data is sent and when:

* When a customer places an order and selects UQPAY at checkout, the plugin sends the order amount, currency, order reference number, return URLs, and billing details (name, email, address, phone — as provided by the customer in WooCommerce checkout) to UQPAY in order to create a Payment Intent.
* When the customer returns from the hosted checkout, the plugin sends the Payment Intent ID to UQPAY to verify the final payment status.
* When the merchant issues a refund from the WooCommerce admin, the plugin sends the original Payment Intent ID, the refund amount, currency, and an optional reason to UQPAY.
* To show the right payment logos at checkout, the plugin asks UQPAY for the merchant's active payment products (when the settings are saved and in the background about every 6 hours). Only the merchant's API credentials are sent; no customer or order data.
* If a sub-account ID is configured, it is sent with these requests so that UQPAY applies them to that sub-account.

**2. UQPAY Hosted Checkout**

The customer's browser is redirected to UQPAY's hosted checkout page where they select their preferred payment method (card or QR code) and complete the transaction. Card details (PAN, CVV, expiry) are entered directly on UQPAY's PCI DSS-compliant page and never touch the merchant's server.

* Live endpoint: `https://checkout.uqpay.com`
* Sandbox/test endpoint: `https://checkout-sandbox.uqpaytech.com`

The redirect URL includes a `client_secret` parameter that authenticates the payment session. This token is scoped to a single Payment Intent, is short-lived, and cannot be used to initiate new charges or access account-level data.

**3. UQPAY Webhook Notifications**

UQPAY sends asynchronous webhook notifications from its servers to your site at `https://yourstore.com/wc-api/uqpay_webhook` to confirm payment outcomes (succeeded, failed, refunded). These callbacks are verified using HMAC-SHA512 signatures derived from the merchant's webhook secret.

**Service provider details and legal documents**

* Provider: UQPAY Pte. Ltd.
* Website: [https://www.uqpay.com](https://www.uqpay.com)
* Terms of Service: [https://uqpay.com/en/company/terms?id=general-terms-and-conditions](https://uqpay.com/en/company/terms?id=general-terms-and-conditions)
* Privacy Policy: [https://uqpay.com/en/company/terms?id=privacy-policy](https://uqpay.com/en/company/terms?id=privacy-policy)

By using this plugin, you and your customers agree to the UQPAY Terms of Service and Privacy Policy linked above.

== Credits ==

Payment brand icons (Visa, Mastercard, American Express, UnionPay, Alipay, WeChat Pay, PayNow) are from [payment_icons](https://github.com/activemerchant/payment_icons) by Shopify Inc., released under the MIT License (see `assets/images/brands/LICENSE.txt`). The brand names and logos are trademarks of their respective owners.

== Upgrade Notice ==

= 1.2.1 =
Important for live stores: fixes a 404 page when customers are sent to UQPAY to pay, and payments and refunds that were not recorded in some cases. Please update now.

= 1.2.0 =
New optional setting to take payments for a UQPAY sub-account. Nothing changes if you leave it empty. Also prevents a double refund when a refund is retried after a timeout.

= 1.1.0 =
The checkout now shows the card and QR wallet brands activated on your UQPAY account. Save the UQPAY settings once after updating.

= 1.0.2 =
The checkout now shows the UQPAY logo instead of card brand logos.

= 1.0.1 =
Reliability and security fixes for webhooks and payment verification. Recommended for all users.

= 1.0.0 =
Initial release.

== Changelog ==

= 1.2.1 =
* Fix: live mode now uses UQPAY's current hosted checkout URL (`/standalone/checkout/`). The previous URL no longer works on the production checkout and showed customers a 404 page. Code that sets the `uqpay_hosted_checkout_format` filter to `hosted` is no longer needed and can be removed.
* Fix: when a customer places an order again and then pays in the first browser tab, the payment is now recorded. Refunds go to the payment that was really made.
* Fix: if a customer pays twice for one order, the order stays paid once and an order note tells you which payment to refund. Nothing is refunded automatically.
* Fix: a customer who tries again after 30 minutes gets a new payment page instead of the expired one. The plugin first checks that the earlier payment did not go through.
* Fix: a refund notification that arrives while you are refunding the same order is no longer lost, and no refund is recorded twice.
* Fix: an order stays paid when another plugin fails while the order is being completed.
* Fix: refunds made in the UQPAY dashboard are now also recorded on stores that don't use High-Performance Order Storage.
* Security: notifications for payments of another site or another environment (test/live) on the same UQPAY account no longer change your orders.
* New: the plugin asks UQPAY for the payment status about 35 minutes after a payment starts, and before WooCommerce cancels an unpaid order. An order is now completed even if the customer closed the browser and no webhook arrived.
* New: if a refund fails after UQPAY accepted it, the order note says what to do and the store admin gets an e-mail.
* Fix: after a failed or abandoned payment from an order payment link, the customer returns to that order's payment page instead of an empty cart.
* Fix: the webhook URL on the settings page and the return URL are now correct when WordPress is in a subfolder or permalinks are set to "Plain".
* Fix: a payment cancelled at UQPAY now sets the unpaid order to Failed (the customer can try again); if the order was already paid, an order note tells you. The payment description no longer exceeds UQPAY's length limit in other languages.

= 1.2.0 =
* New: optional "Sub-account ID" setting (test and live) to take payments for a UQPAY sub-account with the main account's API credentials. Payments, status checks, refunds and the payment logos at checkout use the sub-account. Nothing changes when it is empty.
* New: each order stores the sub-account it was paid with, so refunds keep working after the setting is changed or cleared.
* New: an ID in the wrong format is not saved, and an invalid ID stops the payment instead of using the main account.
* Fix: retrying a refund after a timeout can no longer refund the customer twice. The plugin first checks with UQPAY whether the earlier refund went through.

= 1.1.0 =
* New: the checkout shows the payment brands activated on your UQPAY account (Visa, Mastercard, American Express, UnionPay, then Alipay, WeChat Pay and PayNow for SGD), with a title to match: "Card or QR code", "Credit or debit card" or "Pay by QR code". Classic and Blocks checkout.
* New: if the list cannot be loaded, the checkout shows the UQPAY payment option without brand logos. If two checks in a row find no active online payment products, the checkout keeps the UQPAY payment option without brand logos and an admin notice asks the merchant to check with UQPAY (UQPAY is never hidden by default; filter `uqpay_hide_gateway_without_online_products` to opt in). Orders keep the saved title ("Pay with UQPAY" by default).
* New: the list is cached and refreshed in the background, so the checkout page never waits for UQPAY. Saving the settings refreshes it.
* New: the settings page shows which brands appear at checkout and when they were last checked.
* Tweak: one redirect line, "Select “Place order” to continue to UQPAY.", with a small UQPAY logo. The default description is no longer shown; a custom description still is. A custom title is kept.
* Tweak: removed unused images; readme wording fixes.

= 1.0.2 =
* Tweak: the checkout payment option now shows the UQPAY logo instead of the Visa, Mastercard, Amex and UnionPay logos (classic and Blocks checkout). The title "Pay with UQPAY" is unchanged.

= 1.0.1 =
* Fix: test mode now uses UQPAY's new hosted checkout URL format (`/standalone/checkout/`); the sandbox checkout no longer serves the old URL. Live mode keeps the format the production checkout currently requires; it can be switched with the `uqpay_hosted_checkout_format` filter.
* Fix: customers whose payment fails on the hosted checkout are returned to the checkout page with an error message.
* Fix: the payment attempt ID, payment type and card brand/last 4 are stored on the order using the current UQPAY response fields.
* Fix: webhooks now accept UQPAY's millisecond `x-wk-timestamp` header (previously these could be rejected as stale).
* Fix: a late or out-of-order "failed" or "canceled" webhook can no longer change a paid order to Failed or Cancelled.
* Fix: a payment is only marked as paid when the amount and currency reported by UQPAY match the order; otherwise the order is put on hold for review.
* Fix: a new idempotency key is used when the order total or currency changes before payment.
* Fix: a CANCELLED payment status on return from the hosted checkout is now handled.
* Security: the authentication response is no longer written to the debug log.
* Updated the webhook IP addresses to whitelist (new sandbox and production IPs).
* Tested with WordPress 7.2 and WooCommerce 11.3.

= 1.0.0 =
* Initial release
* Credit/Debit card and QR code payments via hosted checkout
* Webhook support with HMAC-SHA512 signature verification
* WooCommerce refund integration
* HPOS (High-Performance Order Storage) compatible
* WooCommerce Blocks checkout support
