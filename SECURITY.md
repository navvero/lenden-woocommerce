# Security policy

This plugin marks store orders paid, so a bug that lets someone get an order marked paid without paying, forge a webhook or read store data matters a lot. Thank you for reporting it privately.

## Reporting a vulnerability
Use GitHub's private reporting: **Security → Report a vulnerability** on this repository. Please include:
- what an attacker can do and what they need (nothing, a customer account, the webhook URL),
- steps or a small proof of concept against a local WordPress and Lenden,
- the plugin version or commit you tested.

Don't open a public issue, and don't test against stores you don't own.

## What to expect
We aim to reply within a few days, agree on a fix and a date with you, and credit you in the release notes if you wish.

## Supported versions
Only the latest release receives fixes. Update the plugin when a new version comes out.

## Scope
In scope: this repository (the plugin). Problems in the Lenden server itself go to the [Lenden repository](https://github.com/navvero/lenden/security).
