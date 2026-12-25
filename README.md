# Lenden for WooCommerce

[![CI](https://github.com/navvero/lenden-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/navvero/lenden-woocommerce/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/navvero/lenden-woocommerce)](https://github.com/navvero/lenden-woocommerce/releases/latest)
[![License: GPL v2 or later](https://img.shields.io/badge/License-GPL_v2%2B-blue.svg)](LICENSE)

A WooCommerce payment gateway for [Lenden](https://github.com/navvero/lenden), the self-hosted payment server that takes bKash, Nagad, Rocket and other mobile wallet payments into your own wallets and confirms them from the money-received SMS.

The buyer is sent to your Lenden payment page for the order total; when Lenden confirms the payment, a signed webhook marks the order paid. The WordPress.org description is in [readme.txt](readme.txt).

## Features

- Redirects the buyer to the Lenden checkout (`POST /api/v1/payments`, `externalId` = order id, so a retried checkout reuses the same payment).
- Webhook at `/wp-json/lenden/v1/webhook`: checks `X-Lenden-Signature` (HMAC-SHA256, constant-time compare, at most 5 minutes old), then reads the payment fresh from Lenden and applies it, so events can arrive late, twice or out of order.
  - `payment.paid` → `payment_complete(TrxID)` with a note (wallet, TrxID, payer number, fee). If the paid amount doesn't match the order total the order goes On hold instead, and a paid order goes On hold when Lenden recorded less money than was asked (`paidAmount` below `amount + fee`).
  - `payment.expired` → Failed; `payment.cancelled` → Cancelled (or On hold when Lenden reverses a payment it had confirmed before the SMS came).
  - `payment.refunded` → a WooCommerce refund for the amount refunded in Lenden (never more than the order total, never twice; money the buyer sent on top of what was asked goes back first and isn't part of it).
- The order-received page asks Lenden (`GET /api/v1/payments/:id`) too, in case the webhook is late.
- Cancelling an order in the store cancels its pending Lenden payment. If the order total changed since the last try, the old payment is cancelled and a new one made.
- Payment method hidden unless the order currency is BDT and the server URL and API key are set.
- Checkout block and classic checkout; declares High-Performance Order Storage (HPOS) compatibility.

## Setup

1. Get `lenden-woocommerce.zip` from the [latest release](https://github.com/navvero/lenden-woocommerce/releases/latest) or from your Lenden panel (Apps → WooCommerce plugin), and install it from Plugins → Add New → Upload Plugin. (GitHub's "Source code" downloads are not installable plugins.)
2. In Lenden: Apps → add an app for the store. Copy the API key (`lak_…`, shown once) and the webhook secret (`whsec_…`).
3. In WordPress: WooCommerce → Settings → Payments → Lenden. Enter the Lenden server URL, API key and webhook secret, enable it, save.
4. Copy the webhook URL shown on that page into the app in Lenden. If the app has allowed domains, add the store's domain (the success and cancel URLs point to the store). Send a ping from Lenden to check it.
5. Set the store currency to Bangladeshi Taka (BDT).

Lenden in production only calls public addresses, so the store must be reachable from the Lenden server.

## Releasing

1. Raise the version in `lenden-woocommerce.php` (header and `LENDEN_WC_VERSION`) and in `readme.txt` (Stable tag), and add a changelog entry there. `bin/check-version.sh` checks they agree.
2. Push the matching tag (`v` and the version). The Release workflow builds `lenden-woocommerce.zip` and publishes a GitHub release with it and the changelog entry as notes.
3. Copy that zip to `public/downloads/` in the Lenden repository, so every Lenden panel offers the new version.

## Hooks

- `lenden_wc_payment_body` (filter): the body sent to `POST /api/v1/payments`, with the order as the second argument. Use it to change the description, add metadata or set `expiresInMinutes`.
- `lenden_wc_icon` (filter): an image URL shown next to the method's title.

## Development

`dev/` has a WordPress + WooCommerce stack with the plugin folder mounted live:

```bash
docker compose -f dev/docker-compose.yml up -d
```

```bash
dev/setup.sh
```

The store is at http://localhost:8091 (admin / admin), in BDT with one product. Run Lenden on the same machine with `yarn dev` (port 5173; in development it may call the store's localhost webhook). `dev/mu-plugins/lenden-dev.php` connects the container's requests for `localhost:5173` to the host, so the checkout links Lenden returns open in your browser. In Lenden, create an app with the webhook URL `http://localhost:8091/wp-json/lenden/v1/webhook` and enter its key and secret in the plugin settings.

## Contributing

Bug reports and pull requests are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) first, report security problems privately as described in [SECURITY.md](SECURITY.md), and follow the [code of conduct](CODE_OF_CONDUCT.md).

## License

GPL-2.0-or-later. Copyright (C) 2026 Navvero.
