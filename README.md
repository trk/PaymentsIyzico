# PaymentsIyzico

> **Documentation:** [docs.totoglu.com/payments/driver-iyzico/](https://docs.totoglu.com/payments/driver-iyzico/)

Official iyzico gateway driver module for `Payments`, providing direct card charges, 3D Secure and Checkout Form handoffs, BIN installment queries, `/cardstorage/card` saved card tokenization, recurring subscriptions, B2B `billingAddress`/`taxId` mapping, marketplace splits (`subMerchantKey` / `subMerchantPrice`), sub-merchant onboarding (`/onboarding/submerchant`), item payout approval (`/payment/iyzipos/item/approve`), transaction status reconciliation, commission fee/net extraction, largest-remainder basket parity calibration, `IYZWSv2` request signing, and `X-IYZ-SIGNATURE-V3` webhook verification.

---

## Requirements

- **PHP:** `>= 8.4`
- **ProcessWire:** `>= 3.0.271`
- **Module Dependencies:** `Payments` (`trk/processwire-payments`, providing `Currency` `Money` utilities)

`PaymentsIyzico` introduces zero custom SQL tables, zero `Entries` blueprints, and zero frontend JS/CSS assets; all storage, routing, and admin UI run through `Payments`.

---

## Installation

```bash
composer require trk/processwire-payments-iyzico
php vendor/bin/wire module:install --name=PaymentsIyzico
```

Enabling the module declares `'autoload' => false, 'singular' => true, 'paymentsDriver' => true` so `Payments` pulls it on demand when `DriverRegistry` boots, attaching an after-hook on `Payments::registerDrivers` during `init()` to register `IyzicoGateway` (`driverKey = 'iyzico'`).

---

## Quick Start

Configure an active `payments-gateways` entry in `Setup > Payments > Gateways` with driver `'iyzico'` (for example handle `iyzico_tr`):

```php
<?php

declare(strict_types=1);

use ProcessWire\Payments;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Domain\PaymentIntentRequest;

$payments = Payments::requireInstance();

$amount = Money::fromMajor('1499.00', 'TRY');

// 1. Optional: inspect installment plans by card BIN prefix
$options = $payments->installments('iyzico_tr', '554960', $amount);

// 2. Initiate checkout or 3DS charge
$transaction = $payments->purchase(new PaymentIntentRequest(
	amount: $amount,
	gatewayHandle: 'iyzico_tr',
	payableModule: 'Orders',
	payableType: 'order',
	payableId: '904',
	payableReference: 'ORD-904',
	idempotencyKey: 'ord-904-iyzico-1',
	returnUrl: 'https://example.com/checkout/complete',
	customerEmail: 'buyer@example.com',
	customerName: 'Deniz Buyer',
	installments: 3
));
```

### Basket Parity, B2B Billing, Status Reconciliation & Marketplace Splits

- **Basket Parity (`IyzicoBasketBuilder`):** Allocates `Currency` `Money` minor units across basket line items using `Money::allocate()` largest-remainder distribution so item totals always match `paidPrice` exactly down to the minor unit without rounding drift.
- **B2B Billing & Commission Extraction:** Maps `PaymentIntentRequest::$billingAddress` and `$taxId` onto iyzico buyer/billing payloads and extracts merchant commission `feeMinor` and `netMinor` from settled responses.
- **Transaction Status Reconciliation (`TransactionStatusGatewayInterface`):** Implements `fetchTransactionStatus()` so `payments:transactions:reconcile` can reconcile stale pending/3DS checkouts.
- **Marketplace Splits (`MarketplaceGatewayInterface`):** Maps `PaymentIntentRequest::$splits` to `basketItems[].subMerchantKey` / `subMerchantPrice`, onboards sub-merchants via `/onboarding/submerchant` (`createSubMerchantAccount()`), and approves item payouts via `/payment/iyzipos/item/approve` (`createTransfer()`, called via `Payments::createMarketplaceTransfer()`).

---

## Configuration (`SchemaForm` Keys)

Configure credentials in `Setup > Payments > Gateways` (supporting `SecretBox` `$env:VAR`, `$config:key`, and `enc:v1:` encrypted storage):

| Setting | Type | Default | Description |
|---|---|---|---|
| `api_key` | `password` (secret) | `''` | iyzico API key (`apiKey`). |
| `secret_key` | `password` (secret) | `''` | iyzico secret key used for `IYZWSv2` HMAC signing and `X-IYZ-SIGNATURE-V3` webhook verification. |
| `sandbox_base_url` | `url` | `'https://sandbox-api.iyzipay.com'` | HTTPS `*.iyzipay.com` sandbox API endpoint (`mode !== 'live'`). |
| `live_base_url` | `url` | `'https://api.iyzipay.com'` | HTTPS `*.iyzipay.com` production API endpoint (`mode === 'live'`). |
| `default_locale` | `select` | `'tr'` | API and Checkout Form locale (`'tr'` or `'en'`). |
| `webhook_tolerance_seconds` | `integer` | `300` | Maximum allowed `iyziEventTime` replay tolerance in seconds (`30`–`86400`). |
| `merchant_id` | `text` | `''` | Optional iyzico merchant ID used as fallback when subscription webhooks omit `merchantId`. |

---

## Hooks and Events

`PaymentsIyzico` registers `IyzicoGateway` on the `Payments::registerDrivers` hook:

- Payment, installment, saved source, and subscription lifecycle events fire through standard `Payments` hooks (`afterPurchase`, `afterRefund`, `afterVoid`, `afterFailure`, `afterSubscribe`, `afterPlanSwitch`, `afterCancel`, `onWebhookEvent`).
- Note driver capability bounds: partial capture and subscription pause (`pauseSubscription`) throw `WireException` because the upstream iyzico REST API does not expose partial capture or pause endpoints (`capture()` is supported only for settling pending 3DS/Checkout Form authorizations). Likewise, because iyzico does not issue invoice PDFs (`handlesInvoicing = false`), `$payments->listInvoicesForUser()` and `$payments->resolveInvoicePdfUrl()` surface stored merchant invoice URLs cleanly while `$payments->customerPortalUrlForUser()` resolves the signed local `Payments` self-service portal for iyzico subscriptions.
- Direct module access: `$modules->get('PaymentsIyzico')->gateway()` returns `IyzicoGateway`.

---

## Security & Webhooks

- **`IYZWSv2` Request Signing (`IyzicoAuthSigner`):** Signs `randomKey + uriPath + jsonBody` with HMAC-SHA256 using `secret_key`, sending the encoded authorization header (`IYZWSv2 ...`) and `x-iyzi-rnd` header.
- **Webhook Verification (`X-IYZ-SIGNATURE-V3`):** Validates `X-IYZ-SIGNATURE-V3` via HMAC-SHA256 across both payment webhook structures and subscription webhook notifications (`isSubscriptionWebhookPayload()`), and enforces replay tolerance (`webhook_tolerance_seconds`, default `300`s) when `iyziEventTime` is supplied.
- **SSRF Transport:** Every API request routes through `IyzicoHttpClient` -> `Payments::http()` (`HttpTransportInterface`), enforcing HTTPS, DNS pinning, CIDR/CGNAT blocking, and disabled redirects.

---

## Architecture and Reference

- [API Reference](API.md) — Public methods on `PaymentsIyzico`, `IyzicoGateway`, `IyzicoAuthSigner`, `IyzicoBasketBuilder`, and `IyzicoHttpClient`.
- [Architecture Guide](docs/ARCHITECTURE.md) — Layering boundaries, request signing, largest-remainder basket parity, and Mermaid diagrams.
