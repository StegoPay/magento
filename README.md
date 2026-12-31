# Crypto payments for Magento Open Source (StegoPay)

Customers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds
the keys. Orders are invoiced only from signed webhooks, after the payment is read back through the API with your key.

> **Beta.** Tested end to end in a real Magento Open Source 2.4.9 store (PHP 8.5, MySQL 8.4, OpenSearch 3) against
> StegoPay in test mode, with a EUR store currency. No real-money run yet: start in test mode and tell us what breaks.

Requires Magento Open Source / Adobe Commerce 2.4 with PHP's `bcmath` and `curl` extensions.

## Install
```
composer config repositories.stegopay vcs https://github.com/StegoPay/magento
composer require stegopay/module-cryptocurrency
bin/magento module:enable StegoPay_Cryptocurrency
bin/magento setup:upgrade
bin/magento setup:di:compile          # production mode only
bin/magento cache:flush
```
(Or copy this repository to `app/code/StegoPay/Cryptocurrency/` and run the same `bin/magento` commands.)

Then **Stores > Configuration > Sales > Payment Methods > Cryptocurrency (StegoPay)**:
1. Paste your test API key. In the StegoPay dashboard set the webhook URL to the one shown at the top of the group
   (`https://<your store>/cryptocurrency/webhook`) and paste its signing secret. Test and live webhooks can share it.
2. Set **Enabled** and **Test mode** to Yes and save. Place a test order, check it turns *Processing* with an invoice,
   then add your live keys and set **Test mode** to No.

Customers see the payment method as **Cryptocurrency** (change it with *Title*), with a small, muted "Powered by
StegoPay" line under it that links to stegopay.com. The line is on by default; set *Powered by* to No to hide it. The
page they pay on is StegoPay's hosted checkout.

## Settings
| Setting | Default | |
|---|---|---|
| Test / live API key and webhook signing secret | | stored encrypted, like Magento's own payment keys |
| Test mode | Yes | which keys start payments; webhooks are checked against both secrets |
| Accept late payments | Yes | paid in full after the 30-minute price quote ran out: invoiced; No: put on hold |
| Powered by | Yes | the small "Powered by StegoPay" line under the payment method at checkout |
| Applicable countries, min/max order total, sort order | | as for other payment methods |

The keys, test mode and late payments are global (default scope); title, enabled and *Powered by* can differ per website or store view.

## What happens when
Placing the order sends the customer to the checkout. The order waits in **Pending Payment**; no order email is sent
yet. Coming back without paying gives the customer their cart back. If no checkout can be started (the API can't be
reached, the amount is under USD 0.50), the order is cancelled and the cart restored.

| StegoPay says | Order |
|---|---|
| payment seen, confirming | comment (not shown to the customer) |
| paid | invoice created and paid, capture transaction id = the payment id, **Processing**; order and invoice emails sent |
| paid after the 30-minute price quote | as paid, or on hold if *Accept late payments* is No |
| paid for an order already paid (two checkouts, even for another total) | comment to refund the extra one; status unchanged |
| paid, but the order total changed since | on hold, with the difference |
| paid for an order that was cancelled | comment and a log line: refund it, or create a new order for the customer |
| ended short | on hold: ask for the rest or refund |
| expired, nothing paid | comment |

"On hold" means Magento's *On Hold* state with the status **Crypto payment: check needed** (added on install). After
checking, press **Unhold**: the order goes back to Pending Payment, and you can invoice it by hand. A new payment for
an order on this hold is still applied.

Each payment is applied once, however often its webhook repeats. Problems are written to `var/log/stegopay.log`.

**Pending Payment lifetime.** Magento's cron cancels unpaid Pending Payment orders after *Stores > Configuration >
Sales > Sales > Orders Cron Settings > Pending Payment Order Lifetime* (8 hours by default), but a checkout link lasts
24 hours. So the module sets that lifetime to 1440 minutes (24 hours) when it is installed, or on the
`bin/magento setup:upgrade` that brings version 0.3.0. It only raises it: a lifetime of 1440 or more is left as it is.
It is written at the default scope, and a lower value set for a website or store view is raised too. This happens
once, so you can change the setting afterwards and the module won't touch it again. It applies to all Pending Payment
orders, not only crypto ones. If you set it lower, a payment can arrive for an order the cron already cancelled; that
case is commented and logged (see the table).

## Currencies
Payments are priced in US dollars. The order's own currency (what the customer saw) is converted with the European
Central Bank's daily rate from frankfurter.dev, cached for an hour; the order keeps its own currency and total.
Magento's own currency rates are not used: a fresh install ships rates from years ago (EUR to USD 1.415), which would
overprice orders in shops that never update them.

## Refunds
Not automatic: send them from your own wallet, then create an offline credit memo on the invoice.

## Uninstalling
`bin/magento module:disable StegoPay_Cryptocurrency`. The module's two tables and the order status stay, so orders
paid after a re-enable still match.

## Tests
```
php tests/run.php        # no Magento needed
```
The shared logic against a fake store and API (24 tests, the same as the other StegoPay plugins), and the Magento
adapter against stand-ins for Magento's order repository, orders, payments, DB connection (in-memory SQLite built from
`etc/db_schema.xml`), cache and logger, and the setup patch that raises the Pending Payment lifetime against Magento's
`core_config_data` table in SQLite. `tests/e2e/send_webhook.php` posts a signed webhook to a local store
the way StegoPay does.

## License
OSL-3.0, the licence of Magento Open Source itself. See [LICENSE](LICENSE).
