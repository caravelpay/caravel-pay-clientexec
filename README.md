# Caravel Pay for Clientexec

- Docs: <https://caravelpay.app/docs/integrations#clientexec>
- Download and checksums: <https://caravelpay.app/plugins/#clientexec>
- Status: beta. It passes our tests against a stand-in of the platform and has not yet run on a production install. Tell us if anything looks off.
- Questions: [hello@caravelpay.app](mailto:hello@caravelpay.app)

An offsite payment gateway for Clientexec: clients pay invoices by card, Apple Pay or Google Pay on the
hosted Caravel Pay checkout, and you get paid in USDC on Polygon (or in the token the buyer paid with),
minus the 2% Caravel fee. Only your payout wallet is needed: the plugin connects to Caravel Pay by itself the
first time a client pays.

- **Minimum Clientexec version: 7.3** (PHP 8.2 or later, with `curl` and `json`).
- **Currency:** invoices in US dollars, and in EUR, GBP, CAD, AUD, NZD, SEK, NOK, DKK, CHF, PLN, CZK, HUF, RON,
  HKD, SGD, MXN, BRL, ZAR, ILS, INR, THB, MYR, PHP, TRY, JPY or KRW (see *Invoices that aren't in US dollars*).
- **Account:** none. There is no Caravel Pay account, dashboard or API key.

## Set up

1. Upload the `caravelpay` folder to `plugins/gateways/` on your Clientexec server
   (`plugins/gateways/caravelpay/PluginCaravelpay.php` must exist).
2. In the admin go to **Settings › Plugins › Gateways**, choose **Caravel Pay**.
3. Enter your **Payout Wallet** (a Polygon address you control, starting with `0x`), set
   **One-Time Payments** (and **In Signup** if you want it at checkout) and save.
4. Pay a small invoice as a client. The first payment connects the store (POST /v1/connect) and sends
   the client to the hosted checkout; the invoice is marked paid when the signed webhook confirms it.

| Setting | What it does |
|---|---|
| Payout Wallet | Every payout goes here. A new wallet connects again on the next payment: new payments go to it, payments already started finish on the old one (the old credentials stay valid 7 days for their webhooks). |
| Reconnect Code | Optional. Change it to any new value to get new credentials for the same wallet on the next payment. |
| Who Pays The Fees | Seller pays everything (the default), Split (the card provider's fee is added to the client's total) or Buyer pays everything (the 2% Caravel fee is added too). Card surcharges are restricted in some countries: check your local rules first. |
| Signup Name | The name clients see. Default: *Card, Apple Pay or Google Pay*. |

The plugin keeps its credentials and the merchant status in its own table, `caravelpay_settings`
(created on first use); the secret is encrypted with `Clientexec::encryptString()`. Staging only: set
`CARAVELPAY_API_BASE` (an `https://` origin, or `http://127.0.0.1:…`) as an environment variable.

## How invoices update

Caravel Pay sends signed webhooks to `https://<your Clientexec>/plugins/gateways/caravelpay/callback.php`.
The plugin verifies the signature, re-reads the checkout with the signed API (`GET /v1/checkouts/{id}`)
and only then records the result on the invoice:

| Checkout status | Clientexec |
|---|---|
| `paid` | **Payment accepted** for the checkout amount (transaction id = checkout id; the description has the payout amount and its Polygonscan link). Partial payments and overpayments are handled by Clientexec as usual. |
| `underpaid`, `review` | **Payment pending**, with how much arrived. Nothing is applied until the checkout is paid. |
| `expired` | A rejected attempt is logged; the invoice is not changed and the client can pay again. |

Each checkout's `order_id` is `ce<invoice>-<amount in cents>-<attempt>`, for example `ce1042-1999-1`;
paying again after an expired checkout uses `-2`. Refunds aren't available through the gateway: send
them from your wallet.

## Invoices that aren't in US dollars

Invoices go to Caravel Pay in the client's currency. Anything but US dollars is converted once, when the
checkout is created, and that amount is fixed for the checkout: your client is charged in US dollars and
you are paid in USDC. Clientexec sends the client straight to the checkout, which shows both prices
before they pay ("€45.00, charged as $48.60 USD").

- **Payment accepted** is recorded for the invoice amount in the invoice currency, from the checkout's
  status; its description names both figures. Nothing is recorded if the invoice is no longer in the
  currency the checkout was created with.
- **Payment pending** entries for an underpaid checkout carry no amount: what arrived is counted in US
  dollars and is in the entry's text.
- When no confirmed exchange rate is available, the checkout isn't created and the client is asked to
  try again shortly.

## Switching from PayGate

PayGate offers no Clientexec gateway, so there is nothing to migrate. If you sent PayGate payment
links for Clientexec invoices, stop sending new ones once Caravel Pay works; links already sent keep
working on PayGate's side.

## Troubleshooting

- **The client sees "This payment method is temporarily unavailable"**: connecting failed. The
  reason is in the Clientexec log (`plugin_caravelpay` lines): the wallet was refused, the server can't
  reach `api.caravelpay.app`, or too many attempts.
- **Invoices stay unpaid after paying**: the webhook isn't reaching `callback.php` (firewall, CDN,
  maintenance mode). Webhooks are retried for 24 hours.

Support: hello@caravelpay.app with your Clientexec URL and the invoice number.

## Changelog

- 1.2.1: wording only (the fee is described as the 2% Caravel fee). Payments work exactly as in 1.2.0.
- 1.2.0: invoices in other currencies. They go to Caravel Pay as they are and are converted to US dollars at
  checkout; the payment is recorded in the invoice currency.
- 1.1.0: new setting "Who Pays The Fees" (seller, split or buyer).
- 1.0.0: first release.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-clientexec/releases/latest): `caravel-pay-clientexec.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#clientexec>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/integrations#clientexec>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

MIT. See `LICENSE`.
