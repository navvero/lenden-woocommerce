=== Lenden for WooCommerce ===
Contributors: navvero
Tags: bkash, nagad, rocket, payment gateway, bangladesh
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take bKash, Nagad, Rocket and other mobile wallet payments straight into your own wallets, confirmed automatically by your self-hosted Lenden server.

== Description ==

Lenden is a self-hosted, open-source payment server for Bangladesh. Buyers send money to your own personal or merchant wallets (bKash, Nagad, Rocket, Upay, CellFin, Tap, OK Wallet, iPay, Pathao Pay), an Android phone that holds the wallet SIM forwards the money-received SMS, and Lenden matches the transaction ID and amount. No payment company sits in between and there is no per-payment fee.

This plugin connects a WooCommerce store to your Lenden server:

* At checkout the buyer is sent to your Lenden payment page for the order total, picks a wallet, sends the money and enters the TrxID.
* When Lenden confirms the payment, it tells the store with a signed webhook and the order moves to Processing, with the wallet, TrxID and payer number in the order notes.
* When the buyer comes back to the store, the plugin also asks Lenden directly, so the order is up to date even if the webhook is late.
* Expired payments mark the order Failed; cancelled payments cancel it; refunds made in Lenden are added to the order as WooCommerce refunds.
* Cancelling an order in the store closes its open Lenden payment.
* Works with the Checkout block and the classic checkout, and with High-Performance Order Storage.

You need your own Lenden server. Lenden is free software; see https://github.com/navvero/lenden.

= Requirements =

* A Lenden server you run, reachable from the store over HTTPS.
* Store currency set to Bangladeshi Taka (BDT). The payment method is hidden for other currencies.

== Installation ==

1. Download `lenden-woocommerce.zip` from your Lenden panel (Apps → WooCommerce plugin) or from the plugin's latest GitHub release (https://github.com/navvero/lenden-woocommerce/releases/latest). In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
2. In Lenden, open Apps and add an app for the store. Copy its API key (shown once) and its webhook secret.
3. In WordPress, go to WooCommerce → Settings → Payments → Lenden. Enter your Lenden server URL, the API key and the webhook secret, enable it and save.
4. The settings page shows the store's webhook URL (`https://your-store/wp-json/lenden/v1/webhook`). Paste it as the app's webhook URL in Lenden. If the app lists allowed domains, add the store's domain. Send a test event (ping) from the app in Lenden to check that the store answers.
5. Place a small test order and pay it.

== Frequently Asked Questions ==

= Why doesn't the payment method show at checkout? =

It is shown only when it is enabled, the server URL and API key are filled in, and the order is in BDT.

= The buyer paid but the order is still Pending payment. =

Check that the webhook URL in Lenden matches the one on the plugin's settings page and that the webhook secret is the same in both places. Lenden lists every delivery and its result on the app's page and retries failed ones for about two days. Turn on the debug log in the plugin settings and look under WooCommerce → Status → Logs (source "lenden").

= An order went On hold. =

The paid amount did not match the order total, Lenden's SMS showed that less money arrived than was asked, or Lenden reversed a payment that was confirmed before its SMS arrived and the money never came. The order notes say which.

= Can I refund from WooCommerce? =

Refund in Lenden (the money goes back from your wallet by hand). The plugin adds the refund to the order when Lenden reports it.

= Does the plugin send data anywhere else? =

No. It talks only to the Lenden server you enter: the order total, order number and the buyer's name, phone and email, so they show on your Lenden payment.

== External services ==

This plugin connects to the Lenden server whose address you enter in its settings. That server is run by you (the store owner), not by the plugin author. When a buyer chooses this payment method, the plugin sends the order id, number and key, the total, and the buyer's name, phone and email to that server to create the payment, and later reads the payment's status from it. Lenden is free software: https://github.com/navvero/lenden

== Changelog ==

= 1.0.4 =
* A buyer whose bank or QR payment is being checked is taken to its page instead of seeing an error when they pay again.
* If WooCommerce can't complete an order, the webhook is no longer answered as done: Lenden sends it again until the order is paid.
* Refunding money a buyer sent by mistake on top of the order total in Lenden no longer adds a refund to the order.
* Two stores using one Lenden app no longer get each other's payment for the same order number; the checkout logs that each store needs its own app.
* A billing email Lenden doesn't accept no longer stops the payment.
* The webhook answers within Lenden's time limit when Lenden is slow, and the note for a short payment is clearer.

= 1.0.3 =
* A repeated webhook no longer cancels an order that is On hold because Lenden reversed its payment, and doesn't hold it again after you release it.
* An order whose paid amount didn't match its total is now linked to that payment: releasing it no longer adds a wrong "already paid" note, and refunds in Lenden reach it.
* An order paid and refunded in Lenden before the store heard of it is cancelled instead of staying Pending payment.
* Order notes for bank transfer and QR payments no longer mention a wallet or an empty TrxID.
* The checkout uses the same order lock as the webhook and the order-received page.

= 1.0.2 =
* A short payment puts the order On hold only once: after you check it and release the order, a later update from Lenden doesn't hold it again.
* If the Lenden server URL redirects (for example http to https, or with or without www), the error now says which address to enter.

= 1.0.1 =
* Orders go On hold when Lenden's SMS shows that less money arrived than the payment asked for.
* Two requests can no longer complete the same order at once (safer order lock, also with an object cache).
* Webhooks for an order's own Lenden payments are applied even if the order was switched to another payment method.
* A new payment is made when the order's last Lenden payment has expired or was cancelled, instead of reusing it.
* The API key is never sent on to a redirect address, and the order-received page waits at most 5 seconds for Lenden.
* The server URL must use https:// (plain http:// only for localhost and .test development addresses).
* Leftover order locks are removed when the plugin is deleted.
* Requires WordPress 6.5 or later; tested up to WordPress 7.2 and WooCommerce 11.4.

= 1.0.0 =
* First release.
