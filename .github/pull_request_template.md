## What and why

## How I checked it
- [ ] CI passes (PHP lint on 7.4 to 8.6, zip build)
- [ ] Paid a test order end to end (Checkout block and/or classic checkout)
- [ ] Repeated webhooks and the return page leave the order unchanged
- [ ] New strings go through `__()` with the `lenden-woocommerce` text domain
