---
description: "Contributor architecture invariants, layering boundaries, signing/parity rules, and verification gates for PaymentsIyzico."
---

# PaymentsIyzico Contributor Guide

Authoritative development rules for `site/modules/PaymentsIyzico` (`ProcessWire\PaymentsIyzico`, `Totoglu\PaymentsIyzico\*`). Refer to [API.md](API.md) for contracts and [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for system topology.

---

## 1. Layering & Scope Invariants

- **Driver-Only Scope:** Limit `PaymentsIyzico` strictly to implementing `Payments` gateway interfaces (`PaymentGatewayInterface`, `SavedSourceGatewayInterface`, `InstallmentGatewayInterface`, `SubscriptionGatewayInterface`, `MarketplaceGatewayInterface`, `WebhookGatewayInterface`, `TransactionStatusGatewayInterface`).
- **No Local Persistence or UI:** Never add custom SQL tables, `Entries` blueprints, Process modules, routes, or JS/CSS assets; route all persistence, encryption, and admin configuration through `Payments`.
- **Forbidden Terminology (`LayeringTest.php`):** Maintain zero occurrences across `.php`, `.md`, `.json`, and `.neon` files of external PSP competitor names, unrelated CMS/framework/icon names, unrelated sibling modules, or placeholder markers.
- **Zero Reverse Coupling:** Core `Payments` code must never contain references to `PaymentsIyzico` or iyzico driver internals.

---

## 2. Driver, Signing & Parity Invariants

- **Pure Static Metadata & Pull-Discovery Boot:** Keep `PaymentsIyzico.info.php` purely static (`'autoload' => false, 'singular' => true, 'paymentsDriver' => true`), register `Totoglu\PaymentsIyzico` -> `src/` in `__construct()`/`wired()`/`init()`/`gateway()`, and attach `Payments::registerDrivers` lazily in `init()`.
- **Injected SSRF Transport:** Perform all outbound API requests through `IyzicoHttpClient` backed by `HttpTransportInterface` (`Payments::http()`), validating base URLs with `IyzicoHttpClient::validateBaseUrl()`.
- **Mandatory Basket Parity:** Always route item/order totals through `IyzicoBasketBuilder` (`Money::allocate()` + `assertParity()`) so `sum(basketItems[].price_minor) === paidPrice_minor`.
- **Strict Capability Honesty:** Reject unsupported operations cleanly with `WireException` (such as partial `capture()` and `pauseSubscription()`) matching `GatewayCapabilities`.
- **Webhook Authenticity:** Always verify `X-IYZ-SIGNATURE-V3` through `IyzicoAuthSigner::verifyWebhookSignature()` before constructing `WebhookEvent`.

---

## 3. i18n & Verification Gates

- Begin every PHP test file under `tests/` with `<?php // __(file-not-translatable)`.
- Run verification sequentially against the shared workspace:

```bash
php vendor/bin/wire version --json
./vendor/bin/phpstan analyse -c site/modules/PaymentsIyzico/phpstan.neon --no-progress --memory-limit=1G
./vendor/bin/pest site/modules/PaymentsIyzico/tests
php vendor/bin/wire boost:validate --module=PaymentsIyzico --strict --json
```
