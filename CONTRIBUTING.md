# Contributing to Lenden for WooCommerce

Thanks for helping. This plugin decides when a store order counts as paid, so changes are judged first on correctness and safety, then on everything else.

## Before you start
- **Bugs:** open an issue with steps to reproduce, what you expected and what happened. Never paste real API keys (`lak_…`), webhook secrets (`whsec_…`), phone numbers, TrxIDs or server addresses; replace them with made-up ones.
- **Security problems:** don't open an issue. Follow [SECURITY.md](SECURITY.md).
- **New features:** open an issue first and describe the problem it solves. The plugin only wraps Lenden's public API and webhooks; anything that needs a change in Lenden itself belongs in the [Lenden repository](https://github.com/navvero/lenden).

## Set up
`dev/` runs WordPress and WooCommerce in Docker with this folder mounted live; see **Development** in the [README](README.md). Run a Lenden server on the same machine to pay test orders end to end.

## How the code is organised
- `lenden-woocommerce.php`: plugin header, HPOS and Checkout block declarations, loading.
- `includes/class-lenden-api.php`: the REST client (`POST /api/v1/payments`, `GET …/:id`, `?externalId=`, `…/cancel`).
- `includes/class-lenden-gateway.php`: settings, checkout, and `apply_payment()`, the one place that moves an order to match its Lenden payment.
- `includes/class-lenden-webhook.php`: the signed webhook route; it re-reads the payment from Lenden before acting.
- `includes/class-lenden-blocks.php` and `assets/js/blocks.js`: the Checkout block integration (no build step).

A few rules that reviews check:
- Order state changes only through `Lenden_Gateway::apply_payment()`, and every path stays safe to run twice (webhook retries, the return page and the webhook can arrive in any order).
- Never trust a webhook body for state: check the signature, then read the payment from the API.
- WordPress coding style, escaping on output, sanitising on input, and every string through `__()` with the `lenden-woocommerce` text domain.
- Code must keep running on PHP 7.4 and WordPress/WooCommerce versions in the plugin header.
- Repository content (code, comments, docs, commit messages) is in English.

## Pull requests
1. Fork, branch from `main`, keep the change focused on one thing.
2. CI lints every PHP file on PHP 7.4 to 8.6 and builds the zip; it must pass.
3. Describe what changed and why, and how you checked it (which checkout, which payment states).
4. By opening a pull request you agree that your contribution is licensed under the project's license, [GPL-2.0-or-later](LICENSE).
