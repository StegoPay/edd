# Crypto payments for Easy Digital Downloads (StegoPay)

Buyers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds the
keys. Orders are completed only from signed webhooks, after the payment is read back through the API with your key.

For Easy Digital Downloads 3.1 or later (tested on EDD 3.7.4, WordPress 7.2, PHP 8.6).

## Install
1. Zip the `stegopay-edd` folder and upload it (**Plugins > Add New > Upload Plugin**), or copy it to
   `wp-content/plugins/`. Activate it.
2. **Downloads > Settings > Payments > Crypto (StegoPay)**: paste your API keys. In the StegoPay dashboard set the
   webhook URL to the one shown at the top (`https://your-store/index.php?edd-listener=cryptocurrency`) and paste its
   signing secret. Test and live can share that URL.
3. **Downloads > Settings > Payments > General**: tick **Cryptocurrency** under *Active Gateways*.
4. Test first: turn on EDD's own **Test Mode** (same page). The plugin then uses your test keys. Buy something, check
   the order turns *Completed*, then turn Test Mode off.

Buyers see the payment method as **Cryptocurrency** (change it with *Checkout label*), with a small, muted "Powered by
StegoPay" line under it that links to stegopay.com. The line is on by default; tick *Powered by: Hide* to remove it.
The gateway id in checkout links stays `cryptocurrency`. The method is hidden at checkout until the keys for the
current mode are in.

## Settings
| Setting | Default | |
|---|---|---|
| Checkout label | Cryptocurrency | what buyers see |
| Checkout description | "Pay with USDT, USDC, Bitcoin and other coins…" | shown under the method |
| Late payments | off | ticked: orders paid in full after the 30-minute price window go **On Hold** instead of completing |
| Powered by | not ticked | ticked: hides the small "Powered by StegoPay" line under the method |

## What happens when
Placing the order creates a *Pending* order and sends the buyer to the checkout. Placing it again with the same cart
reopens the same checkout while it is open; a changed cart gets a new one.

| StegoPay says | Order |
|---|---|
| payment seen, confirming | note |
| paid | **Completed**: transaction id = the payment id; receipt email, download access, sales stats as usual |
| paid after the 30-minute price window | Completed, or On Hold if *Late payments* is ticked |
| paid, but the order total changed since | On Hold, with the difference |
| paid for an order already completed (two checkouts, or an older one paid later) | note to refund the extra one; the order stays Completed |
| paid for a *Failed* or *Abandoned* order (buyer went back, then paid anyway) | Completed |
| paid for an order on hold, refunded, or in another state | On Hold: refund it, or keep it and fulfil |
| ended short | On Hold: ask for the rest or refund |
| expired, nothing paid | note |

Each payment is applied once, however often its webhook repeats. Problems go to **Downloads > Tools > Logs >
Payment Errors**; with EDD's debug mode on, routine steps go to the debug log.

When the buyer comes back from the checkout they see EDD's "Your purchase is processing" page until the webhook
arrives, then the receipt. Going back without paying goes to EDD's *Transaction Failed* page and marks the order Failed.

## Currencies
Payments are priced in US dollars. A store in another currency is converted with the European Central Bank's daily
rate from frankfurter.dev, cached for an hour. The order keeps its own currency and total.

## Refunds
Not automatic: send them from your own wallet, then mark the order refunded in EDD.

## Uninstalling
The plugin's table (`wp_stegopay_claims`, the payment ids already applied) and its settings stay, so a reinstall
won't apply an old payment twice.

## Tests
`php tests/run.php`: the shared logic against a fake store and API, and the EDD adapter against stand-ins for the
EDD and WordPress functions it calls, with its claims table on in-memory SQLite (44 tests).
`tests/e2e/send_webhook.php` posts a signed webhook to a local store, as used in the end-to-end run below.

**End-to-end run (2026-12-31, test mode):** WordPress 7.2 on SQLite with EDD 3.7.4, store currency EUR. A buyer
checkout over HTTP (EDD's own checkout AJAX, then the form post) was sent to the hosted checkout; the payment read back
from the live test API had the converted amount (46.00 EUR -> 48.75 USD at the ECB rate), the order id, purchase key,
amount and currency, and the return links. Checking out again reused it; a changed cart got a new one. A bad signature
and a stale timestamp got 401; a "paid" webhook while the payment was still open changed nothing. After marking it
paid with the test API, the paid webhook completed the order once (transaction id = payment id), and repeats
answered "already recorded". An older checkout paid after that left the order Completed with a paid-twice note. A
buyer who went back (order Failed) and then paid got a Completed order. (That run was before the "Powered by" line,
which was checked separately: shown by default, gone when hidden.)

## License
GPL-2.0-or-later, like Easy Digital Downloads and WordPress. See [LICENSE](LICENSE).
