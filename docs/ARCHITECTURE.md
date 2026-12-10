# PaymentsIyzico Architecture

## Overview & Layering Boundaries

`PaymentsIyzico` is a self-contained driver module layered strictly above `Payments` (and `Currency` `Money` allocation utilities).

- **Zero Custom Persistence or UI:** Adds zero SQL tables, zero `Entries` blueprints, zero routes, and zero JS/CSS assets. All configuration (`payments-gateways`), secret encryption (`SecretBox`), ledger locking (`PaymentsTableManager`), and admin UI live in `Payments`.
- **One-Way Coupling:** Depends exclusively on `Payments` contracts and DTOs (`PaymentGatewayInterface`, `SavedSourceGatewayInterface`, `InstallmentGatewayInterface`, `SubscriptionGatewayInterface`, `MarketplaceGatewayInterface`, `WebhookGatewayInterface`, `TransactionStatusGatewayInterface`, and `HttpTransportInterface`). Neither `Payments` nor sibling modules contain references to `PaymentsIyzico`.

```mermaid
flowchart LR
	WP["Payments (Orchestrator & Ledger)"] -->|"Payments::registerDrivers"| Mod["ProcessWire\PaymentsIyzico"]
	Mod --> GW["IyzicoGateway (7 Driver Contracts)"]
	GW --> BB["IyzicoBasketBuilder (Money::allocate Parity)"]
	GW --> HC["IyzicoHttpClient (validateBaseUrl & Error Mapping)"]
	HC --> AS["IyzicoAuthSigner (IYZWSv2 & V3 Webhook HMAC)"]
	HC --> HT["Payments::http() (WireHttpTransport SSRF Guard)"]
	HT --> API["iyzico Sandbox / Live REST API (HTTPS)"]
	API -.->|"POST /_payments/webhook/{handle}"| WPR["Payments WebhookProcessor"]
	WPR --> GW
```

---

## Boot & Lazy Registration Lifecycle

1. **Autoloading & Metadata (`PaymentsIyzico.info.php` / `__construct()`):** Declares `'autoload' => false, 'singular' => true, 'paymentsDriver' => true` so `Payments` loads it on demand when drivers boot. Registers PSR-4 namespace `Totoglu\PaymentsIyzico` -> `src/` via `WireClassLoader`. Keeps `PaymentsIyzico.info.php` strictly static without eager class compilation.
2. **Driver Hook (`init()`):** Hooks `Payments::registerDrivers` so `IyzicoGateway` is instantiated only when `DriverRegistry` boots on demand.
3. **Transport Injection:** Binds `Payments::http()` to `IyzicoGateway`, allowing tests to swap deterministic HTTP stubs via `Payments::setHttpTransport()`.

---

## Request Signing, Basket Parity & Security Boundaries

### `IYZWSv2` Authentication & `X-IYZ-SIGNATURE-V3` Verification (`IyzicoAuthSigner`)

- Generates a per-request random key (`generateRandomKey()`), extracts canonical URI paths (`extractUriPath()`), and computes an HMAC-SHA256 digest over `randomKey + uriPath + jsonBody` using the gateway's `secret_key`.
- Separates payment webhook signing rules from subscription webhook signing rules via `isSubscriptionWebhookPayload()` and validates inbound `X-IYZ-SIGNATURE-V3` headers in constant time.

### Largest-Remainder Basket Parity (`IyzicoBasketBuilder`)

- iyzico rejects transactions whose sum of line-item `basketItems[].price` differs from `paidPrice`.
- `IyzicoBasketBuilder` uses `Currency` `Money::allocate()` largest-remainder distribution across line items and asserts strict minor-unit equality (`assertParity()`) before calling the API.

### Explicit API Constraints & SSRF Safety

- `IyzicoHttpClient::validateBaseUrl()` validates `sandbox_base_url` / `live_base_url` as HTTPS endpoints and sends every call over `WireHttpTransport` (DNS pinning, blocked redirects, CIDR/CGNAT filtering).
- `capture()` settles only pending 3DS or Checkout Form authorizations (partial capture throws `WireException`), and `pauseSubscription()` explicitly throws `WireException` because upstream API pause endpoints are absent.
- Vaulted card tokens (`/cardstorage/card`) persist exclusively inside `payments_sources` metadata managed by `Payments` with `PaymentSourceRecord::toPublicArray()` withholding raw tokens from public APIs.
