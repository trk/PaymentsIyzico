# PaymentsIyzico API Reference

Public PHP API for `ProcessWire\PaymentsIyzico`, `Totoglu\PaymentsIyzico\IyzicoGateway`, `Totoglu\PaymentsIyzico\IyzicoAuthSigner`, `Totoglu\PaymentsIyzico\IyzicoBasketBuilder`, and `Totoglu\PaymentsIyzico\IyzicoHttpClient`.

---

## Module Facade: `ProcessWire\PaymentsIyzico`

Implements `Module`. Static module descriptor in `PaymentsIyzico.info.php`: `autoload => false`, `singular => true`, `permanent => false`, `paymentsDriver => true`, `requires => ['PHP>=8.4', 'ProcessWire>=3.0.271', 'Payments']`.

| Method | Signature | Description |
|---|---|---|
| `wired` | `public function wired(): void` | Registers `Totoglu\PaymentsIyzico` namespace once wired to ProcessWire. |
| `init` | `public function init(): void` | Hooks `Payments::registerDrivers` lazily. |
| `gateway` | `public function gateway(): IyzicoGateway` | Returns wired `IyzicoGateway` instance. |

---

## Gateway Driver: `Totoglu\PaymentsIyzico\IyzicoGateway`

Implements `PaymentGatewayInterface`, `SavedSourceGatewayInterface`, `InstallmentGatewayInterface`, `SubscriptionGatewayInterface`, `MarketplaceGatewayInterface`, `WebhookGatewayInterface`, and `TransactionStatusGatewayInterface`.

### Constructor & Driver Metadata

```php
public function __construct(?HttpTransportInterface $httpTransport = null)
```

| Method | Return | Value / Notes |
|---|---|---|
| `driverKey()` | `string` | `'iyzico'` |
| `driverLabel()` | `string` | `'iyzico'` |
| `http()` | `HttpTransportInterface` | Returns injected transport or `WireHttpTransport`. |
| `capabilities()` | `GatewayCapabilities` | `supportsOnsite`, `supportsOffsite`, `supportsSavedSources`, `supportsPartialRefund`, `supportsVoid`, `supportsSubscriptions`, `supportsInstallments` = `true`; `isMerchantOfRecord`, `handlesTaxCalculation`, `handlesInvoicing`, `handlesCurrencyConversion`, `supportsOverlayCheckout`, `supportsPartialCapture`, `supportsCustomerPortal`, `supportsZeroAmount` = `false`. |
| `configSchema()` | `array` | Defines `api_key`, `secret_key`, `sandbox_base_url`, `live_base_url`, `default_locale`, `webhook_tolerance_seconds`, `merchant_id`. |

### Payment & Return Operations (`PaymentGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `authorize` | `public function authorize(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome` | Initiates payment/3DS/Checkout Form flow without immediate partial capture separation. |
| `purchase` | `public function purchase(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome` | Executes direct card, 3DS initialization, Checkout Form, or saved-card purchase. |
| `capture` | `public function capture(TransactionRecord $authTx, ?Money $amount, array $gatewayConfig): TransactionOutcome` | Settles pending 3DS or Checkout Form authorizations; throws `WireException` on partial capture attempts. |
| `refund` | `public function refund(TransactionRecord $paidTx, ?Money $amount, string $reason, array $gatewayConfig): TransactionOutcome` | Executes full or partial item/transaction refunds. |
| `void` | `public function void(TransactionRecord $authTx, array $gatewayConfig): TransactionOutcome` | Cancels via `/payment/cancel`. |
| `completeReturn` | `public function completeReturn(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome` | Completes 3DS callback (`/payment/3dsecure/auth`) or Checkout Form retrieval (`/payment/iyzipos/checkoutform/auth/ecom/detail`). |
| `fetchTransactionStatus` | `public function fetchTransactionStatus(TransactionRecord $tx, array $gatewayConfig): TransactionOutcome` | Queries live iyzico payment details (`POST /payment/detail`, or `/payment/iyzipos/checkoutform/auth/ecom/detail` for Checkout Form mode) for stale transaction reconciliation. |

### Installments (`InstallmentGatewayInterface`)

```php
public function queryInstallments(string $binNumber, Money $amount, array $gatewayConfig): array
```

Returns `list<InstallmentOption>` queried by 6+ digit BIN number and amount.

### Saved Cards (`SavedSourceGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `createSetupIntent` | `public function createSetupIntent(array $context, array $gatewayConfig): array` | Prepares client context for card storage. |
| `createSource` | `public function createSource(array $sourcePayload, array $gatewayConfig): array` | Tokenizes and stores reusable card via `/cardstorage/card`. |
| `deleteSource` | `public function deleteSource(PaymentSourceRecord $source, array $gatewayConfig): bool` | Deletes stored card token at iyzico. |

### Subscriptions & Inspection (`SubscriptionGatewayInterface` + Details)

| Method | Signature | Notes |
|---|---|---|
| `createSubscription` | `public function createSubscription(array $payload, array $gatewayConfig): array` | Initializes subscription via `/v2/subscription/initialize` or `/v2/subscription/checkoutform/initialize`. |
| `switchPlan` | `public function switchPlan(string $subscriptionExternalId, string $newPlanRef, array $gatewayConfig): array` | Calls `/v2/subscription/subscriptions/{ref}/upgrade`. |
| `pauseSubscription` | `public function pauseSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Throws `WireException` (unsupported by upstream iyzico API). |
| `resumeSubscription` | `public function resumeSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Calls subscription `/activate` endpoint. |
| `cancelSubscription` | `public function cancelSubscription(string $subscriptionExternalId, bool $immediately, array $gatewayConfig): array` | Calls subscription `/cancel` endpoint. |
| `reactivateSubscription` | `public function reactivateSubscription(string $subscriptionExternalId, array $gatewayConfig): array` | Calls subscription `/activate` endpoint. |
| `customerPortalUrl` | `public function customerPortalUrl(string $customerExternalId, string $returnUrl, array $gatewayConfig): string` | Initializes card-update Checkout Form (`/v2/subscription/card-update/checkoutform/initialize`). |
| `getSubscriptionDetails` | `public function getSubscriptionDetails(string $subscriptionExternalId, array $gatewayConfig): array` | Queries live remote subscription state details. |

### Marketplace Sub-Merchants & Splits (`MarketplaceGatewayInterface`)

| Method | Signature | Notes |
|---|---|---|
| `createSubMerchantAccount` | `public function createSubMerchantAccount(array $payload, array $gatewayConfig): array` | Onboards a sub-merchant via `POST /onboarding/submerchant` and returns `subMerchantKey`. |
| `createTransfer` | `public function createTransfer(string $destinationAccountId, Money $amount, string $sourceTransactionRef, array $gatewayConfig, array $metadata = []): array` | Approves sub-merchant payout disbursement via `POST /payment/iyzipos/item/approve` (`paymentTransactionId`). `IyzicoBasketBuilder` also maps `PaymentIntentRequest::$splits` to `basketItems[].subMerchantKey` and `subMerchantPrice`. |

### Invoicing & Customer Billing Compatibility

iyzico REST v2 is a payment processor and does not issue legal invoice PDFs (`handlesInvoicing = false`, `isMerchantOfRecord = false`; `IyzicoGateway` intentionally does not implement `InvoiceGatewayInterface`):

- `$payments->listInvoicesForUser($user)` includes all settled one-time iyzico transactions and subscription invoices, reporting `hasInvoicePdf = true` only when a merchant-issued invoice PDF URL is stored on the record.
- `$payments->resolveInvoicePdfUrl($id, $user)` enforces ownership and returns any stored sanitized invoice PDF URL (or `''` when none is attached).
- `$payments->customerPortalUrlForUser($user)` resolves the signed local `Payments` self-service portal (`/_payments/portal/{token}`) for iyzico subscriptions, while `IyzicoGateway::customerPortalUrl()` provides iyzico's native card-update Checkout Form when called with a `returnUrl`.

### Webhooks (`WebhookGatewayInterface`)

```php
public function verifyAndParseWebhook(string $rawBody, array $headers, array $gatewayConfig): WebhookEvent
```

Validates `X-IYZ-SIGNATURE-V3` via `IyzicoAuthSigner::verifyWebhookSignature()`, enforces optional replay tolerance (`webhook_tolerance_seconds`, default `300` seconds) when `iyziEventTime` is present, and normalizes both payment and subscription webhook notifications into `WebhookEvent`.

---

## Auth Signer: `Totoglu\PaymentsIyzico\IyzicoAuthSigner`

| Method | Signature / Role |
|---|---|
| `generateRandomKey()` | `public static function generateRandomKey(): string` |
| `extractUriPath()` | `public static function extractUriPath(string $uriOrPath): string` |
| `buildSignaturePayload()` | `public static function buildSignaturePayload(string $randomKey, string $uriPath, string $jsonBody = ''): string` (`$randomKey . $uriPath . $jsonBody`) |
| `signRequest()` | `public static function signRequest(string $apiKey, string $secretKey, string $uriPath, string $jsonBody = '', ?string $randomKey = null): array` (`array{authorization: string, randomKey: string, signature: string}`) |
| `buildAuthorizationHeader()` | `public static function buildAuthorizationHeader(string $apiKey, string $secretKey, string $uriPath, string $jsonBody = '', ?string $randomKey = null): string` |
| `computeWebhookSignature()` | `public static function computeWebhookSignature(string $secretKey, array $payload, string $fallbackMerchantId = ''): string` |
| `verifyWebhookSignature()` | `public static function verifyWebhookSignature(string $secretKey, string $signatureHeader, array $payload, string $fallbackMerchantId = ''): bool` |
| `isSubscriptionWebhookPayload()` | `public static function isSubscriptionWebhookPayload(array $payload): bool` |
| `buildWebhookSignatureInput()` | `public static function buildWebhookSignatureInput(string $secretKey, array $payload, string $fallbackMerchantId = ''): string` |

---

## Basket Parity Builder: `Totoglu\PaymentsIyzico\IyzicoBasketBuilder`

```php
public static function buildFromRequest(PaymentIntentRequest $request): array
public static function build(Money $paidTotal, array $rawItems = [], string $fallbackName = 'Order Payment'): array
public static function assertParity(array $basketItems, Money $paidTotal): void
```

Ensures `sum(basketItems[].price_minor) === paidPrice_minor` using largest-remainder integer distribution (`Currency` `Money::allocate()`).

---

## HTTP Client: `Totoglu\PaymentsIyzico\IyzicoHttpClient`

```php
public function __construct(HttpTransportInterface $transport)
public function request(
	string $method,
	string $baseUrl,
	string $uriPath,
	array $payload,
	string $apiKey,
	string $secretKey,
	?string $randomKey = null,
	int $timeoutSeconds = 15,
): array
public static function extractErrorMessage(array $decoded, string $fallback): string
public static function validateBaseUrl(string $rawBaseUrl): string
```
