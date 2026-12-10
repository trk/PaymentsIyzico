<?php

declare(strict_types=1);

namespace Totoglu\PaymentsIyzico;

use ProcessWire\ProcessWire;
use ProcessWire\Wire;
use ProcessWire\WireException;
use ProcessWire\Payments;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Contract\HttpTransportInterface;
use Totoglu\Payments\Contract\InstallmentGatewayInterface;
use Totoglu\Payments\Contract\MarketplaceGatewayInterface;
use Totoglu\Payments\Contract\PaymentGatewayInterface;
use Totoglu\Payments\Contract\SavedSourceGatewayInterface;
use Totoglu\Payments\Contract\SubscriptionGatewayInterface;
use Totoglu\Payments\Contract\TransactionStatusGatewayInterface;
use Totoglu\Payments\Contract\WebhookGatewayInterface;
use Totoglu\Payments\Domain\GatewayCapabilities;
use Totoglu\Payments\Domain\InstallmentOption;
use Totoglu\Payments\Domain\PaymentIntentRequest;
use Totoglu\Payments\Domain\PaymentSourceRecord;
use Totoglu\Payments\Domain\TransactionOutcome;
use Totoglu\Payments\Domain\TransactionRecord;
use Totoglu\Payments\Domain\TransactionStatus;
use Totoglu\Payments\Domain\TransactionType;
use Totoglu\Payments\Domain\WebhookEvent;
use Totoglu\Payments\Http\WireHttpTransport;

/**
 * Pure-PHP iyzico REST v2 payment gateway driver supporting direct card/token auth, 3D Secure,
 * Hosted Checkout Form, BIN installments, card storage, Subscription v2, and `X-IYZ-SIGNATURE-V3` webhooks.
 */
final class IyzicoGateway extends Wire implements
	PaymentGatewayInterface,
	SavedSourceGatewayInterface,
	InstallmentGatewayInterface,
	SubscriptionGatewayInterface,
	MarketplaceGatewayInterface,
	WebhookGatewayInterface,
	TransactionStatusGatewayInterface
{
	private const string DEFAULT_SANDBOX_BASE_URL = 'https://sandbox-api.iyzipay.com';
	private const string DEFAULT_LIVE_BASE_URL = 'https://api.iyzipay.com';
	private const int MAX_WEBHOOK_BYTES = 1_048_576;

	public function __construct(
		private readonly ?HttpTransportInterface $httpTransport = null,
	) {
		parent::__construct();
	}

	public function http(): HttpTransportInterface
	{
		if ($this->httpTransport instanceof HttpTransportInterface) {
			return $this->httpTransport;
		}

		$payments = Payments::instance($this);
		if ($payments instanceof Payments) {
			return $payments->http();
		}

		$transport = new WireHttpTransport();
		$this->wire($transport);

		return $transport;
	}

	public function driverKey(): string
	{
		return 'iyzico';
	}

	public function driverLabel(): string
	{
		return 'iyzico';
	}

	public function capabilities(): GatewayCapabilities
	{
		return new GatewayCapabilities(
			isMerchantOfRecord: false,
			handlesTaxCalculation: false,
			handlesInvoicing: false,
			handlesCurrencyConversion: false,
			supportsOnsite: true,
			supportsOffsite: true,
			supportsOverlayCheckout: false,
			supportsSavedSources: true,
			supportsPartialCapture: false,
			supportsPartialRefund: true,
			supportsVoid: true,
			supportsSubscriptions: true,
			supportsInstallments: true,
			supportsCustomerPortal: false,
			supportsZeroAmount: false,
		);
	}

	/**
	 * @return array<int|string, array<string, mixed>>
	 */
	public function configSchema(): array
	{
		return [
			[
				'name' => 'api_key',
				'type' => 'secret',
				'isSecret' => true,
				'secretMasked' => true,
				'secret' => true,
				'required' => true,
				'label' => 'API Key',
				'columnWidth' => 50,
			],
			[
				'name' => 'secret_key',
				'type' => 'secret',
				'isSecret' => true,
				'secretMasked' => true,
				'secret' => true,
				'required' => true,
				'label' => 'Secret Key',
				'columnWidth' => 50,
			],
			[
				'name' => 'sandbox_base_url',
				'type' => 'url',
				'label' => 'Sandbox Base URL',
				'default' => self::DEFAULT_SANDBOX_BASE_URL,
				'columnWidth' => 50,
			],
			[
				'name' => 'live_base_url',
				'type' => 'url',
				'label' => 'Live Base URL',
				'default' => self::DEFAULT_LIVE_BASE_URL,
				'columnWidth' => 50,
			],
			[
				'name' => 'default_locale',
				'type' => 'segmented',
				'label' => 'Default Locale',
				'default' => 'tr',
				'options' => [
					['value' => 'tr', 'label' => 'Turkish (tr)'],
					['value' => 'en', 'label' => 'English (en)'],
				],
				'columnWidth' => 50,
			],
			[
				'name' => 'webhook_tolerance_seconds',
				'type' => 'integer',
				'label' => 'Webhook Replay Tolerance (seconds)',
				'default' => 300,
				'min' => 30,
				'max' => 86400,
				'columnWidth' => 50,
			],
			[
				'name' => 'merchant_id',
				'type' => 'text',
				'label' => 'Merchant ID (Optional)',
				'columnWidth' => 50,
			],
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function authorize(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome
	{
		return $this->initiatePayment($request, $gatewayConfig, 'authorize');
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function purchase(PaymentIntentRequest $request, array $gatewayConfig): TransactionOutcome
	{
		return $this->initiatePayment($request, $gatewayConfig, 'purchase');
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function capture(TransactionRecord $authTx, ?Money $amount, array $gatewayConfig): TransactionOutcome
	{
		$targetAmount = $amount ?? $authTx->paymentAmount;
		if ($targetAmount->currency !== $authTx->paymentAmount->currency) {
			throw new WireException(sprintf(
				"Capture currency '%s' must match transaction payment currency '%s'.",
				$targetAmount->currency,
				$authTx->paymentAmount->currency
			));
		}

		if ($targetAmount->amountMinor !== $authTx->paymentAmount->amountMinor) {
			throw new WireException('iyzico does not support partial post-authorization capture.');
		}

		$mode = strtolower(trim((string) ($authTx->responseData['mode'] ?? '')));
		$hasItemTx = is_array($authTx->responseData['itemTransactions'] ?? null)
			&& $authTx->responseData['itemTransactions'] !== [];

		$isPending3ds = ($mode === '3ds' && !$hasItemTx)
			|| (
				in_array($authTx->status, [TransactionStatus::Pending, TransactionStatus::Redirect], true)
				&& $mode !== 'checkout_form'
			);

		if ($isPending3ds) {
			return $this->completeThreeDsPayment($authTx, [], $gatewayConfig);
		}

		if ($mode === 'checkout_form' && !$hasItemTx) {
			return $this->completeCheckoutFormPayment($authTx, [], $gatewayConfig);
		}

		throw new WireException('iyzico /payment/auth settles immediately; post-authorization capture is only supported for pending 3DS completion.');
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function refund(TransactionRecord $paidTx, ?Money $amount, string $reason, array $gatewayConfig): TransactionOutcome
	{
		$refundAmount = $amount ?? $paidTx->paymentAmount;
		if ($refundAmount->currency !== $paidTx->paymentAmount->currency) {
			throw new WireException(sprintf(
				"Refund currency '%s' must match payment currency '%s'.",
				$refundAmount->currency,
				$paidTx->paymentAmount->currency
			));
		}
		if ($refundAmount->amountMinor <= 0) {
			throw new WireException('iyzico refund amount must be strictly positive.');
		}
		if ($paidTx->paymentAmount->amountMinor > 0 && $refundAmount->amountMinor > $paidTx->paymentAmount->amountMinor) {
			throw new WireException('iyzico refund amount cannot exceed settled transaction amount.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$client = $this->client();
		$clientIp = $this->resolveClientIp();
		$cleanReason = trim($reason);
		$paymentId = trim((string) ($paidTx->responseData['paymentId'] ?? $paidTx->externalReference));

		$items = $this->extractRefundableItems($paidTx->responseData, $refundAmount->currency, $refundAmount->minorUnits);
		if ($items === []) {
			[$items, $hydratedPaymentId] = $this->hydrateRefundableItemsFromGateway(
				$paidTx,
				$refundAmount,
				$client,
				$baseUrl,
				$apiKey,
				$secretKey,
				$locale,
			);
			if ($hydratedPaymentId !== '') {
				$paymentId = $hydratedPaymentId;
			}
		}
		if ($items === []) {
			throw new WireException('Cannot issue iyzico refund: missing paymentTransactionId in transaction responseData.');
		}

		$items = $this->subtractPreviouslyRefundedItems($paidTx, $items, $refundAmount);
		if ($items === []) {
			throw new WireException('Refund amount exceeds sum of available iyzico itemTransactions.');
		}

		$allocations = $this->allocateRefundAcrossItems($items, $refundAmount);
		$refundResults = [];
		$lastExtRef = '';

		foreach ($allocations as $idx => $part) {
			$partMoney = Money::fromMinor($part['amount_minor'], $refundAmount->currency, $refundAmount->minorUnits);
			$payload = [
				'locale' => $locale,
				'conversationId' => ($paidTx->payableReference !== '' ? $paidTx->payableReference : $paidTx->id) . '-ref-' . ($idx + 1),
				'paymentTransactionId' => $part['paymentTransactionId'],
				'price' => $partMoney->toMajorString(),
				'currency' => $partMoney->currency,
				'ip' => $clientIp,
			];
			if ($cleanReason !== '') {
				$payload['reason'] = 'OTHER';
				$payload['description'] = mb_substr($cleanReason, 0, 250, 'UTF-8');
			}

			try {
				$response = $client->request('POST', $baseUrl, '/payment/refund', $payload, $apiKey, $secretKey);
				if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
					throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico refund request failed.'));
				}
			} catch (\Throwable $e) {
				if ($refundResults !== []) {
					$summaryParts = array_map(
						static fn(array $r): string => "{$r['paymentTransactionId']} ({$r['price']} {$refundAmount->currency})",
						$refundResults
					);
					$summary = implode(', ', $summaryParts);
					$detail = $e->getMessage() . " [Already refunded items: {$summary}]";
					$pw = $this->wire();
					if ($pw instanceof ProcessWire) {
						$pw->log->error('iyzico partial multi-item refund error: ' . $detail);
					}
					throw new WireException($detail, 0, $e);
				}
				if ($e instanceof WireException) {
					throw $e;
				}
				throw new WireException($e->getMessage(), 0, $e);
			}

			$extRef = trim((string) ($response['hostReference'] ?? $response['refundHostReference'] ?? $response['paymentTransactionId'] ?? $part['paymentTransactionId']));
			if ($extRef !== '') {
				$lastExtRef = $extRef;
			}
			$refundResults[] = [
				'paymentTransactionId' => $part['paymentTransactionId'],
				'price' => $partMoney->toMajorString(),
				'paymentId' => (string) ($response['paymentId'] ?? $paymentId),
				'hostReference' => (string) ($response['hostReference'] ?? ''),
			];
		}

		return new TransactionOutcome(
			status: TransactionStatus::Success,
			externalReference: $lastExtRef !== '' ? $lastExtRef : $items[0]['paymentTransactionId'],
			message: $cleanReason !== '' ? "iyzico refund succeeded: {$cleanReason}" : 'iyzico refund succeeded.',
			settledAmount: $refundAmount,
			rawResponse: [
				'driver' => 'iyzico',
				'operation' => 'refund',
				'paymentId' => $paymentId,
				'paymentTransactionId' => $items[0]['paymentTransactionId'],
				'currency' => $refundAmount->currency,
				'amountMinor' => $refundAmount->amountMinor,
				'refunds' => $refundResults,
			],
		);
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function void(TransactionRecord $authTx, array $gatewayConfig): TransactionOutcome
	{
		$paymentId = trim((string) ($authTx->externalReference !== '' ? $authTx->externalReference : ($authTx->responseData['paymentId'] ?? '')));
		if ($paymentId === '') {
			throw new WireException('Cannot void iyzico transaction: missing paymentId (externalReference).');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$payload = [
			'locale' => $locale,
			'conversationId' => $authTx->payableReference !== '' ? $authTx->payableReference : $authTx->id,
			'paymentId' => $paymentId,
			'ip' => $this->resolveClientIp(),
		];

		$response = $this->client()->request('POST', $baseUrl, '/payment/cancel', $payload, $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico cancel/void request failed.'));
		}

		return new TransactionOutcome(
			status: TransactionStatus::Success,
			externalReference: trim((string) ($response['paymentId'] ?? $paymentId)) ?: $paymentId,
			message: 'iyzico payment canceled/voided.',
			rawResponse: [
				'driver' => 'iyzico',
				'operation' => 'void',
				'paymentId' => (string) ($response['paymentId'] ?? $paymentId),
				'cancelHostReference' => (string) ($response['cancelHostReference'] ?? $response['hostReference'] ?? ''),
			],
		);
	}

	/**
	 * @param array<string, mixed> $requestData
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function completeReturn(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome
	{
		$mode = strtolower(trim((string) ($tx->responseData['mode'] ?? '')));
		$checkoutRef = trim((string) ($tx->responseData['checkout_reference'] ?? ''));
		$storedPaymentId = trim((string) ($tx->responseData['paymentId'] ?? ''));
		$extRef = trim($tx->externalReference);
		$redirectToken = $this->extractTokenFromRedirectUrl($tx->redirectUrl());
		$reqToken = trim(self::scalarFromArray($requestData, 'token'));

		$isCheckoutForm = false;
		if ($mode === 'checkout_form') {
			$isCheckoutForm = true;
		} elseif ($mode === '3ds') {
			if ($reqToken !== '') {
				throw new WireException('Return token parameter is not valid for an iyzico 3D Secure transaction.');
			}
			$isCheckoutForm = false;
		} elseif ($checkoutRef !== '' || $redirectToken !== '') {
			$isCheckoutForm = true;
		} elseif ($storedPaymentId !== '' || $extRef !== '') {
			if ($reqToken !== '') {
				throw new WireException('Return token parameter is not valid for an iyzico 3D Secure transaction.');
			}
			$isCheckoutForm = false;
		} else {
			$isCheckoutForm = $reqToken !== '';
		}

		if ($isCheckoutForm) {
			return $this->completeCheckoutFormPayment($tx, $requestData, $gatewayConfig);
		}

		return $this->completeThreeDsPayment($tx, $requestData, $gatewayConfig);
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return list<InstallmentOption>
	 * @throws WireException
	 */
	public function queryInstallments(string $binNumber, Money $amount, array $gatewayConfig): array
	{
		$digits = preg_replace('/\D/', '', $binNumber) ?? '';
		$cleanBin = substr($digits, 0, 6);
		if (strlen($cleanBin) !== 6) {
			throw new WireException('iyzico installment lookup requires a 6-digit card BIN.');
		}
		if ($amount->amountMinor <= 0) {
			throw new WireException('iyzico installment lookup requires a positive monetary amount.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$payload = [
			'locale' => $locale,
			'conversationId' => 'inst_' . $cleanBin . '_' . $amount->amountMinor,
			'binNumber' => $cleanBin,
			'price' => $amount->toMajorString(),
		];

		$response = $this->client()->request('POST', $baseUrl, '/payment/iyzipos/installment', $payload, $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico installment query failed.'));
		}

		$details = is_array($response['installmentDetails'] ?? null) ? $response['installmentDetails'] : [];
		$options = [];

		foreach ($details as $detail) {
			if (!is_array($detail)) {
				continue;
			}
			$bankName = trim((string) ($detail['bankName'] ?? ''));
			$cardFamily = trim((string) ($detail['cardFamily'] ?? ''));
			$cardBrand = $this->normalizeCardBrand((string) ($detail['cardAssociation'] ?? ''));

			$prices = is_array($detail['installmentPrices'] ?? null) ? $detail['installmentPrices'] : [];
			foreach ($prices as $row) {
				if (!is_array($row)) {
					continue;
				}
				$count = max(1, (int) ($row['installmentNumber'] ?? 1));
				$rawTotal = $row['totalPrice'] ?? $row['paidPrice'] ?? $amount->toMajorString();
				if (!is_string($rawTotal) && !is_int($rawTotal) && !is_float($rawTotal)) {
					continue;
				}
				if (is_string($rawTotal) && trim($rawTotal) === '') {
					continue;
				}
				try {
					$totalMoney = $this->moneyFromApiScalar($rawTotal, $amount->currency, $amount->minorUnits);
				} catch (\InvalidArgumentException|\OverflowException) {
					continue;
				}

				$rawInst = $row['installmentPrice'] ?? null;
				$instMoney = null;
				if ((is_string($rawInst) && trim($rawInst) !== '') || is_int($rawInst) || is_float($rawInst)) {
					try {
						$instMoney = $this->moneyFromApiScalar($rawInst, $amount->currency, $amount->minorUnits);
					} catch (\InvalidArgumentException|\OverflowException) {
						$instMoney = null;
					}
				}
				if (!$instMoney instanceof Money) {
					$parts = $totalMoney->allocate(array_fill(0, $count, 1));
					$instMoney = $parts[0];
				}

				$interestRate = '0.00';
				if ($totalMoney->amountMinor > $amount->amountMinor) {
					$diffMinor = $totalMoney->amountMinor - $amount->amountMinor;
					$numerator = DecimalMath::multiply((string) $diffMinor, '100', 4, RoundingMode::HalfUp);
					$interestRate = DecimalMath::divide($numerator, (string) $amount->amountMinor, 2, RoundingMode::HalfUp);
				}

				$options[] = new InstallmentOption(
					installmentCount: $count,
					installmentAmount: $instMoney,
					totalAmount: $totalMoney,
					cardBrand: $cardBrand,
					cardFamily: $cardFamily,
					bankName: $bankName,
					interestRate: $interestRate,
				);
			}
		}

		return $options;
	}

	/**
	 * Register a marketplace sub-merchant with iyzico (`POST /onboarding/submerchant`).
	 *
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createSubMerchantAccount(array $payload, array $gatewayConfig): array
	{
		[$apiKey, $secretKey, $baseUrl, $defaultLocale] = $this->resolveConfig($gatewayConfig);
		$locale = $this->resolveLocale($payload['locale'] ?? $defaultLocale);

		$name = trim((string) ($payload['name'] ?? ''));
		$email = trim((string) ($payload['email'] ?? ''));
		$iban = trim((string) ($payload['iban'] ?? ''));
		$address = trim((string) ($payload['address'] ?? ''));
		$gsm = trim((string) ($payload['gsmNumber'] ?? ($payload['gsm_number'] ?? '')));

		if ($name === '' || $email === '' || $iban === '' || $address === '' || $gsm === '') {
			throw new WireException('iyzico createSubMerchantAccount requires name, email, iban, address, and gsmNumber.');
		}

		$rawType = strtoupper(trim((string) ($payload['subMerchantType'] ?? ($payload['sub_merchant_type'] ?? 'PERSONAL'))));
		$subType = in_array($rawType, ['PERSONAL', 'PRIVATE_COMPANY', 'LIMITED_OR_JOINT_STOCK_COMPANY'], true)
			? $rawType
			: 'PERSONAL';
		$externalId = trim((string) ($payload['subMerchantExternalId'] ?? ($payload['external_id'] ?? ('sub_' . bin2hex(random_bytes(6))))));
		$currency = strtoupper(trim((string) ($payload['currency'] ?? 'TRY')));

		$body = [
			'locale' => $locale,
			'conversationId' => trim((string) ($payload['conversationId'] ?? ($payload['conversation_id'] ?? $externalId))),
			'subMerchantExternalId' => $externalId,
			'subMerchantType' => $subType,
			'address' => $address,
			'email' => $email,
			'gsmNumber' => $gsm,
			'name' => $name,
			'iban' => $iban,
			'currency' => $currency !== '' ? $currency : 'TRY',
		];

		$optionalMap = [
			'identityNumber' => ['identityNumber', 'identity_number'],
			'taxNumber' => ['taxNumber', 'tax_number'],
			'taxOffice' => ['taxOffice', 'tax_office'],
			'legalCompanyTitle' => ['legalCompanyTitle', 'legal_company_title'],
			'contactName' => ['contactName', 'contact_name'],
			'contactSurname' => ['contactSurname', 'contact_surname'],
		];
		foreach ($optionalMap as $wireKey => $candidates) {
			foreach ($candidates as $cand) {
				$val = trim((string) ($payload[$cand] ?? ''));
				if ($val !== '') {
					$body[$wireKey] = $val;
					break;
				}
			}
		}

		$resp = $this->client()->request('POST', $baseUrl, '/onboarding/submerchant', $body, $apiKey, $secretKey);
		if (strtolower(trim((string) ($resp['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($resp, 'iyzico sub-merchant onboarding failed.'));
		}

		$subMerchantKey = trim((string) ($resp['subMerchantKey'] ?? ''));
		if ($subMerchantKey === '') {
			throw new WireException('iyzico sub-merchant response did not include subMerchantKey.');
		}

		return [
			'accountId' => $subMerchantKey,
			'status' => 'active',
			'raw' => $resp,
		];
	}

	/**
	 * Approve marketplace item disbursement to a sub-merchant (`POST /payment/iyzipos/item/approve`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @param array<string, mixed> $metadata
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createTransfer(
		string $destinationAccountId,
		Money $amount,
		string $sourceTransactionRef,
		array $gatewayConfig,
		array $metadata = [],
	): array {
		$cleanDest = trim($destinationAccountId);
		if ($cleanDest === '') {
			throw new WireException('iyzico marketplace payout approval requires a non-empty destinationAccountId (subMerchantKey).');
		}
		if ($amount->amountMinor <= 0) {
			throw new WireException('iyzico marketplace payout approval amount must be strictly positive.');
		}
		$paymentTxId = trim($sourceTransactionRef) !== ''
			? trim($sourceTransactionRef)
			: trim((string) ($metadata['payment_transaction_id'] ?? ''));
		if ($paymentTxId === '') {
			throw new WireException('iyzico marketplace payout approval requires sourceTransactionRef (paymentTransactionId).');
		}

		[$apiKey, $secretKey, $baseUrl, $defaultLocale] = $this->resolveConfig($gatewayConfig);
		$locale = $this->resolveLocale($metadata['locale'] ?? $defaultLocale);

		$body = [
			'locale' => $locale,
			'conversationId' => trim((string) ($metadata['conversation_id'] ?? ('approve_' . $paymentTxId))),
			'paymentTransactionId' => $paymentTxId,
		];

		$resp = $this->client()->request('POST', $baseUrl, '/payment/iyzipos/item/approve', $body, $apiKey, $secretKey);
		if (strtolower(trim((string) ($resp['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($resp, 'iyzico sub-merchant payout approval failed.'));
		}

		return [
			'transferId' => trim((string) ($resp['paymentTransactionId'] ?? $paymentTxId)),
			'destination' => trim($destinationAccountId),
			'amountMinor' => $amount->amountMinor,
			'currency' => $amount->currency,
			'status' => 'approved',
			'raw' => $resp,
		];
	}

	/**
	 * @param array<string, mixed> $context
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createSetupIntent(array $context, array $gatewayConfig): array
	{
		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		unset($apiKey, $secretKey);

		return [
			'driver' => 'iyzico',
			'mode' => 'cardstorage',
			'baseUrl' => $baseUrl,
			'locale' => $locale,
			'cardUserKey' => trim((string) ($context['card_user_key'] ?? $context['cardUserKey'] ?? '')),
			'email' => trim((string) ($context['email'] ?? '')),
			'externalId' => trim((string) ($context['external_id'] ?? $context['contact_id'] ?? $context['user_id'] ?? '')),
			'status' => 'ready',
		];
	}

	/**
	 * @param array<string, mixed> $sourcePayload
	 * @param array<string, mixed> $gatewayConfig
	 * @return array{
	 *   token: string,
	 *   brand: string,
	 *   last4: string,
	 *   exp_month: int,
	 *   exp_year: int,
	 *   label: string,
	 *   meta: array<string, mixed>
	 * }
	 * @throws WireException
	 */
	public function createSource(array $sourcePayload, array $gatewayConfig): array
	{
		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);

		$cardNumber = preg_replace('/\D/', '', (string) ($sourcePayload['card_number'] ?? $sourcePayload['number'] ?? $sourcePayload['cardNumber'] ?? '')) ?? '';
		$expMonthInt = max(0, min(12, (int) ($sourcePayload['exp_month'] ?? $sourcePayload['expire_month'] ?? $sourcePayload['expireMonth'] ?? 0)));
		$expYearInt = $this->normalizeExpiryYear((int) ($sourcePayload['exp_year'] ?? $sourcePayload['expire_year'] ?? $sourcePayload['expireYear'] ?? 0));
		$holderName = trim((string) ($sourcePayload['card_holder_name'] ?? $sourcePayload['holder_name'] ?? $sourcePayload['cardHolderName'] ?? $sourcePayload['name'] ?? 'Card Holder'));
		$cardAlias = trim((string) ($sourcePayload['label'] ?? $sourcePayload['card_alias'] ?? $sourcePayload['cardAlias'] ?? 'Saved Card'));

		if ($cardNumber === '' || $expMonthInt < 1 || $expYearInt < 2000) {
			throw new WireException('iyzico card storage requires card_number, exp_month, and exp_year.');
		}

		$cardData = [
			'cardAlias' => $cardAlias,
			'cardHolderName' => $holderName,
			'cardNumber' => $cardNumber,
			'expireMonth' => str_pad((string) $expMonthInt, 2, '0', STR_PAD_LEFT),
			'expireYear' => (string) $expYearInt,
		];
		$cvc = trim((string) ($sourcePayload['cvc'] ?? $sourcePayload['cvv'] ?? ''));
		if ($cvc !== '') {
			$cardData['cvc'] = $cvc;
		}

		$cardUserKey = trim((string) ($sourcePayload['card_user_key'] ?? $sourcePayload['cardUserKey'] ?? ''));
		$payload = [
			'locale' => $locale,
			'conversationId' => trim((string) ($sourcePayload['conversation_id'] ?? ('src_' . bin2hex(random_bytes(6))))),
			'card' => $cardData,
		];

		if ($cardUserKey !== '') {
			$payload['cardUserKey'] = $cardUserKey;
		} else {
			$email = trim((string) ($sourcePayload['email'] ?? ''));
			$externalId = trim((string) ($sourcePayload['external_id'] ?? $sourcePayload['contact_id'] ?? $sourcePayload['user_id'] ?? ''));
			if ($email === '') {
				throw new WireException('iyzico card storage requires either card_user_key or email.');
			}
			$payload['email'] = $email;
			if ($externalId !== '') {
				$payload['externalId'] = $externalId;
			}
		}

		$response = $this->client()->request('POST', $baseUrl, '/cardstorage/card', $payload, $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico card storage failed.'));
		}

		$cardToken = trim((string) ($response['cardToken'] ?? ''));
		if ($cardToken === '') {
			throw new WireException('iyzico card storage response omitted cardToken.');
		}

		$resolvedUserKey = trim((string) ($response['cardUserKey'] ?? $cardUserKey));
		$brand = $this->normalizeCardBrand((string) ($response['cardAssociation'] ?? $sourcePayload['brand'] ?? ''));
		$last4 = substr(preg_replace('/\D/', '', (string) ($response['lastFourDigits'] ?? substr($cardNumber, -4))) ?? '', -4);
		$finalLabel = trim((string) ($response['cardAlias'] ?? $cardAlias));
		if ($finalLabel === '') {
			$finalLabel = strtoupper($brand !== '' ? $brand : 'CARD') . ' •••• ' . $last4;
		}

		return [
			'token' => $cardToken,
			'brand' => $brand !== '' ? $brand : 'card',
			'last4' => $last4,
			'exp_month' => $expMonthInt,
			'exp_year' => $expYearInt,
			'label' => $finalLabel,
			'meta' => [
				'card_user_key' => $resolvedUserKey,
				'bin_number' => (string) ($response['binNumber'] ?? substr($cardNumber, 0, 6)),
				'card_family' => (string) ($response['cardFamily'] ?? ''),
				'card_type' => (string) ($response['cardType'] ?? ''),
				'bank_name' => (string) ($response['cardBankName'] ?? ''),
			],
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function deleteSource(PaymentSourceRecord $source, array $gatewayConfig): bool
	{
		$cardToken = trim($source->token);
		if ($cardToken === '') {
			throw new WireException('Cannot delete iyzico saved source without token.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$cardUserKey = trim((string) ($source->meta['card_user_key'] ?? $source->meta['cardUserKey'] ?? ''));

		$payload = [
			'locale' => $locale,
			'conversationId' => 'del_' . $source->id,
			'cardToken' => $cardToken,
		];
		if ($cardUserKey !== '') {
			$payload['cardUserKey'] = $cardUserKey;
		}

		$response = $this->client()->request('DELETE', $baseUrl, '/cardstorage/card', $payload, $apiKey, $secretKey);

		return strtolower(trim((string) ($response['status'] ?? ''))) === 'success';
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function createSubscription(array $payload, array $gatewayConfig): array
	{
		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

		$planRef = trim((string) ($payload['plan_ref'] ?? $payload['pricing_plan_reference_code'] ?? $payload['pricingPlanReferenceCode'] ?? $metadata['plan_ref'] ?? $metadata['pricingPlanReferenceCode'] ?? ''));
		if ($planRef === '') {
			throw new WireException('iyzico subscription requires plan_ref (pricingPlanReferenceCode).');
		}

		$checkoutMode = strtolower(trim((string) ($payload['checkout_mode'] ?? $metadata['checkout_mode'] ?? '')));
		$rawCard = is_array($payload['payment_card'] ?? null)
			? $payload['payment_card']
			: (is_array($payload['card_data'] ?? null)
				? $payload['card_data']
				: (is_array($payload['cardData'] ?? null)
					? $payload['cardData']
					: (is_array($metadata['payment_card'] ?? null)
						? $metadata['payment_card']
						: (is_array($metadata['card_data'] ?? null)
							? $metadata['card_data']
							: (is_array($metadata['cardData'] ?? null) ? $metadata['cardData'] : [])))));

		$sourceMeta = is_array($payload['payment_source_meta'] ?? null) ? $payload['payment_source_meta'] : [];
		$sourceToken = trim((string) ($payload['payment_source_token'] ?? $metadata['payment_source_token'] ?? ''));
		$cardUserKey = trim((string) (
			$payload['card_user_key']
			?? $payload['cardUserKey']
			?? $sourceMeta['card_user_key']
			?? $sourceMeta['cardUserKey']
			?? $metadata['card_user_key']
			?? $metadata['cardUserKey']
			?? ''
		));

		$paymentSourceId = trim((string) ($payload['payment_source_id'] ?? ''));
		if ($paymentSourceId !== '' && ($sourceToken === '' || $cardUserKey === '') && $this->wire() instanceof ProcessWire) {
			$payments = Payments::instance($this);
			if ($payments instanceof Payments) {
				$ownerContactId = isset($payload['contact_id']) && is_string($payload['contact_id']) && trim($payload['contact_id']) !== ''
					? trim($payload['contact_id'])
					: null;
				$ownerUserId = max(0, (int) ($payload['user_id'] ?? 0));
				if ($ownerContactId !== null || $ownerUserId > 0) {
					$source = $payments->sources()->getOwnedSource($paymentSourceId, $ownerContactId, $ownerUserId);
					if ($source instanceof PaymentSourceRecord && $source->driverKey === 'iyzico') {
						if ($sourceToken === '') {
							$sourceToken = trim($source->token);
						}
						if ($cardUserKey === '') {
							$cardUserKey = trim((string) ($source->meta['card_user_key'] ?? $source->meta['cardUserKey'] ?? ''));
						}
					}
				}
			}
		}

		$useCheckoutForm = $checkoutMode === 'checkout_form'
			|| $checkoutMode === 'hosted'
			|| ($rawCard === [] && $sourceToken === '');

		$conversationId = trim((string) ($payload['conversation_id'] ?? $metadata['conversation_id'] ?? ('sub_' . bin2hex(random_bytes(6)))));
		$initialStatus = strtoupper(trim((string) ($payload['initial_status'] ?? $metadata['initial_status'] ?? 'ACTIVE')));
		if (!in_array($initialStatus, ['ACTIVE', 'PENDING'], true)) {
			$initialStatus = 'ACTIVE';
		}

		$customerBlock = $this->buildSubscriptionCustomer($payload);

		if ($useCheckoutForm) {
			$rawCallback = '';
			foreach ([$payload['callback_url'] ?? null, $payload['return_url'] ?? null, $metadata['callback_url'] ?? null, $metadata['return_url'] ?? null] as $candUrl) {
				$trimmedCand = is_scalar($candUrl) ? trim((string) $candUrl) : '';
				if ($trimmedCand !== '') {
					$rawCallback = $trimmedCand;
					break;
				}
			}
			$callbackUrl = $this->normalizeAbsoluteUrl($rawCallback);
			if ($callbackUrl === '') {
				throw new WireException('iyzico subscription checkout form requires a valid HTTP(S) callback_url or return_url.');
			}

			$body = [
				'locale' => $locale,
				'conversationId' => $conversationId,
				'pricingPlanReferenceCode' => $planRef,
				'subscriptionInitialStatus' => $initialStatus,
				'callbackUrl' => $callbackUrl,
				'customer' => $customerBlock,
			];

			$response = $this->client()->request('POST', $baseUrl, '/v2/subscription/checkoutform/initialize', $body, $apiKey, $secretKey);
			if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
				throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription checkout form initialization failed.'));
			}

			$token = trim((string) ($response['token'] ?? ''));
			$data = is_array($response['data'] ?? null) ? $response['data'] : $response;
			$paymentPageUrl = self::sanitizePaymentPageUrl($response['paymentPageUrl'] ?? '');

			return [
				'subscriptionId' => trim((string) ($data['referenceCode'] ?? $token)),
				'status' => 'incomplete',
				'planRef' => $planRef,
				'checkoutToken' => $token,
				'checkout_reference' => $token,
				'paymentPageUrl' => $paymentPageUrl,
				'redirectUrl' => $paymentPageUrl,
				'checkoutFormContent' => (string) ($response['checkoutFormContent'] ?? ''),
				'raw' => $response,
			];
		}

		$paymentCard = $this->buildPaymentCardBlock(
			$rawCard,
			$sourceToken,
			$cardUserKey,
			trim((string) ($customerBlock['name'] . ' ' . $customerBlock['surname']))
		);

		$body = [
			'locale' => $locale,
			'conversationId' => $conversationId,
			'pricingPlanReferenceCode' => $planRef,
			'subscriptionInitialStatus' => $initialStatus,
			'customer' => $customerBlock,
			'paymentCard' => $paymentCard,
		];

		$response = $this->client()->request('POST', $baseUrl, '/v2/subscription/initialize', $body, $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription initialization failed.'));
		}

		$data = is_array($response['data'] ?? null) ? $response['data'] : $response;

		return [
			'subscriptionId' => trim((string) ($data['referenceCode'] ?? '')),
			'parentReferenceCode' => trim((string) ($data['parentReferenceCode'] ?? '')),
			'customerId' => trim((string) ($data['customerReferenceCode'] ?? '')),
			'planRef' => trim((string) ($data['pricingPlanReferenceCode'] ?? $planRef)),
			'status' => $this->mapIyzicoSubscriptionStatus((string) ($data['subscriptionStatus'] ?? $initialStatus)),
			'currentPeriodStart' => $this->normalizeTimestamp($data['startDate'] ?? null),
			'currentPeriodEnd' => $this->normalizeTimestamp($data['endDate'] ?? null),
			'trialEndsAt' => $this->normalizeTimestamp($data['trialEndDate'] ?? null),
			'raw' => $response,
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function switchPlan(string $subscriptionExternalId, string $newPlanRef, array $gatewayConfig): array
	{
		$subRef = trim($subscriptionExternalId);
		$planRef = trim($newPlanRef);
		if ($subRef === '' || $planRef === '') {
			throw new WireException('iyzico switchPlan requires both subscriptionExternalId and newPlanRef.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$path = '/v2/subscription/subscriptions/' . rawurlencode($subRef) . '/upgrade';
		$body = [
			'locale' => $locale,
			'conversationId' => 'upg_' . $subRef,
			'newPricingPlanReferenceCode' => $planRef,
			'upgradePeriod' => 'NOW',
			'useTrial' => false,
		];

		$response = $this->client()->request('POST', $baseUrl, $path, $body, $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription upgrade failed.'));
		}

		$data = is_array($response['data'] ?? null) ? $response['data'] : $response;

		return [
			'subscriptionId' => trim((string) ($data['referenceCode'] ?? $subRef)) ?: $subRef,
			'planRef' => trim((string) ($data['pricingPlanReferenceCode'] ?? $planRef)) ?: $planRef,
			'status' => $this->mapIyzicoSubscriptionStatus((string) ($data['subscriptionStatus'] ?? 'ACTIVE')),
			'currentPeriodStart' => $this->normalizeTimestamp($data['startDate'] ?? null),
			'currentPeriodEnd' => $this->normalizeTimestamp($data['endDate'] ?? null),
			'raw' => $response,
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function pauseSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		unset($subscriptionExternalId, $gatewayConfig);
		throw new WireException('iyzico Subscription v2 REST API does not support pausing active subscriptions.');
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function resumeSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		return $this->activateSubscription($subscriptionExternalId, $gatewayConfig);
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function cancelSubscription(string $subscriptionExternalId, bool $immediately, array $gatewayConfig): array
	{
		$subRef = trim($subscriptionExternalId);
		if ($subRef === '') {
			throw new WireException('iyzico cancelSubscription requires subscriptionExternalId.');
		}

		if (!$immediately) {
			return [
				'subscriptionId' => $subRef,
				'status' => 'active',
				'cancelAtPeriodEnd' => true,
				'deferred' => true,
			];
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$path = '/v2/subscription/subscriptions/' . rawurlencode($subRef) . '/cancel';

		$response = $this->client()->request('POST', $baseUrl, $path, [
			'locale' => $locale,
			'conversationId' => 'can_' . $subRef,
		], $apiKey, $secretKey);

		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription cancellation failed.'));
		}

		return [
			'subscriptionId' => $subRef,
			'status' => 'canceled',
			'cancelAtPeriodEnd' => false,
			'raw' => $response,
		];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function reactivateSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subRef = trim($subscriptionExternalId);
		if ($subRef === '') {
			throw new WireException('iyzico subscription reactivation requires subscriptionExternalId.');
		}

		$details = $this->getSubscriptionDetails($subRef, $gatewayConfig);
		$rawData = is_array($details['raw']['data'] ?? null) ? $details['raw']['data'] : [];
		$rawRemoteStatus = strtoupper(trim((string) ($rawData['subscriptionStatus'] ?? '')));
		if ($rawRemoteStatus === 'ACTIVE') {
			return [
				'subscriptionId' => $subRef,
				'status' => 'active',
				'cancelAtPeriodEnd' => false,
				'raw' => $details['raw'] ?? [],
			];
		}
		if ($rawRemoteStatus === 'PENDING') {
			return $this->activateSubscription($subRef, $gatewayConfig);
		}

		throw new WireException("iyzico subscription '{$subRef}' cannot be reactivated from status '{$rawRemoteStatus}'.");
	}

	/**
	 * Resolve a subscription card-update form URL or safe fallback return URL when no standalone portal exists.
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function customerPortalUrl(string $customerExternalId, string $returnUrl, array $gatewayConfig): string
	{
		$custRef = trim($customerExternalId);
		$cleanReturn = $this->normalizeAbsoluteUrl(trim($returnUrl));
		if ($custRef === '') {
			throw new WireException('iyzico customerPortalUrl requires customerExternalId.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		if ($cleanReturn === '') {
			throw new WireException('iyzico card-update checkout form requires a non-empty returnUrl.');
		}

		$response = $this->client()->request('POST', $baseUrl, '/v2/subscription/card-update/checkoutform/initialize', [
			'locale' => $locale,
			'conversationId' => 'cu_' . $custRef,
			'customerReferenceCode' => $custRef,
			'callbackUrl' => $cleanReturn,
		], $apiKey, $secretKey);

		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico card-update form initialization failed.'));
		}

		$pageUrl = self::sanitizePaymentPageUrl($response['paymentPageUrl'] ?? '');
		if ($pageUrl !== '') {
			return $pageUrl;
		}

		$token = trim((string) ($response['token'] ?? ''));
		if ($token !== '') {
			return $baseUrl . '/checkoutform/v2/subscription/card-update?token=' . rawurlencode($token);
		}

		return '';
	}

	/**
	 * Retrieve live iyzico Subscription v2 details (`GET /v2/subscription/subscriptions/{ref}`).
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function getSubscriptionDetails(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subRef = trim($subscriptionExternalId);
		if ($subRef === '') {
			throw new WireException('iyzico getSubscriptionDetails requires subscriptionExternalId.');
		}

		[$apiKey, $secretKey, $baseUrl] = $this->resolveConfig($gatewayConfig);
		$path = '/v2/subscription/subscriptions/' . rawurlencode($subRef);
		$response = $this->client()->request('GET', $baseUrl, $path, [], $apiKey, $secretKey);
		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription details retrieval failed.'));
		}

		$data = is_array($response['data'] ?? null) ? $response['data'] : [];

		return [
			'subscriptionId' => trim((string) ($data['referenceCode'] ?? $subRef)),
			'customerId' => trim((string) ($data['customerReferenceCode'] ?? '')),
			'planRef' => trim((string) ($data['pricingPlanReferenceCode'] ?? '')),
			'status' => $this->mapIyzicoSubscriptionStatus((string) ($data['subscriptionStatus'] ?? '')),
			'currentPeriodStart' => $this->normalizeTimestamp($data['startDate'] ?? null),
			'currentPeriodEnd' => $this->normalizeTimestamp($data['endDate'] ?? null),
			'trialEndsAt' => $this->normalizeTimestamp($data['trialEndDate'] ?? null),
			'cancelAtPeriodEnd' => !empty($data['delayedCancellation']),
			'raw' => $response,
		];
	}

	/**
	 * Verify `X-IYZ-SIGNATURE-V3` HMAC-SHA256 signature and parse direct payment or subscription webhooks.
	 *
	 * @param array<string, string> $headers
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function verifyAndParseWebhook(string $rawBody, array $headers, array $gatewayConfig): WebhookEvent
	{
		$secretKey = trim((string) ($gatewayConfig['secret_key'] ?? ''));
		if ($secretKey === '') {
			throw new WireException('iyzico secret_key is not configured for webhook verification.');
		}

		$normalizedHeaders = [];
		foreach ($headers as $k => $v) {
			$normalizedHeaders[strtolower(trim($k))] = trim($v);
		}

		$signatureHeader = $normalizedHeaders['x-iyz-signature-v3'] ?? '';
		if ($signatureHeader === '') {
			throw new WireException('Missing X-IYZ-SIGNATURE-V3 webhook signature header.');
		}

		if (strlen($rawBody) > self::MAX_WEBHOOK_BYTES) {
			throw new WireException('iyzico webhook payload exceeds maximum allowed size.');
		}

		try {
			$decoded = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new WireException('Malformed JSON in iyzico webhook payload: ' . $e->getMessage());
		}

		if (!is_array($decoded)) {
			throw new WireException('iyzico webhook payload must decode to a JSON object.');
		}

		$fallbackMerchantId = trim((string) ($gatewayConfig['merchant_id'] ?? ''));
		if (!IyzicoAuthSigner::verifyWebhookSignature($secretKey, $signatureHeader, $decoded, $fallbackMerchantId)) {
			throw new WireException('Invalid X-IYZ-SIGNATURE-V3 webhook signature.');
		}

		// Enforce optional timestamp replay tolerance when iyziEventTime is provided.
		if (isset($decoded['iyziEventTime']) && is_numeric($decoded['iyziEventTime'])) {
			$rawEventTime = (int) $decoded['iyziEventTime'];
			$eventTs = $rawEventTime > 9_999_999_999 ? intdiv($rawEventTime, 1000) : $rawEventTime;
			$rawTol = $gatewayConfig['webhook_tolerance_seconds'] ?? null;
			$tolerance = (is_numeric($rawTol) && (int) $rawTol > 0) ? min(86400, (int) $rawTol) : 300;
			if ($eventTs > 0 && abs(time() - $eventTs) > $tolerance) {
				throw new WireException('iyzico webhook iyziEventTime exceeds allowed replay tolerance.');
			}
		}

		if (IyzicoAuthSigner::isSubscriptionWebhookPayload($decoded)) {
			return $this->parseSubscriptionWebhook($decoded, $fallbackMerchantId);
		}

		$paymentId = trim(self::scalarFromArray($decoded, 'paymentId', 'iyziPaymentId'));
		$token = trim(self::scalarFromArray($decoded, 'token'));
		$conversationId = trim(self::scalarFromArray($decoded, 'paymentConversationId', 'conversationId'));
		$eventType = trim(self::scalarFromArray($decoded, 'iyziEventType', 'eventType'));
		if ($eventType === '') {
			$eventType = 'PAYMENT_WEBHOOK';
		}
		$rawStatus = trim(self::scalarFromArray($decoded, 'status'));

		// Derive externalEventId deterministically from the HMAC-signed fields so unsigned fields cannot bypass deduplication.
		$signedBasis = IyzicoAuthSigner::buildWebhookSignatureInput('', $decoded, $fallbackMerchantId);
		$externalEventId = 'iyz_' . substr(hash('sha256', $signedBasis), 0, 48);

		$txExtRef = $token !== '' ? $token : ($paymentId !== '' ? $paymentId : null);
		$txHash = preg_match('/^[a-f0-9]{64}$/i', $conversationId) === 1 ? strtolower($conversationId) : null;
		$mappedStatus = $this->mapIyzicoWebhookTxStatus($eventType, $rawStatus);

		if ($paymentId !== '') {
			$settlementMeta = [
				'paymentId' => $paymentId,
				'external_reference' => $paymentId,
			];
			if ($token !== '') {
				$settlementMeta['checkout_reference'] = $token;
			}
			$decoded['_settlement_meta'] = $settlementMeta;
		}

		return new WebhookEvent(
			externalEventId: $externalEventId,
			eventType: $eventType,
			transactionExternalReference: $txExtRef,
			transactionHash: $txHash,
			newStatus: $mappedStatus,
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			message: trim(self::scalarFromArray($decoded, 'errorMessage', 'message')),
			payload: $decoded,
		);
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	private function initiatePayment(PaymentIntentRequest $request, array $gatewayConfig, string $operation): TransactionOutcome
	{
		[$apiKey, $secretKey, $baseUrl, $defaultLocale] = $this->resolveConfig($gatewayConfig);
		$locale = $this->resolveLocale($request->metadata['locale'] ?? $defaultLocale);
		$basket = IyzicoBasketBuilder::buildFromRequest($request);

		$conversationId = $this->resolveConversationId($request);
		$basketId = trim((string) ($request->metadata['basket_id'] ?? ($request->payableId !== '' ? $request->payableId : $conversationId)));
		$paymentGroup = strtoupper(trim((string) ($request->metadata['payment_group'] ?? 'PRODUCT')));
		if (!in_array($paymentGroup, ['PRODUCT', 'LISTING', 'SUBSCRIPTION'], true)) {
			$paymentGroup = 'PRODUCT';
		}

		$buyer = $this->buildBuyerBlock($request);
		$shippingAddress = $this->buildAddressBlock($request->metadata['shipping_address'] ?? null, $request, $buyer);
		$billingAddress = $this->buildAddressBlock($request->metadata['billing_address'] ?? null, $request, $buyer);

		$checkoutMode = strtolower(trim((string) ($request->metadata['checkout_mode'] ?? '')));
		$hasRawCard = trim((string) ($request->cardData['number'] ?? $request->cardData['card_number'] ?? $request->cardData['cardNumber'] ?? '')) !== '';
		$savedToken = trim((string) ($request->paymentSourceToken ?? $request->cardData['card_token'] ?? $request->cardData['cardToken'] ?? ''));
		$hasCardOrToken = $hasRawCard || $savedToken !== '';

		$useCheckoutForm = in_array($checkoutMode, ['checkout_form', 'hosted', 'offsite'], true)
			|| !empty($request->metadata['use_checkout_form'])
			|| !$hasCardOrToken;

		$callbackUrl = $this->normalizeAbsoluteUrl(trim((string) ($request->metadata['callback_url'] ?? $request->returnUrl)));

		if ($useCheckoutForm) {
			if ($callbackUrl === '') {
				throw new WireException('iyzico Hosted Checkout Form requires returnUrl or metadata.callback_url.');
			}

			$enabledInstallments = $this->resolveEnabledInstallments($request);
			$payload = [
				'locale' => $locale,
				'conversationId' => $conversationId,
				'price' => $basket['price'],
				'paidPrice' => $basket['paidPrice'],
				'currency' => $request->amount->currency,
				'basketId' => $basketId,
				'paymentGroup' => $paymentGroup,
				'callbackUrl' => $callbackUrl,
				'enabledInstallments' => $enabledInstallments,
				'buyer' => $buyer,
				'shippingAddress' => $shippingAddress,
				'billingAddress' => $billingAddress,
				'basketItems' => $basket['basketItems'],
			];

			$cardUserKey = $this->resolveCardUserKey($request);
			if ($cardUserKey !== '') {
				$payload['cardUserKey'] = $cardUserKey;
			}

			$response = $this->client()->request(
				'POST',
				$baseUrl,
				'/payment/iyzipos/checkoutform/initialize/auth/ecom',
				$payload,
				$apiKey,
				$secretKey
			);

			if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
				return new TransactionOutcome(
					status: TransactionStatus::Failed,
					externalReference: (string) ($response['paymentId'] ?? ''),
					message: IyzicoHttpClient::extractErrorMessage($response, 'iyzico Checkout Form initialization failed.'),
					rawResponse: [
						'driver' => 'iyzico',
						'operation' => $operation,
						'mode' => 'checkout_form',
						'conversationId' => $conversationId,
						'errorCode' => (string) ($response['errorCode'] ?? ''),
						'errorMessage' => (string) ($response['errorMessage'] ?? ''),
					],
				);
			}

			$cfToken = trim((string) ($response['token'] ?? ''));
			$paymentPageUrl = self::sanitizePaymentPageUrl($response['paymentPageUrl'] ?? '');
			if ($paymentPageUrl === '' && $cfToken !== '') {
				$paymentPageUrl = $baseUrl . '/checkoutform/v2/auth?token=' . rawurlencode($cfToken);
			}
			$checkoutFormContent = (string) ($response['checkoutFormContent'] ?? '');

			return new TransactionOutcome(
				status: TransactionStatus::Redirect,
				externalReference: $cfToken,
				message: 'iyzico Hosted Checkout Form initialized.',
				redirectUrl: $paymentPageUrl,
				redirectMethod: 'GET',
				redirectData: [
					'mode' => 'checkout_form',
					'token' => $cfToken,
					'paymentPageUrl' => $paymentPageUrl,
					'checkoutFormContent' => $checkoutFormContent,
				],
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => $operation,
					'mode' => 'checkout_form',
					'checkout_reference' => $cfToken,
					'paymentPageUrl' => $paymentPageUrl,
					'checkoutFormContent' => $checkoutFormContent,
					'conversationId' => $conversationId,
					'basketId' => $basketId,
					'price' => $basket['price'],
					'paidPrice' => $basket['paidPrice'],
				],
			);
		}

		$cardUserKey = $this->resolveCardUserKey($request);
		$paymentCard = $this->buildPaymentCardBlock(
			$request->cardData,
			$savedToken,
			$cardUserKey,
			$request->customerName !== '' ? $request->customerName : trim($buyer['name'] . ' ' . $buyer['surname'])
		);

		$installmentCount = max(1, (int) ($request->installments ?? ($request->metadata['installments'] ?? 1)));
		$paymentChannel = strtoupper(trim((string) ($request->metadata['payment_channel'] ?? 'WEB')));
		$use3ds = !empty($request->metadata['require_3ds'])
			|| !empty($request->cardData['require_3ds'])
			|| in_array($checkoutMode, ['3ds', 'three_ds', 'threedsecure'], true);

		$commonPayload = [
			'locale' => $locale,
			'conversationId' => $conversationId,
			'price' => $basket['price'],
			'paidPrice' => $basket['paidPrice'],
			'currency' => $request->amount->currency,
			'installment' => $installmentCount,
			'basketId' => $basketId,
			'paymentChannel' => $paymentChannel !== '' ? $paymentChannel : 'WEB',
			'paymentGroup' => $paymentGroup,
			'paymentCard' => $paymentCard,
			'buyer' => $buyer,
			'shippingAddress' => $shippingAddress,
			'billingAddress' => $billingAddress,
			'basketItems' => $basket['basketItems'],
		];

		if ($use3ds) {
			if ($callbackUrl === '') {
				throw new WireException('iyzico 3DS payment requires returnUrl or metadata.callback_url.');
			}
			$commonPayload['callbackUrl'] = $callbackUrl;

			$response = $this->client()->request('POST', $baseUrl, '/payment/3dsecure/initialize', $commonPayload, $apiKey, $secretKey);
			if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
				return new TransactionOutcome(
					status: TransactionStatus::Failed,
					externalReference: (string) ($response['paymentId'] ?? ''),
					message: IyzicoHttpClient::extractErrorMessage($response, 'iyzico 3D Secure initialization failed.'),
					rawResponse: [
						'driver' => 'iyzico',
						'operation' => $operation,
						'mode' => '3ds',
						'conversationId' => $conversationId,
						'errorCode' => (string) ($response['errorCode'] ?? ''),
						'errorMessage' => (string) ($response['errorMessage'] ?? ''),
					],
				);
			}

			$rawThreeDs = (string) ($response['threeDSHtmlContent'] ?? '');
			$decodedHtml = $this->decodeThreeDsHtml($rawThreeDs);
			$paymentId = trim((string) ($response['paymentId'] ?? ''));

			return new TransactionOutcome(
				status: TransactionStatus::Redirect,
				externalReference: $paymentId,
				message: '3D Secure verification required.',
				redirectUrl: '',
				redirectMethod: 'POST',
				redirectData: [
					'mode' => '3ds',
					'paymentId' => $paymentId,
					'conversationId' => $conversationId,
					'threeDSHtmlContent' => $decodedHtml,
					'threeDSHtmlContentRaw' => $rawThreeDs,
				],
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => $operation,
					'mode' => '3ds',
					'paymentId' => $paymentId,
					'conversationId' => $conversationId,
					'basketId' => $basketId,
					'threeDSHtmlContent' => $decodedHtml,
				],
			);
		}

		$response = $this->client()->request('POST', $baseUrl, '/payment/auth', $commonPayload, $apiKey, $secretKey);
		$directPaymentStatus = isset($response['paymentStatus']) && is_scalar($response['paymentStatus'])
			? strtoupper(trim((string) $response['paymentStatus']))
			: '';
		if (
			strtolower(trim((string) ($response['status'] ?? ''))) !== 'success'
			|| ($directPaymentStatus !== '' && $directPaymentStatus !== 'SUCCESS')
		) {
			return new TransactionOutcome(
				status: TransactionStatus::Failed,
				externalReference: (string) ($response['paymentId'] ?? ''),
				message: IyzicoHttpClient::extractErrorMessage($response, 'iyzico direct payment failed.'),
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => $operation,
					'mode' => 'direct',
					'conversationId' => $conversationId,
					'errorCode' => (string) ($response['errorCode'] ?? ''),
					'errorMessage' => (string) ($response['errorMessage'] ?? ''),
				],
			);
		}

		$paymentId = trim((string) ($response['paymentId'] ?? ''));
		$itemTransactions = $this->normalizeItemTransactions($response);
		$primaryTxId = $itemTransactions !== [] ? $itemTransactions[0]['paymentTransactionId'] : '';
		[$feeMinor, $netMinor] = $this->extractIyzicoFees($response, $request->amount->currency, $request->amount->minorUnits);
		$fraudStatus = self::resolveFraudStatus($response);
		if ($fraudStatus === -1 || $fraudStatus === 0) {
			return new TransactionOutcome(
				status: $fraudStatus === -1 ? TransactionStatus::Failed : TransactionStatus::Pending,
				externalReference: $paymentId,
				message: $fraudStatus === -1
					? 'iyzico payment rejected by fraud review (fraudStatus: -1).'
					: 'iyzico payment is pending fraud review (fraudStatus: 0).',
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => $operation,
					'mode' => 'direct',
					'paymentId' => $paymentId,
					'conversationId' => (string) ($response['conversationId'] ?? $conversationId),
					'basketId' => (string) ($response['basketId'] ?? $basketId),
					'fraudStatus' => $fraudStatus,
					'installment' => (int) ($response['installment'] ?? $installmentCount),
					'authCode' => (string) ($response['authCode'] ?? ''),
					'hostReference' => (string) ($response['hostReference'] ?? ''),
					'primaryPaymentTransactionId' => $primaryTxId,
					'itemTransactions' => $itemTransactions,
				],
				feeMinor: $feeMinor,
				netMinor: $netMinor,
			);
		}

		return new TransactionOutcome(
			status: TransactionStatus::Success,
			externalReference: $paymentId,
			message: $operation === 'authorize' ? 'iyzico direct authorization succeeded.' : 'iyzico direct payment settled.',
			settledAmount: $request->amount,
			rawResponse: [
				'driver' => 'iyzico',
				'operation' => $operation,
				'mode' => 'direct',
				'paymentId' => $paymentId,
				'conversationId' => (string) ($response['conversationId'] ?? $conversationId),
				'basketId' => (string) ($response['basketId'] ?? $basketId),
				'fraudStatus' => $response['fraudStatus'] ?? null,
				'installment' => (int) ($response['installment'] ?? $installmentCount),
				'authCode' => (string) ($response['authCode'] ?? ''),
				'hostReference' => (string) ($response['hostReference'] ?? ''),
				'primaryPaymentTransactionId' => $primaryTxId,
				'itemTransactions' => $itemTransactions,
			],
			feeMinor: $feeMinor,
			netMinor: $netMinor,
		);
	}

	/**
	 * @param array<string, mixed> $requestData
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	private function completeThreeDsPayment(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome
	{
		$storedExtRef = trim($tx->externalReference);
		$storedPaymentId = trim((string) ($tx->responseData['paymentId'] ?? ''));
		$authoritativePaymentId = $storedExtRef !== '' ? $storedExtRef : $storedPaymentId;
		$reqPaymentId = trim(self::scalarFromArray($requestData, 'paymentId'));

		if ($authoritativePaymentId !== '') {
			if ($reqPaymentId !== '' && !hash_equals($authoritativePaymentId, $reqPaymentId)) {
				throw new WireException('Return paymentId does not match transaction reference.');
			}
			$paymentId = $authoritativePaymentId;
		} else {
			$paymentId = $reqPaymentId;
		}

		$expectedConversationId = trim((string) ($tx->responseData['conversationId'] ?? ''));
		$reqConversationId = trim(self::scalarFromArray($requestData, 'conversationId'));
		if ($expectedConversationId !== '' && $reqConversationId !== '' && !hash_equals($expectedConversationId, $reqConversationId)) {
			throw new WireException('Return conversationId does not match transaction reference.');
		}

		$cbStatus = strtolower(trim(self::scalarFromArray($requestData, 'status')));
		$mdStatus = trim(self::scalarFromArray($requestData, 'mdStatus'));

		if ($cbStatus === 'failure' || ($mdStatus !== '' && $mdStatus !== '1')) {
			return new TransactionOutcome(
				status: TransactionStatus::Failed,
				externalReference: $paymentId,
				message: $mdStatus !== ''
					? "3D Secure authentication failed (mdStatus: {$mdStatus})."
					: '3D Secure authentication failed.',
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => 'complete_return',
					'mode' => '3ds',
					'paymentId' => $paymentId,
					'mdStatus' => $mdStatus,
				],
			);
		}

		if ($paymentId === '') {
			throw new WireException('Cannot complete iyzico 3DS return: missing paymentId.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$conversationId = $expectedConversationId !== ''
			? $expectedConversationId
			: ($reqConversationId !== '' ? $reqConversationId : $tx->id);
		$payload = [
			'locale' => $locale,
			'conversationId' => $conversationId,
			'paymentId' => $paymentId,
		];
		$conversationData = trim(self::scalarFromArray($requestData, 'conversationData'));
		if ($conversationData !== '') {
			$payload['conversationData'] = $conversationData;
		}

		$response = $this->client()->request('POST', $baseUrl, '/payment/3dsecure/auth', $payload, $apiKey, $secretKey);

		return $this->buildCompletionOutcome($tx, $response, '3ds', $paymentId);
	}

	/**
	 * @param array<string, mixed> $requestData
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	private function completeCheckoutFormPayment(TransactionRecord $tx, array $requestData, array $gatewayConfig): TransactionOutcome
	{
		$storedCheckoutRef = trim((string) ($tx->responseData['checkout_reference'] ?? ''));
		$storedExtRef = trim($tx->externalReference);
		$storedRedirectToken = $this->extractTokenFromRedirectUrl($tx->redirectUrl());
		$authoritativeToken = $storedCheckoutRef !== ''
			? $storedCheckoutRef
			: ($storedExtRef !== '' ? $storedExtRef : $storedRedirectToken);

		$reqToken = trim(self::scalarFromArray($requestData, 'token'));
		if ($authoritativeToken !== '') {
			if ($reqToken !== '' && !hash_equals($authoritativeToken, $reqToken)) {
				throw new WireException('Return token does not match stored checkout reference.');
			}
			$token = $authoritativeToken;
		} else {
			$token = $reqToken;
		}

		if ($token === '') {
			throw new WireException('Cannot complete iyzico Checkout Form return: missing token.');
		}

		$expectedConversationId = trim((string) ($tx->responseData['conversationId'] ?? ''));
		$reqConversationId = trim(self::scalarFromArray($requestData, 'conversationId'));
		if ($expectedConversationId !== '' && $reqConversationId !== '' && !hash_equals($expectedConversationId, $reqConversationId)) {
			throw new WireException('Return conversationId does not match transaction reference.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$conversationId = $expectedConversationId !== ''
			? $expectedConversationId
			: ($reqConversationId !== '' ? $reqConversationId : $tx->id);

		$response = $this->client()->request('POST', $baseUrl, '/payment/iyzipos/checkoutform/auth/ecom/detail', [
			'locale' => $locale,
			'conversationId' => $conversationId,
			'token' => $token,
		], $apiKey, $secretKey);

		$responseToken = trim((string) ($response['token'] ?? ''));
		if ($responseToken !== '' && !hash_equals($token, $responseToken)) {
			throw new WireException('iyzico Checkout Form response token does not match checkout reference.');
		}

		return $this->buildCompletionOutcome($tx, $response, 'checkout_form', $tx->externalReference);
	}

	private function extractTokenFromRedirectUrl(string $redirectUrl): string
	{
		if ($redirectUrl === '') {
			return '';
		}
		$query = (string) parse_url($redirectUrl, PHP_URL_QUERY);
		if ($query === '') {
			return '';
		}
		parse_str($query, $qParams);

		return is_string($qParams['token'] ?? null) ? trim($qParams['token']) : '';
	}

	/**
	 * @param array<string, mixed> $response
	 * @throws WireException
	 */
	private function buildCompletionOutcome(
		TransactionRecord $tx,
		array $response,
		string $mode,
		string $fallbackExternalRef,
	): TransactionOutcome {
		$apiStatus = strtolower(trim((string) ($response['status'] ?? '')));
		$paymentStatus = strtoupper(trim((string) ($response['paymentStatus'] ?? '')));
		$paymentId = trim((string) ($response['paymentId'] ?? $fallbackExternalRef));
		$itemTransactions = $this->normalizeItemTransactions($response);
		$primaryTxId = $itemTransactions !== [] ? $itemTransactions[0]['paymentTransactionId'] : '';

		$isPaymentSucceeded = $apiStatus === 'success' && (
			$paymentStatus === 'SUCCESS'
			|| ($mode === '3ds' && $paymentStatus === '')
		);
		if (!$isPaymentSucceeded) {
			$pendingStatuses = [
				'',
				'INIT_THREEDS',
				'CALLBACK_THREEDS',
				'INIT_CHECKOUT_FORM',
				'INIT_APM',
				'INIT_BANK_TRANSFER',
				'INIT_CREDIT',
				'PENDING_CREDIT',
				'BKM_POS_SELECTED',
				'CALLBACK_PECCO',
				'INIT_CONTACTLESS',
			];
			$status = in_array($paymentStatus, $pendingStatuses, true) && $apiStatus === 'success'
				? TransactionStatus::Pending
				: TransactionStatus::Failed;

			return new TransactionOutcome(
				status: $status,
				externalReference: $paymentId,
				message: IyzicoHttpClient::extractErrorMessage(
					$response,
					$paymentStatus !== '' ? "iyzico payment status: {$paymentStatus}." : 'iyzico payment completion failed.'
				),
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => 'complete_return',
					'mode' => $mode,
					'paymentId' => $paymentId,
					'paymentStatus' => $paymentStatus,
					'itemTransactions' => $itemTransactions,
				],
			);
		}

		$expectedConversationId = trim((string) ($tx->responseData['conversationId'] ?? ''));
		$responseConversationId = trim((string) ($response['conversationId'] ?? ''));
		if (
			$expectedConversationId !== ''
			&& $responseConversationId !== ''
			&& !hash_equals($expectedConversationId, $responseConversationId)
		) {
			throw new WireException('iyzico payment conversationId does not match transaction reference.');
		}

		if ($mode === '3ds') {
			$expectedPaymentId = trim($tx->externalReference !== '' ? $tx->externalReference : (string) ($tx->responseData['paymentId'] ?? ''));
			$responsePaymentId = trim((string) ($response['paymentId'] ?? ''));
			if ($expectedPaymentId !== '' && $responsePaymentId !== '' && $responsePaymentId !== $expectedPaymentId) {
				throw new WireException('iyzico 3DS paymentId does not match transaction reference.');
			}
		}

		$expectedCurrency = strtoupper(trim($tx->paymentAmount->currency));
		$responseCurrency = is_string($response['currency'] ?? null) ? strtoupper(trim($response['currency'])) : '';
		if ($tx->paymentAmount->amountMinor > 0 && $responseCurrency === '') {
			throw new WireException("iyzico payment completion response is missing currency (expected '{$expectedCurrency}').");
		}
		if ($responseCurrency !== '' && $responseCurrency !== $expectedCurrency) {
			throw new WireException("iyzico payment currency '{$responseCurrency}' does not match expected '{$expectedCurrency}'.");
		}

		$rawPaidPrice = $response['paidPrice'] ?? null;
		$hasPaidPrice = $rawPaidPrice !== null && $rawPaidPrice !== '';
		if (!$hasPaidPrice && $tx->paymentAmount->amountMinor > 0) {
			throw new WireException('iyzico payment completion response is missing settled paidPrice.');
		}

		$settled = $tx->paymentAmount;
		if ($hasPaidPrice) {
			if (!is_string($rawPaidPrice) && !is_int($rawPaidPrice) && !is_float($rawPaidPrice)) {
				throw new WireException('iyzico payment completion response has invalid paidPrice.');
			}
			try {
				$settled = $this->moneyFromApiScalar($rawPaidPrice, $tx->paymentAmount->currency, $tx->paymentAmount->minorUnits);
			} catch (\InvalidArgumentException $e) {
				throw new WireException('iyzico payment completion response has malformed paidPrice: ' . $e->getMessage(), 0, $e);
			}
		}

		if ($tx->paymentAmount->amountMinor > 0 && $settled->amountMinor < $tx->paymentAmount->amountMinor) {
			throw new WireException('iyzico settled paidPrice is less than expected transaction amount.');
		}

		[$feeMinor, $netMinor] = $this->extractIyzicoFees($response, $tx->paymentAmount->currency, $tx->paymentAmount->minorUnits);
		$fraudStatus = self::resolveFraudStatus($response);
		if ($fraudStatus === -1 || $fraudStatus === 0) {
			return new TransactionOutcome(
				status: $fraudStatus === -1 ? TransactionStatus::Failed : TransactionStatus::Pending,
				externalReference: $paymentId,
				message: $fraudStatus === -1
					? 'iyzico payment rejected by fraud review (fraudStatus: -1).'
					: 'iyzico payment is pending fraud review (fraudStatus: 0).',
				rawResponse: [
					'driver' => 'iyzico',
					'operation' => 'complete_return',
					'mode' => $mode,
					'paymentId' => $paymentId,
					'paymentStatus' => $paymentStatus,
					'conversationId' => (string) ($response['conversationId'] ?? $tx->responseData['conversationId'] ?? ''),
					'basketId' => (string) ($response['basketId'] ?? ''),
					'fraudStatus' => $fraudStatus,
					'installment' => (int) ($response['installment'] ?? 1),
					'authCode' => (string) ($response['authCode'] ?? ''),
					'hostReference' => (string) ($response['hostReference'] ?? ''),
					'primaryPaymentTransactionId' => $primaryTxId,
					'itemTransactions' => $itemTransactions,
				],
				feeMinor: $feeMinor,
				netMinor: $netMinor,
			);
		}

		return new TransactionOutcome(
			status: TransactionStatus::Success,
			externalReference: $paymentId,
			message: $mode === 'checkout_form' ? 'iyzico Checkout Form payment completed.' : 'iyzico 3D Secure payment completed.',
			settledAmount: $settled,
			rawResponse: [
				'driver' => 'iyzico',
				'operation' => 'complete_return',
				'mode' => $mode,
				'paymentId' => $paymentId,
				'paymentStatus' => $paymentStatus,
				'conversationId' => (string) ($response['conversationId'] ?? $tx->responseData['conversationId'] ?? ''),
				'basketId' => (string) ($response['basketId'] ?? ''),
				'fraudStatus' => $response['fraudStatus'] ?? null,
				'installment' => (int) ($response['installment'] ?? 1),
				'authCode' => (string) ($response['authCode'] ?? ''),
				'hostReference' => (string) ($response['hostReference'] ?? ''),
				'primaryPaymentTransactionId' => $primaryTxId,
				'itemTransactions' => $itemTransactions,
			],
			feeMinor: $feeMinor,
			netMinor: $netMinor,
		);
	}

	/**
	 * Query live iyzico payment details (`POST /payment/detail`) for stale transaction reconciliation.
	 *
	 * @param array<string, mixed> $gatewayConfig
	 * @throws WireException
	 */
	public function fetchTransactionStatus(TransactionRecord $tx, array $gatewayConfig): TransactionOutcome
	{
		$mode = strtolower(trim((string) ($tx->responseData['mode'] ?? '')));
		if ($mode === 'checkout_form') {
			return $this->completeCheckoutFormPayment($tx, [], $gatewayConfig);
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$paymentId = trim($tx->externalReference !== '' ? $tx->externalReference : (string) ($tx->responseData['paymentId'] ?? ''));
		$conversationId = trim((string) ($tx->responseData['conversationId'] ?? ($tx->hash !== '' ? $tx->hash : '')));
		if ($paymentId === '' && $conversationId === '') {
			throw new WireException('iyzico payment status check requires paymentId or conversationId.');
		}

		$payload = ['locale' => $locale];
		if ($paymentId !== '') {
			$payload['paymentId'] = $paymentId;
		}
		if ($conversationId !== '') {
			$payload['conversationId'] = $conversationId;
			$payload['paymentConversationId'] = $conversationId;
		}

		$response = $this->client()->request('POST', $baseUrl, '/payment/detail', $payload, $apiKey, $secretKey);

		return $this->buildCompletionOutcome($tx, $response, 'detail', $paymentId !== '' ? $paymentId : $conversationId);
	}

	/**
	 * Extract iyzico gateway commission fee and net merchant payout minor units.
	 *
	 * @param array<string, mixed> $response
	 * @return array{0: int, 1: int}
	 */
	private function extractIyzicoFees(array $response, string $currency, int $minorUnits): array
	{
		$feeMinor = 0;
		foreach (['iyziCommissionFee', 'iyziCommissionRateAmount'] as $feeKey) {
			$raw = $response[$feeKey] ?? null;
			if ((is_string($raw) && trim($raw) !== '') || is_int($raw) || is_float($raw)) {
				try {
					$feeMinor += max(0, $this->moneyFromApiScalar($raw, $currency, $minorUnits)->amountMinor);
				} catch (\InvalidArgumentException) {
				}
			}
		}

		$netMinor = 0;
		$rawPayout = $response['merchantPayoutAmount'] ?? null;
		if ((is_string($rawPayout) && trim($rawPayout) !== '') || is_int($rawPayout) || is_float($rawPayout)) {
			try {
				$netMinor = $this->moneyFromApiScalar($rawPayout, $currency, $minorUnits)->amountMinor;
			} catch (\InvalidArgumentException) {
			}
		} elseif (is_array($response['itemTransactions'] ?? null)) {
			foreach ($response['itemTransactions'] as $item) {
				if (!is_array($item)) {
					continue;
				}
				$itemPayout = $item['merchantPayoutAmount'] ?? null;
				if ((is_string($itemPayout) && trim($itemPayout) !== '') || is_int($itemPayout) || is_float($itemPayout)) {
					try {
						$netMinor += $this->moneyFromApiScalar($itemPayout, $currency, $minorUnits)->amountMinor;
					} catch (\InvalidArgumentException) {
					}
				}
			}
		}

		return [$feeMinor, $netMinor];
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	private function activateSubscription(string $subscriptionExternalId, array $gatewayConfig): array
	{
		$subRef = trim($subscriptionExternalId);
		if ($subRef === '') {
			throw new WireException('iyzico subscription activation requires subscriptionExternalId.');
		}

		[$apiKey, $secretKey, $baseUrl, $locale] = $this->resolveConfig($gatewayConfig);
		$path = '/v2/subscription/subscriptions/' . rawurlencode($subRef) . '/activate';
		$response = $this->client()->request('POST', $baseUrl, $path, [
			'locale' => $locale,
			'conversationId' => 'act_' . $subRef,
		], $apiKey, $secretKey);

		if (strtolower(trim((string) ($response['status'] ?? ''))) !== 'success') {
			throw new WireException(IyzicoHttpClient::extractErrorMessage($response, 'iyzico subscription activation failed.'));
		}

		return [
			'subscriptionId' => $subRef,
			'status' => 'active',
			'raw' => $response,
		];
	}

	/**
	 * @param array<string, mixed> $decoded
	 */
	private function parseSubscriptionWebhook(array $decoded, string $fallbackMerchantId = ''): WebhookEvent
	{
		$eventType = trim(self::scalarFromArray($decoded, 'eventType', 'iyziEventType'));
		if ($eventType === '') {
			$eventType = 'subscription.updated';
		}
		$subRef = trim(self::scalarFromArray($decoded, 'subscriptionReferenceCode'));
		$orderRef = trim(self::scalarFromArray($decoded, 'orderReferenceCode'));
		$custRef = trim(self::scalarFromArray($decoded, 'customerReferenceCode'));
		$rawStatus = strtoupper(trim(self::scalarFromArray($decoded, 'status', 'subscriptionStatus')));

		[$subStatus, $eventKind, $txStatus] = $this->mapSubscriptionWebhookState($eventType, $rawStatus);

		$explicitCurrency = '';
		if (isset($decoded['currency']) && is_string($decoded['currency']) && preg_match('/^[A-Za-z]{3}$/', trim($decoded['currency'])) === 1) {
			$explicitCurrency = Money::normalizeCurrencyCode($decoded['currency']);
		}
		$parseCurrency = $explicitCurrency !== '' ? $explicitCurrency : 'TRY';

		$amountMinor = 0;
		if (isset($decoded['amount_minor']) && is_numeric($decoded['amount_minor'])) {
			$amountMinor = max(0, (int) $decoded['amount_minor']);
		} elseif (isset($decoded['paidPrice']) || isset($decoded['price'])) {
			$rawAmt = $decoded['paidPrice'] ?? $decoded['price'];
			if ((is_string($rawAmt) && trim($rawAmt) !== '') || is_int($rawAmt) || is_float($rawAmt)) {
				try {
					$amountMinor = max(0, $this->moneyFromApiScalar($rawAmt, $parseCurrency, Money::zero($parseCurrency)->minorUnits)->amountMinor);
				} catch (\InvalidArgumentException|\OverflowException) {
					$amountMinor = 0;
				}
			}
		}

		$decoded['_subscription'] = [
			'external_subscription_id' => $subRef,
			'external_customer_id' => $custRef,
			'status' => $subStatus,
			'plan_ref' => trim(self::scalarFromArray($decoded, 'pricingPlanReferenceCode')),
			'current_period_start' => $this->normalizeTimestamp($decoded['current_period_start'] ?? $decoded['startDate'] ?? null),
			'current_period_end' => $this->normalizeTimestamp($decoded['current_period_end'] ?? $decoded['endDate'] ?? null),
			'trial_ends_at' => $this->normalizeTimestamp($decoded['trial_ends_at'] ?? $decoded['trialEndDate'] ?? null),
			'cancel_at_period_end' => array_key_exists('delayedCancellation', $decoded) ? (bool) $decoded['delayedCancellation'] : null,
			'invoice_id' => $orderRef,
			'invoice_number' => '',
			'invoice_pdf_url' => '',
			'amount_minor' => $amountMinor,
			'tax_minor' => 0,
			'currency' => $explicitCurrency,
			'event_kind' => $eventKind,
		];

		$signedBasis = IyzicoAuthSigner::buildWebhookSignatureInput('', $decoded, $fallbackMerchantId);
		$externalEventId = 'iyz_sub_' . substr(hash('sha256', $signedBasis), 0, 48);

		return new WebhookEvent(
			externalEventId: $externalEventId,
			eventType: $eventType,
			transactionExternalReference: $orderRef !== '' ? $orderRef : ($subRef !== '' ? $subRef : null),
			transactionHash: null,
			newStatus: $txStatus,
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			message: trim(self::scalarFromArray($decoded, 'message')),
			payload: $decoded,
		);
	}

	/**
	 * @return array{0: string, 1: string, 2: ?TransactionStatus}
	 */
	private function mapSubscriptionWebhookState(string $eventType, string $rawStatus): array
	{
		$normType = str_replace(['_', '-'], '.', strtolower(trim($eventType)));
		if (str_contains($normType, 'order.success') || str_contains($normType, 'invoice.paid')) {
			return ['active', 'invoice.paid', TransactionStatus::Success];
		}
		if (str_contains($normType, 'order.failure') || str_contains($normType, 'payment.failed')) {
			return ['past_due', 'invoice.payment_failed', TransactionStatus::Failed];
		}
		if (str_contains($normType, 'cancel')) {
			return ['canceled', 'subscription.canceled', TransactionStatus::Canceled];
		}
		if (str_contains($normType, 'expire')) {
			return ['expired', 'subscription.expired', null];
		}
		if (str_contains($normType, 'trial')) {
			return ['trialing', 'subscription.updated', null];
		}
		if (str_contains($normType, 'activat') || str_contains($normType, 'resum')) {
			return ['active', 'subscription.activated', null];
		}
		if (str_contains($normType, 'upgrade') || str_contains($normType, 'plan')) {
			return ['active', 'subscription.updated', null];
		}

		$subStatus = match ($rawStatus) {
			'SUCCESS', 'ACTIVE' => 'active',
			'FAILURE', 'UNPAID' => 'past_due',
			'CANCELED', 'CANCELLED' => 'canceled',
			'EXPIRED' => 'expired',
			'PENDING' => 'incomplete',
			default => 'active',
		};

		return [$subStatus, $eventType !== '' ? $eventType : 'subscription.updated', null];
	}

	private function mapIyzicoWebhookTxStatus(string $eventType, string $rawStatus): ?TransactionStatus
	{
		$upper = strtoupper(trim($rawStatus));
		if ($upper === 'SUCCESS') {
			return TransactionStatus::Success;
		}
		if (in_array($upper, ['FAILURE', 'FAILED', 'ERROR', 'DECLINED'], true)) {
			return TransactionStatus::Failed;
		}
		if (in_array($upper, ['CANCELED', 'CANCELLED', 'VOIDED'], true)) {
			return TransactionStatus::Canceled;
		}
		if ($upper === 'PENDING') {
			return TransactionStatus::Pending;
		}

		return WebhookEvent::inferTransactionStatus($eventType, $rawStatus);
	}

	private function client(): IyzicoHttpClient
	{
		return new IyzicoHttpClient($this->http());
	}

	/**
	 * @param array<string, mixed> $gatewayConfig
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 * @throws WireException
	 */
	private function resolveConfig(array $gatewayConfig): array
	{
		$apiKey = trim((string) ($gatewayConfig['api_key'] ?? ''));
		$secretKey = trim((string) ($gatewayConfig['secret_key'] ?? ''));
		if ($apiKey === '' || $secretKey === '') {
			throw new WireException('iyzico gateway credentials (api_key and secret_key) are required.');
		}

		$mode = strtolower(trim((string) ($gatewayConfig['_mode'] ?? $gatewayConfig['mode'] ?? 'sandbox')));
		$baseRaw = $mode === 'live'
			? trim((string) ($gatewayConfig['live_base_url'] ?? self::DEFAULT_LIVE_BASE_URL))
			: trim((string) ($gatewayConfig['sandbox_base_url'] ?? self::DEFAULT_SANDBOX_BASE_URL));

		if ($baseRaw === '') {
			$baseRaw = $mode === 'live' ? self::DEFAULT_LIVE_BASE_URL : self::DEFAULT_SANDBOX_BASE_URL;
		}

		$baseUrl = IyzicoHttpClient::validateBaseUrl($baseRaw);
		$locale = $this->resolveLocale($gatewayConfig['default_locale'] ?? 'tr');

		return [$apiKey, $secretKey, $baseUrl, $locale];
	}

	private function resolveLocale(mixed $raw): string
	{
		$norm = strtolower(trim((string) $raw));

		return $norm === 'en' ? 'en' : 'tr';
	}

	private function resolveConversationId(PaymentIntentRequest $request): string
	{
		if (isset($request->metadata['conversation_id']) && is_string($request->metadata['conversation_id']) && trim($request->metadata['conversation_id']) !== '') {
			return trim($request->metadata['conversation_id']);
		}

		$returnHash = $this->extractTxHashFromReturnUrl($request->returnUrl);
		if ($returnHash !== '') {
			return $returnHash;
		}

		if (trim($request->payableReference) !== '') {
			return trim($request->payableReference);
		}
		if (trim($request->idempotencyKey) !== '') {
			return trim($request->idempotencyKey);
		}

		return 'conv_' . bin2hex(random_bytes(6));
	}

	private function extractTxHashFromReturnUrl(string $returnUrl): string
	{
		if ($returnUrl !== '' && preg_match('/\/_payments\/return\/([a-f0-9]{64})(?:[?#]|$)/i', $returnUrl, $m) === 1) {
			return strtolower($m[1]);
		}

		return '';
	}

	private function resolveCardUserKey(PaymentIntentRequest $request): string
	{
		$sourceMeta = is_array($request->metadata['_payment_source_meta'] ?? null) ? $request->metadata['_payment_source_meta'] : [];
		$direct = trim((string) (
			$request->metadata['card_user_key']
			?? $request->metadata['cardUserKey']
			?? $sourceMeta['card_user_key']
			?? $sourceMeta['cardUserKey']
			?? $request->cardData['card_user_key']
			?? $request->cardData['cardUserKey']
			?? ''
		));
		if ($direct !== '') {
			return $direct;
		}

		if ($request->paymentSourceId !== null && $request->paymentSourceId !== '' && ($request->contactId !== null || $request->userId > 0) && $this->wire() instanceof ProcessWire) {
			$payments = Payments::instance($this);
			if ($payments instanceof Payments) {
				$source = $payments->sources()->getOwnedSource($request->paymentSourceId, $request->contactId, $request->userId);
				if ($source instanceof PaymentSourceRecord && $source->driverKey === 'iyzico') {
					$fromMeta = trim((string) ($source->meta['card_user_key'] ?? $source->meta['cardUserKey'] ?? ''));
					if ($fromMeta !== '') {
						return $fromMeta;
					}
				}
			}
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $cardData
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	private function buildPaymentCardBlock(
		array $cardData,
		string $savedToken,
		string $cardUserKey,
		string $fallbackHolder,
	): array {
		if ($savedToken !== '') {
			$token = $savedToken;
			$userKey = $cardUserKey;
			if ($userKey === '' && str_contains($savedToken, ':')) {
				[$uKeyPart, $tokPart] = explode(':', $savedToken, 2);
				$userKey = trim($uKeyPart);
				$token = trim($tokPart);
			}

			$block = ['cardToken' => $token];
			if ($userKey !== '') {
				$block['cardUserKey'] = $userKey;
			}

			return $block;
		}

		$cardNumber = preg_replace('/\D/', '', (string) ($cardData['number'] ?? $cardData['card_number'] ?? $cardData['cardNumber'] ?? '')) ?? '';
		$expMonth = max(0, min(12, (int) ($cardData['exp_month'] ?? $cardData['expire_month'] ?? $cardData['expireMonth'] ?? 0)));
		$expYear = $this->normalizeExpiryYear((int) ($cardData['exp_year'] ?? $cardData['expire_year'] ?? $cardData['expireYear'] ?? 0));
		$cvc = trim((string) ($cardData['cvc'] ?? $cardData['cvv'] ?? $cardData['security_code'] ?? ''));
		$holder = trim((string) ($cardData['holder_name'] ?? $cardData['card_holder_name'] ?? $cardData['cardHolderName'] ?? $cardData['name'] ?? $fallbackHolder));

		if ($cardNumber === '' || $expMonth < 1 || $expYear < 2000 || $cvc === '') {
			throw new WireException('iyzico card payment requires card number, exp_month, exp_year, and cvc.');
		}

		$block = [
			'cardHolderName' => $holder !== '' ? $holder : 'Card Holder',
			'cardNumber' => $cardNumber,
			'expireMonth' => str_pad((string) $expMonth, 2, '0', STR_PAD_LEFT),
			'expireYear' => (string) $expYear,
			'cvc' => $cvc,
		];

		if (!empty($cardData['register_card']) || !empty($cardData['registerCard'])) {
			$block['registerCard'] = 1;
		}

		return $block;
	}

	/**
	 * @return array<string, string>
	 */
	private function buildBuyerBlock(PaymentIntentRequest $request): array
	{
		$metaBuyer = is_array($request->metadata['buyer'] ?? null) ? $request->metadata['buyer'] : [];
		$fullName = trim((string) ($metaBuyer['fullName'] ?? $request->customerName));
		[$firstName, $lastName] = $this->splitName($fullName);

		$email = trim((string) ($metaBuyer['email'] ?? $request->customerEmail));
		if ($email === '') {
			$email = 'customer@example.com';
		}

		$id = trim((string) ($metaBuyer['id'] ?? ($request->contactId ?? ($request->userId > 0 ? 'USR-' . $request->userId : 'BY-' . substr(hash('sha256', $email), 0, 10)))));

		$taxDigits = preg_replace('/\D/', '', $request->taxId) ?? '';
		$identityFromTaxId = (strlen($taxDigits) === 10 || strlen($taxDigits) === 11) ? $taxDigits : '';
		$billing = $request->billingAddress;
		$billingLine = trim((string) ($billing['line1'] ?? ''));
		$billingCity = trim((string) ($billing['city'] ?? ''));
		$billingCountry = trim((string) ($billing['country'] ?? ''));
		$billingPostal = trim((string) ($billing['postalCode'] ?? ''));

		return [
			'id' => $id,
			'name' => trim((string) ($metaBuyer['name'] ?? $firstName)) ?: 'Customer',
			'surname' => trim((string) ($metaBuyer['surname'] ?? $lastName)) ?: 'User',
			'gsmNumber' => trim((string) ($metaBuyer['gsmNumber'] ?? $request->metadata['phone'] ?? '+905555555555')),
			'email' => $email,
			'identityNumber' => trim((string) ($metaBuyer['identityNumber'] ?? ($identityFromTaxId !== '' ? $identityFromTaxId : ($request->metadata['identity_number'] ?? '11111111111')))),
			'registrationAddress' => trim((string) ($metaBuyer['registrationAddress'] ?? ($billingLine !== '' ? $billingLine : ($request->metadata['address'] ?? 'Address')))),
			'ip' => trim((string) ($metaBuyer['ip'] ?? $this->resolveClientIp())),
			'city' => trim((string) ($metaBuyer['city'] ?? ($billingCity !== '' ? $billingCity : ($request->metadata['city'] ?? 'Istanbul')))),
			'country' => trim((string) ($metaBuyer['country'] ?? ($billingCountry !== '' ? $billingCountry : ($request->metadata['country'] ?? 'Turkey')))),
			'zipCode' => trim((string) ($metaBuyer['zipCode'] ?? ($billingPostal !== '' ? $billingPostal : ($request->metadata['zip_code'] ?? '34000')))),
		];
	}

	/**
	 * @param array<string, string> $buyer
	 * @return array<string, string>
	 */
	private function buildAddressBlock(mixed $rawAddr, PaymentIntentRequest $request, array $buyer): array
	{
		$addr = is_array($rawAddr) ? $rawAddr : [];
		$fallbackContact = $request->companyName !== ''
			? trim($request->companyName)
			: ($request->customerName !== '' ? $request->customerName : $buyer['name'] . ' ' . $buyer['surname']);
		$contactName = trim((string) ($addr['contactName'] ?? $fallbackContact));

		return [
			'contactName' => $contactName !== '' ? $contactName : 'Customer User',
			'city' => trim((string) ($addr['city'] ?? $buyer['city'])),
			'country' => trim((string) ($addr['country'] ?? $buyer['country'])),
			'address' => trim((string) ($addr['address'] ?? $buyer['registrationAddress'])),
			'zipCode' => trim((string) ($addr['zipCode'] ?? $buyer['zipCode'])),
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function buildSubscriptionCustomer(array $payload): array
	{
		$metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
		$rawCustomer = is_array($payload['customer'] ?? null)
			? $payload['customer']
			: (is_array($metadata['customer'] ?? null) ? $metadata['customer'] : []);
		$fullName = trim((string) ($rawCustomer['fullName'] ?? $payload['customer_name'] ?? $metadata['customer_name'] ?? 'Subscriber User'));
		[$firstName, $lastName] = $this->splitName($fullName);

		$email = trim((string) ($rawCustomer['email'] ?? $payload['customer_email'] ?? $metadata['customer_email'] ?? 'subscriber@example.com'));
		$city = trim((string) ($rawCustomer['city'] ?? $payload['city'] ?? $metadata['city'] ?? 'Istanbul'));
		$country = trim((string) ($rawCustomer['country'] ?? $payload['country'] ?? $metadata['country'] ?? 'Turkey'));
		$address = trim((string) ($rawCustomer['address'] ?? $payload['address'] ?? $metadata['address'] ?? 'Address'));
		$zipCode = trim((string) ($rawCustomer['zipCode'] ?? $payload['zip_code'] ?? $metadata['zip_code'] ?? '34000'));
		$contactName = trim((string) ($rawCustomer['name'] ?? $firstName)) . ' ' . trim((string) ($rawCustomer['surname'] ?? $lastName));

		$billing = is_array($rawCustomer['billingAddress'] ?? null) ? $rawCustomer['billingAddress'] : [
			'contactName' => trim($contactName) !== '' ? trim($contactName) : 'Subscriber User',
			'city' => $city,
			'country' => $country,
			'address' => $address,
			'zipCode' => $zipCode,
		];
		$shipping = is_array($rawCustomer['shippingAddress'] ?? null) ? $rawCustomer['shippingAddress'] : $billing;

		return [
			'name' => trim((string) ($rawCustomer['name'] ?? $firstName)) ?: 'Subscriber',
			'surname' => trim((string) ($rawCustomer['surname'] ?? $lastName)) ?: 'User',
			'identityNumber' => trim((string) ($rawCustomer['identityNumber'] ?? $payload['identity_number'] ?? $metadata['identity_number'] ?? '11111111111')),
			'email' => $email,
			'gsmNumber' => trim((string) ($rawCustomer['gsmNumber'] ?? $payload['gsm_number'] ?? $metadata['gsm_number'] ?? $metadata['phone'] ?? '+905555555555')),
			'billingAddress' => $billing,
			'shippingAddress' => $shipping,
		];
	}

	private function normalizeAbsoluteUrl(string $url): string
	{
		$trimmed = trim($url);
		if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
			return '';
		}
		if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\')) {
			return '';
		}
		if (str_starts_with($trimmed, '/')) {
			$root = $this->wire() instanceof ProcessWire
				? rtrim((string) $this->wire()->config->urls->httpRoot, '/')
				: '';
			if ($root === '' || preg_match('#^https?://#i', $root) !== 1) {
				$host = $this->wire() instanceof ProcessWire
					? trim((string) $this->wire()->config->httpHost)
					: '';
				$root = 'https://' . ($host !== '' ? $host : 'localhost');
			}
			$trimmed = $root . $trimmed;
		}

		$parts = parse_url($trimmed);
		$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
		if (
			!is_array($parts)
			|| !in_array($scheme, ['https', 'http'], true)
			|| trim((string) ($parts['host'] ?? '')) === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| filter_var($trimmed, FILTER_VALIDATE_URL) === false
		) {
			return '';
		}

		return $trimmed;
	}

	/**
	 * Hydrate refundable itemTransactions from iyzico `/payment/detail` or Checkout Form detail
	 * when the local transaction settled via webhook without item breakdown.
	 *
	 * @return array{0: list<array{paymentTransactionId: string, paid_minor: ?int}>, 1: string}
	 */
	private function hydrateRefundableItemsFromGateway(
		TransactionRecord $paidTx,
		Money $refundAmount,
		IyzicoHttpClient $client,
		string $baseUrl,
		string $apiKey,
		string $secretKey,
		string $locale,
	): array {
		$checkoutToken = '';
		foreach (['checkout_reference', 'checkout_token'] as $refKey) {
			$cand = trim((string) ($paidTx->responseData[$refKey] ?? ''));
			if ($cand !== '' && $cand !== '[REDACTED]') {
				$checkoutToken = $cand;
				break;
			}
		}
		$paymentId = trim((string) ($paidTx->responseData['paymentId'] ?? ''));
		if ($paymentId === '' && $paidTx->externalReference !== '' && $paidTx->externalReference !== $checkoutToken) {
			$paymentId = trim($paidTx->externalReference);
		}
		$conversationId = trim((string) ($paidTx->responseData['conversationId'] ?? ($paidTx->hash !== '' ? $paidTx->hash : '')));

		if ($paymentId !== '' || $conversationId !== '') {
			$detailPayload = ['locale' => $locale];
			if ($paymentId !== '') {
				$detailPayload['paymentId'] = $paymentId;
			}
			if ($conversationId !== '') {
				$detailPayload['conversationId'] = $conversationId;
				$detailPayload['paymentConversationId'] = $conversationId;
			}
			try {
				$resp = $client->request('POST', $baseUrl, '/payment/detail', $detailPayload, $apiKey, $secretKey);
				if (strtolower(trim((string) ($resp['status'] ?? ''))) === 'success') {
					$items = $this->extractRefundableItems($resp, $refundAmount->currency, $refundAmount->minorUnits);
					$resolvedPaymentId = trim((string) ($resp['paymentId'] ?? $paymentId));
					if ($items !== []) {
						return [$items, $resolvedPaymentId];
					}
				}
			} catch (\Throwable) {
				// Fall through to Checkout Form detail lookup if available.
			}
		}

		$mode = strtolower(trim((string) ($paidTx->responseData['mode'] ?? '')));
		$cfToken = $checkoutToken !== '' ? $checkoutToken : ($mode === 'checkout_form' ? trim($paidTx->externalReference) : '');
		if ($cfToken !== '') {
			try {
				$resp = $client->request('POST', $baseUrl, '/payment/iyzipos/checkoutform/auth/ecom/detail', [
					'locale' => $locale,
					'conversationId' => $conversationId !== '' ? $conversationId : $paidTx->id,
					'token' => $cfToken,
				], $apiKey, $secretKey);
				if (strtolower(trim((string) ($resp['status'] ?? ''))) === 'success') {
					$items = $this->extractRefundableItems($resp, $refundAmount->currency, $refundAmount->minorUnits);
					$resolvedPaymentId = trim((string) ($resp['paymentId'] ?? $paymentId));
					if ($items !== []) {
						return [$items, $resolvedPaymentId];
					}
				}
			} catch (\Throwable) {
			}
		}

		return [[], $paymentId];
	}

	/**
	 * Subtract amounts already refunded per `paymentTransactionId` from prior child Refund rows.
	 *
	 * @param list<array{paymentTransactionId: string, paid_minor: ?int}> $items
	 * @return list<array{paymentTransactionId: string, paid_minor: ?int}>
	 */
	private function subtractPreviouslyRefundedItems(
		TransactionRecord $paidTx,
		array $items,
		Money $refundAmount,
	): array {
		if ($paidTx->id === '' || !($this->wire() instanceof ProcessWire)) {
			return $items;
		}
		$payments = Payments::instance($this);
		if (!$payments instanceof Payments) {
			return $items;
		}

		$children = $payments->tables()->findChildTransactions($paidTx->id);
		if ($children === []) {
			return $items;
		}

		$refundedByItem = [];
		foreach ($children as $child) {
			if ($child->type !== TransactionType::Refund || $child->status !== TransactionStatus::Success) {
				continue;
			}
			$childRefunds = is_array($child->responseData['refunds'] ?? null) ? $child->responseData['refunds'] : [];
			foreach ($childRefunds as $row) {
				if (!is_array($row)) {
					continue;
				}
				$ptxId = trim((string) ($row['paymentTransactionId'] ?? ''));
				$rawPrice = $row['price'] ?? null;
				if ($ptxId === '' || (!is_string($rawPrice) && !is_int($rawPrice) && !is_float($rawPrice))) {
					continue;
				}
				try {
					$minor = $this->moneyFromApiScalar($rawPrice, $refundAmount->currency, $refundAmount->minorUnits)->amountMinor;
					$refundedByItem[$ptxId] = ($refundedByItem[$ptxId] ?? 0) + max(0, $minor);
				} catch (\InvalidArgumentException|\OverflowException) {
				}
			}
		}

		if ($refundedByItem === []) {
			return $items;
		}

		$adjusted = [];
		foreach ($items as $item) {
			$ptxId = $item['paymentTransactionId'];
			$already = $refundedByItem[$ptxId] ?? 0;
			if ($item['paid_minor'] === null) {
				$adjusted[] = $item;
				continue;
			}
			$remaining = max(0, $item['paid_minor'] - $already);
			if ($remaining > 0) {
				$adjusted[] = [
					'paymentTransactionId' => $ptxId,
					'paid_minor' => $remaining,
				];
			}
		}

		return $adjusted;
	}

	/**
	 * @return list<int>
	 */
	private function resolveEnabledInstallments(PaymentIntentRequest $request): array
	{
		$raw = $request->metadata['enabled_installments'] ?? null;
		if (is_array($raw) && $raw !== []) {
			$out = [];
			foreach ($raw as $val) {
				$n = (int) $val;
				if ($n >= 1 && $n <= 12) {
					$out[] = $n;
				}
			}
			if ($out !== []) {
				return array_values(array_unique($out));
			}
		}

		if ($request->installments !== null && $request->installments >= 1) {
			return [min(12, $request->installments)];
		}

		return [1, 2, 3, 6, 9, 12];
	}

	/**
	 * @param array<string, mixed> $response
	 * @return list<array{paymentTransactionId: string, itemId: string, price: mixed, paidPrice: mixed}>
	 */
	private function normalizeItemTransactions(array $response): array
	{
		$rawList = $response['itemTransactions']
			?? $response['paymentTransactions']
			?? $response['basketItems']
			?? [];

		if (!is_array($rawList)) {
			return [];
		}

		$normalized = [];
		foreach ($rawList as $item) {
			if (!is_array($item)) {
				continue;
			}
			$txId = trim((string) ($item['paymentTransactionId'] ?? ''));
			if ($txId === '') {
				continue;
			}
			$normalized[] = [
				'paymentTransactionId' => $txId,
				'itemId' => trim((string) ($item['itemId'] ?? $item['id'] ?? '')),
				'price' => $item['price'] ?? null,
				'paidPrice' => $item['paidPrice'] ?? ($item['price'] ?? null),
			];
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $responseData
	 * @return list<array{paymentTransactionId: string, paid_minor: ?int}>
	 */
	private function extractRefundableItems(array $responseData, string $currency, int $minorUnits): array
	{
		$items = [];
		$candidates = $responseData['itemTransactions']
			?? $responseData['paymentTransactions']
			?? $responseData['basketItems']
			?? [];

		if (is_array($candidates)) {
			foreach ($candidates as $row) {
				if (!is_array($row)) {
					continue;
				}
				$txId = trim((string) ($row['paymentTransactionId'] ?? ''));
				if ($txId === '') {
					continue;
				}
				$paidMinor = null;
				$rawPaid = $row['paidPrice'] ?? $row['price'] ?? null;
				if ((is_string($rawPaid) && trim($rawPaid) !== '') || is_int($rawPaid) || is_float($rawPaid)) {
					try {
						$paidMinor = $this->moneyFromApiScalar($rawPaid, $currency, $minorUnits)->amountMinor;
					} catch (\InvalidArgumentException|\OverflowException) {
						$paidMinor = null;
					}
				}
				$items[] = [
					'paymentTransactionId' => $txId,
					'paid_minor' => $paidMinor,
				];
			}
		}

		if ($items === []) {
			$singleId = trim((string) ($responseData['primaryPaymentTransactionId'] ?? $responseData['paymentTransactionId'] ?? ''));
			if ($singleId !== '') {
				$items[] = [
					'paymentTransactionId' => $singleId,
					'paid_minor' => null,
				];
			}
		}

		return $items;
	}

	/**
	 * @param list<array{paymentTransactionId: string, paid_minor: ?int}> $items
	 * @return list<array{paymentTransactionId: string, amount_minor: int}>
	 * @throws WireException
	 */
	private function allocateRefundAcrossItems(array $items, Money $refundAmount): array
	{
		if (count($items) === 1) {
			if ($items[0]['paid_minor'] !== null && $items[0]['paid_minor'] < $refundAmount->amountMinor) {
				throw new WireException('Refund amount exceeds available iyzico itemTransaction paid amount.');
			}

			return [[
				'paymentTransactionId' => $items[0]['paymentTransactionId'],
				'amount_minor' => $refundAmount->amountMinor,
			]];
		}
		if ($items[0]['paid_minor'] === null || $items[0]['paid_minor'] >= $refundAmount->amountMinor) {
			return [[
				'paymentTransactionId' => $items[0]['paymentTransactionId'],
				'amount_minor' => $refundAmount->amountMinor,
			]];
		}

		$remaining = $refundAmount->amountMinor;
		$plan = [];
		foreach ($items as $item) {
			if ($remaining <= 0) {
				break;
			}
			$cap = $item['paid_minor'] ?? $remaining;
			if ($cap <= 0) {
				continue;
			}
			$take = min($remaining, $cap);
			$plan[] = [
				'paymentTransactionId' => $item['paymentTransactionId'],
				'amount_minor' => $take,
			];
			$remaining -= $take;
		}

		if ($remaining > 0) {
			throw new WireException('Refund amount exceeds sum of available iyzico itemTransactions.');
		}

		return $plan;
	}

	private function decodeThreeDsHtml(string $raw): string
	{
		$trimmed = trim($raw);
		if ($trimmed === '' || str_starts_with($trimmed, '<')) {
			return $trimmed;
		}

		$decoded = base64_decode($trimmed, true);
		if (is_string($decoded) && $decoded !== '' && (str_contains($decoded, '<') || str_contains(strtolower($decoded), 'html'))) {
			return $decoded;
		}

		return $trimmed;
	}

	private function moneyFromApiScalar(string|int|float $value, string $currency, int $minorUnits): Money
	{
		$fixed = DecimalMath::toFixed($value, $minorUnits, RoundingMode::HalfUp);

		return Money::fromMajor($fixed, $currency, $minorUnits);
	}

	private function normalizeCardBrand(string $rawAssociation): string
	{
		$upper = strtoupper(trim($rawAssociation));

		return match ($upper) {
			'MASTER_CARD', 'MASTERCARD' => 'mastercard',
			'VISA' => 'visa',
			'AMERICAN_EXPRESS', 'AMEX' => 'amex',
			'TROY' => 'troy',
			default => strtolower($upper),
		};
	}

	private function normalizeExpiryYear(int $year): int
	{
		if ($year <= 0) {
			return 0;
		}

		return $year < 100 ? (2000 + $year) : $year;
	}

	private function mapIyzicoSubscriptionStatus(string $raw): string
	{
		return match (strtoupper(trim($raw))) {
			'ACTIVE' => 'active',
			'PENDING' => 'incomplete',
			'UNPAID' => 'past_due',
			'CANCELED', 'CANCELLED' => 'canceled',
			'EXPIRED' => 'expired',
			'UPGRADED' => 'active',
			default => 'active',
		};
	}

	private function normalizeTimestamp(mixed $raw): ?string
	{
		if ($raw === null || $raw === '') {
			return null;
		}
		if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
			$num = (int) $raw;
			if ($num <= 0) {
				return null;
			}
			$seconds = $num > 1_000_000_000_000 ? intdiv($num, 1000) : $num;

			return gmdate('Y-m-d H:i:s', $seconds);
		}
		if (is_string($raw)) {
			try {
				$dt = new \DateTimeImmutable(trim($raw), new \DateTimeZone('UTC'));

				return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
			} catch (\Throwable) {
				return null;
			}
		}

		return null;
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private function splitName(string $fullName): array
	{
		$clean = trim(preg_replace('/\s+/', ' ', $fullName) ?? '');
		if ($clean === '') {
			return ['Customer', 'User'];
		}
		$parts = explode(' ', $clean);
		if (count($parts) === 1) {
			return [$parts[0], $parts[0]];
		}
		$last = array_pop($parts);
		$first = implode(' ', $parts);

		return [$first !== '' ? $first : 'Customer', $last !== '' ? $last : 'User'];
	}

	private function resolveClientIp(): string
	{
		$raw = $this->wire() instanceof ProcessWire
			? trim((string) $this->wire()->session->getIP())
			: '';

		return filter_var($raw, FILTER_VALIDATE_IP) !== false ? $raw : '127.0.0.1';
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private static function resolveFraudStatus(array $response): ?int
	{
		if (isset($response['fraudStatus']) && is_numeric($response['fraudStatus'])) {
			return (int) $response['fraudStatus'];
		}

		return null;
	}

	private static function sanitizePaymentPageUrl(mixed $raw): string
	{
		$clean = is_scalar($raw) ? trim((string) $raw) : '';
		if (
			$clean === ''
			|| preg_match('/[\x00-\x1F\x7F]/', $clean) === 1
			|| !str_starts_with(strtolower($clean), 'https://')
			|| filter_var($clean, FILTER_VALIDATE_URL) === false
		) {
			return '';
		}
		$parts = parse_url($clean);
		if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
			return '';
		}
		$host = strtolower(trim((string) ($parts['host'] ?? '')));
		$isValidHost = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1;
		$isIyzicoHost = $isValidHost && (
			$host === 'iyzipay.com'
			|| str_ends_with($host, '.iyzipay.com')
			|| $host === 'iyzico.com'
			|| str_ends_with($host, '.iyzico.com')
		);
		if (!$isIyzicoHost) {
			return '';
		}

		return $clean;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function scalarFromArray(array $data, string ...$keys): string
	{
		foreach ($keys as $key) {
			if (array_key_exists($key, $data) && is_scalar($data[$key])) {
				return (string) $data[$key];
			}
		}

		return '';
	}
}
