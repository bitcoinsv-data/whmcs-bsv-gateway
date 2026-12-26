# Bitcoin SV (BSV) payment gateway for WHMCS

This gateway lets clients pay WHMCS invoices with Bitcoin SV (BSV). The money goes to addresses of your own wallet. The gateway never holds funds and needs no private key.

Each invoice gets its own address. The address comes from the account extended public key (xpub) of your wallet. Your server checks each invoice address through public blockchain data services and marks the invoice paid when enough BSV has arrived, with the confirmations you set.

## Requirements

- WHMCS 8.13, 9.0 or 9.1, with its cron job running (WHMCS recommends every five minutes)
- PHP 8.1 or newer with the `gmp` and `curl` extensions
- A wallet that shows its account xpub and lets you raise its gap limit

Tested on WHMCS 8.13.9, 9.0.11 and 9.1.3 with PHP 8.3 and MariaDB 10.11.

## Prepare your wallet

1. Copy the account xpub of your wallet. Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.
2. Raise the gap limit of your wallet. Most wallets track only about 20 unused addresses. The gateway gives an invoice an address when the client presses Pay Now, so after 20 unpaid invoices in a row your wallet stops showing new payments. Raising the gap limit in your wallet fixes this.

## Install

1. Unzip the release ZIP and upload its `modules` and `includes` folders to your WHMCS folder. They add the file `modules/gateways/bitcoinsv.php`, the folder `modules/gateways/bitcoinsv/` and the file `includes/hooks/bitcoinsv.php`.
2. In the admin area, open Configuration > Apps & Integrations, find Bitcoin SV (BSV) and click Activate.
3. Paste your xpub, tick Show on Order Form and click Save Changes.
4. Press Test Setup. Setup is complete when no line has a cross. The Cron line gets its tick after the next run of the WHMCS cron job. To check the xpub, you can paste the first receiving address of your wallet into the field above the button.

While the client has the payment page open, payments are checked from the page. The WHMCS cron job checks the payments of clients who closed it, so you add no cron line of your own.

## Settings

| Field | Meaning |
| --- | --- |
| Account extended public key (xpub) | From your wallet. Required when Test Mode is off. |
| Policy Speed | How many confirmations a payment needs before the invoice is marked paid. Medium Speed (default): 1 confirmation. Low Medium Speed: 2 confirmations. Low Speed: 6 confirmations. |
| Underpayment Tolerance (%) | Percentage of invoice total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount. 0 to 100. Default 0. |
| Test Mode | Invoices get addresses of the BSV test network. Leave it off with your live xpub. |
| Test account extended public key (tpub) | Required when Test Mode is on. |

Show on Order Form, Display Name and Convert To For Processing are WHMCS's own settings. The gateway finds a BSV price for the currencies that CoinGecko lists. For another currency, choose one of those in Convert To For Processing: the BSV amount then comes from the converted total, and the payment is still recorded in the currency of the invoice.

## Update

Replace the files with the files of the new release. Settings and payment records are kept.

## Turn off or remove

1. Untick Show on Order Form, and press Test Setup from time to time until Open payments shows 0. The gateway checks payments only while it is active, so a payment that arrives after you deactivate it is not recorded.
2. Deactivate the gateway in WHMCS.
3. Delete the file `includes/hooks/bitcoinsv.php`, then the file `modules/gateways/bitcoinsv.php` and the folder `modules/gateways/bitcoinsv/`.

The tables `mod_bitcoinsv_invoice`, `mod_bitcoinsv_output` and `mod_bitcoinsv_cache` are kept, because they hold payment records and the key of the payment page links. Drop them by hand if you do not need them.

## How payments are recorded

Each step is written to Billing > Gateway Log. What needs your attention is also written to WHMCS's Activity Log, with the invoice number.

- Paid: the BSV amount is fixed when the payment page first shows the address, rounded up to the next satoshi, and is valid for 15 minutes. A payment that arrives in time, with the confirmations you set, is added to the invoice with its transaction id, and WHMCS marks the invoice paid.
- Paid over: the invoice amount is recorded and the invoice is paid. The Activity Log says how much more was received. Refunds are made from your own wallet.
- Paid partial: every payment to the address is added up. The page shows how much is still due, and the client sends the rest to the same address at the same price. A total within your tolerance counts as full payment. If the price runs out while the payment is still short, the invoice stays unpaid, nothing is recorded on it and the page tells the client to contact you.
- Paid late: when the price has run out and the payments made in time plus the payments made after it reach the amount, the total is noted as paid late and never pays the invoice. The page tells the client to contact you. A payment that the first check after the price ran out finds counts as made in time, because the gateway cannot tell when it was sent. You add the payment to the invoice yourself, or refund from your wallet.
- New price: when the price has run out and no payment has been found on the address, the page sets a new price by itself when the countdown ends, after it checks the address. Once a payment is seen the price stays locked. A page that stays open for 24 hours stops checking and hides the address: the client reloads it before paying.
- Paying again: after a payment that was short, late, dropped or not confirmed in time, or when a paid invoice has a balance again, Pay Now gives the client a new address for the balance of the invoice.
- Watched for 24 hours: an address is checked until 24 hours after its price ran out, and once more after that. The address of a paid invoice is also checked until its payments have 6 confirmations, whichever comes later. Money sent after that stays in your wallet.
- Failed to confirm: a full payment made in time that has no confirmation 24 hours after the price ran out is noted as Invalid. The invoice stays unpaid and the page tells the client to contact you.
- Money after the invoice was paid: it is added to the invoice as a payment of its own once it has the confirmations you set, and WHMCS keeps it as the client's credit. Money for an invoice that was paid another way, cancelled or deleted is noted in the Activity Log and not recorded. If you set such an invoice back to Unpaid within the 24 hours, its payments are judged again.
- Dropped: a payment that is missing from two complete answers of the data services 120 seconds apart stops counting before the invoice is paid. The Activity Log gets a line and the page tells the client.
- Invalid: if a payment that settled an invoice is no longer on the chain, the gateway asks every data service for the transaction by its id. The payment is noted as invalid only when none has it and at least one other answered that it does not. This applies until the payment has 6 confirmations. The Activity Log gets the line "Payment invalid: transaction <txid> is no longer on the chain. Do not deliver until it is back on the chain." The invoice stays paid: you decide what to do. If the transaction is found again, the log says so.
- Automatic cancellation: WHMCS 9.1 does not cancel an overdue invoice by itself while a payment waits for its confirmations. Older versions can cancel it: the payment is then noted in the Activity Log for you to review.
- Returning from a wallet app does not mark an invoice paid. Only the chain check does.
- Refunds are made from your own wallet. Recurring invoices are paid one by one by the client: the gateway cannot charge a wallet.

The client gets WHMCS's own Invoice Payment Confirmation email. The gateway sends no email itself.

## Languages

The payment page is in English. For another language, copy `modules/gateways/bitcoinsv/lang/english.php` to a file with the name of the WHMCS language, for example `french.php`, and translate its texts.

## External services

Payments are read from public BSV data services: WhatsOnChain, BananaBlocks and Bitails. If one does not answer, the next one in the list is asked. Prices come from CoinGecko. BananaBlocks is asked only when CoinGecko gives no price. All calls come from your server, which needs outbound HTTPS to these hosts.

The settings page credits CoinGecko with a link to coingecko.com, as CoinGecko's API terms require. The payment page shows no credit.

If no source has a price in the currency of an invoice, the payment page shows no address and the Activity Log says so. The client can still pay with another payment method.

## Development

- `php tests/run.php` runs the offline tests. They need no network, no database server and no WHMCS.
- `php bin/build-zip.php` builds the release ZIP in `dist/`. It refuses text files with Windows line endings. The repository sets LF line endings in `.gitattributes`.
- The constant `BITCOINSV_API_BASE_URL`, defined in WHMCS's `configuration.php`, sends all API calls to another base URL, for example a local test server. The host of the real URL becomes the first path part.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Support

Open an issue on the GitHub page of this repository.

## License

Apache License 2.0. See [LICENSE](LICENSE).

The QR code drawing in `modules/gateways/bitcoinsv/lib/qr.php` follows the QR Code generator library by Project Nayuki, MIT License. Its notice is in that file.
