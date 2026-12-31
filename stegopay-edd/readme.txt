=== StegoPay Crypto Payments for Easy Digital Downloads ===
Contributors: stegopay
Tags: easy digital downloads, crypto, bitcoin, usdt, payments
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take USDT, USDC, Bitcoin and other coins in Easy Digital Downloads. The money goes to wallets whose keys are on your own server.

== Description ==

Buyers pick **Cryptocurrency** at checkout and pay on a hosted checkout. Your StegoPay signer, on your own server,
holds the wallet keys: StegoPay never holds your money.

* Orders complete from signed webhooks, after the payment is read back through the API with your key.
* Each payment is applied once, however often its webhook repeats.
* Prices are charged in US dollars; other store currencies are converted with the European Central Bank's daily rate.
* Uses EDD's own Test Mode: test keys while it is on, no real coins.

Needs a StegoPay account and its signer running on your server.

Refunds are not automatic: send them from your own wallet, then mark the order refunded.

== External services ==

* StegoPay API (https://api.stegopay.com): creates and reads payments when a buyer checks out and when a webhook arrives. Sends the order total, number, id, purchase key and the return links. Terms: https://stegopay.com/terms, privacy: https://stegopay.com/privacy
* frankfurter.dev (European Central Bank reference rates): fetched at most once an hour per currency when the store currency is not US dollars. Sends only the currency code.

== Installation ==

1. Upload the plugin and activate it.
2. Downloads > Settings > Payments > Crypto (StegoPay): paste your API keys, set the webhook URL shown there in the StegoPay dashboard and paste its secret.
3. Downloads > Settings > Payments > General: tick Cryptocurrency under Active Gateways.

== Changelog ==

= 0.2.0 =
* A small "Powered by StegoPay" line under the payment method at checkout. On by default; hide it under Downloads > Settings > Payments > Crypto (StegoPay).

= 0.1.0 =
* First release.
