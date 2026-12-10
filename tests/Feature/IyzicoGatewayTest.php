<?php // __(file-not-translatable)

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use ProcessWire\WireException;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Contract\HttpTransportInterface;
use Totoglu\Payments\Domain\HttpResponse;
use Totoglu\Payments\Domain\PaymentIntentRequest;
use Totoglu\Payments\Domain\TransactionRecord;
use Totoglu\Payments\Domain\TransactionStatus;
use Totoglu\Payments\Domain\TransactionType;
use Totoglu\Payments\Domain\WebhookStatus;
use Totoglu\PaymentsIyzico\IyzicoAuthSigner;
use Totoglu\PaymentsIyzico\IyzicoGateway;
use function ProcessWire\bootPaymentsIyzicoForTesting;

/**
 * Deterministic recording fake HTTP transport for offline PaymentsIyzico testing.
 */
final class FakeIyzicoTransport implements HttpTransportInterface
{
	/** @var list<array{method: string, url: string, headers: array<string, string>, body: string, json: array<string, mixed>}> */
	public array $recorded = [];

	/** @var list<HttpResponse> */
	private array $queue = [];

	/** @var ?\Closure(string, string, array<string, string>, array<string, mixed>): HttpResponse */
	private ?\Closure $responder = null;

	public function queueJson(array $payload, int $statusCode = 200): void
	{
		$this->queue[] = new HttpResponse(
			statusCode: $statusCode,
			headers: ['content-type' => 'application/json'],
			body: (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
		);
	}

	/**
	 * @param \Closure(string, string, array<string, string>, array<string, mixed>): HttpResponse $responder
	 */
	public function setResponder(\Closure $responder): void
	{
		$this->responder = $responder;
	}

	/**
	 * @param array<string, string> $headers
	 */
	public function request(
		string $method,
		string $url,
		array $headers = [],
		string $body = '',
		int $timeoutSeconds = 15,
	): HttpResponse {
		unset($timeoutSeconds);
		$decoded = $body !== '' ? json_decode($body, true) : [];
		$this->recorded[] = [
			'method' => $method,
			'url' => $url,
			'headers' => $headers,
			'body' => $body,
			'json' => is_array($decoded) ? $decoded : [],
		];

		if ($this->responder !== null) {
			return ($this->responder)($method, $url, $headers, is_array($decoded) ? $decoded : []);
		}

		if ($this->queue !== []) {
			return array_shift($this->queue);
		}

		return new HttpResponse(500, [], '{"status":"failure","errorMessage":"No queued fake response"}');
	}
}

describe('PaymentsIyzico gateway driver', function (): void {
	it('registers lazily into Payments, processes direct card purchase, partial refund, and void over Payments ledger', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];

		expect($payments->drivers()->hasDriver('iyzico'))->toBeTrue();
		$driver = $payments->drivers()->getDriver('iyzico');
		expect($driver)->toBeInstanceOf(IyzicoGateway::class);
		expect($driver->driverKey())->toBe('iyzico');
		expect($driver->capabilities()->supportsInstallments)->toBeTrue();
		expect($driver->capabilities()->supportsSavedSources)->toBeTrue();
		expect($driver->capabilities()->supportsSubscriptions)->toBeTrue();
		expect($driver->capabilities()->supportsPartialRefund)->toBeTrue();
		expect($driver->capabilities()->supportsPartialCapture)->toBeFalse();

		$schemaByName = [];
		foreach ($driver->configSchema() as $field) {
			$schemaByName[(string) ($field['name'] ?? '')] = $field;
		}
		expect($schemaByName['api_key']['isSecret'] ?? false)->toBeTrue();
		expect($schemaByName['secret_key']['secretMasked'] ?? false)->toBeTrue();
		expect($schemaByName['sandbox_base_url']['default'] ?? '')->toBe('https://sandbox-api.iyzipay.com');
		expect($schemaByName['live_base_url']['default'] ?? '')->toBe('https://api.iyzipay.com');
		expect($schemaByName['default_locale']['default'] ?? '')->toBe('tr');

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => 'iyzico-test-' . bin2hex(random_bytes(3)),
			'title' => 'iyzico Sandbox',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key-test',
				'secret_key' => 'sandbox-secret-key-test',
			],
			'settings' => [
				'sandbox_base_url' => 'https://sandbox-api.iyzipay.com',
				'live_base_url' => 'https://api.iyzipay.com',
				'default_locale' => 'tr',
			],
		]);
		$handle = (string) $gwEntry->getUnformatted('handle');

		try {
			// 1. Direct non-3DS purchase with discounted cart basket parity
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_pay_1001',
				'conversationId' => 'ORD-IYZ-1',
				'fraudStatus' => 1,
				'installment' => 1,
				'itemTransactions' => [
					['itemId' => 'SKU-A', 'paymentTransactionId' => 'ptx_1001_a', 'price' => '60.00', 'paidPrice' => '60.00'],
					['itemId' => 'SKU-B', 'paymentTransactionId' => 'ptx_1001_b', 'price' => '40.00', 'paidPrice' => '40.00'],
				],
			]);

			$tx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(10000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-1001',
				payableReference: 'ORD-IYZ-1',
				customerName: 'Ada Lovelace',
				customerEmail: 'ada@example.com',
				cardData: [
					'number' => '5528790000000008',
					'exp_month' => '12',
					'exp_year' => '2030',
					'cvc' => '123',
				],
				metadata: [
					'conversation_id' => 'ORD-IYZ-1',
					'basket_items' => [
						['id' => 'SKU-A', 'name' => 'Item A', 'price_minor' => 7000],
						['id' => 'SKU-B', 'name' => 'Item B', 'price_minor' => 5000],
						['id' => 'COUPON', 'name' => 'Discount', 'price_minor' => -2000],
					],
				],
			));

			expect($tx->status)->toBe(TransactionStatus::Success);
			expect($tx->externalReference)->toBe('iyz_pay_1001');
			expect($tx->responseData['primaryPaymentTransactionId'] ?? '')->toBe('ptx_1001_a');
			expect($fake->recorded[0]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/auth');
			expect($fake->recorded[0]['headers']['Authorization'] ?? '')->toStartWith('IYZWSv2 ');
			expect($fake->recorded[0]['json']['paidPrice'])->toBe('100.00');
			expect($fake->recorded[0]['json']['price'])->toBe('100.00');

			// 2. Partial refund spanning two itemTransactions (60.00 + 20.00 = 80.00 TRY)
			$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_pay_1001', 'paymentTransactionId' => 'ptx_1001_a', 'hostReference' => 'ref_a']);
			$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_pay_1001', 'paymentTransactionId' => 'ptx_1001_b', 'hostReference' => 'ref_b']);

			$refundTx = $payments->refund($tx, Money::fromMinor(8000, 'TRY'), 'Partial item return');
			expect($refundTx->type)->toBe(TransactionType::Refund);
			expect($refundTx->status)->toBe(TransactionStatus::Success);
			expect($refundTx->amount->amountMinor)->toBe(8000);
			expect($fake->recorded[1]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/refund');
			expect($fake->recorded[1]['json']['paymentTransactionId'])->toBe('ptx_1001_a');
			expect($fake->recorded[1]['json']['price'])->toBe('60.00');
			expect($fake->recorded[2]['json']['paymentTransactionId'])->toBe('ptx_1001_b');
			expect($fake->recorded[2]['json']['price'])->toBe('20.00');

			// 3. Void on authorization
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_auth_2001',
				'itemTransactions' => [['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_2001']],
			]);
			$authTx = $payments->authorize(new PaymentIntentRequest(
				amount: Money::fromMinor(5000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-2001',
				cardData: ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
			));

			$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_auth_2001', 'cancelHostReference' => 'void_ref_1']);
			$voidTx = $payments->void($authTx);
			expect($voidTx->type)->toBe(TransactionType::Void);
			expect($voidTx->status)->toBe(TransactionStatus::Success);
			expect($fake->recorded[4]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/cancel');
			expect($fake->recorded[4]['json']['paymentId'])->toBe('iyz_auth_2001');

			// 4. Bank decline (`status: failure`) records TransactionStatus::Failed
			$fake->queueJson([
				'status' => 'failure',
				'errorCode' => '5000',
				'errorMessage' => 'Insufficient funds.',
			]);
			$declinedTx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(2500, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-dec-1',
				cardData: ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
			));
			expect($declinedTx->status)->toBe(TransactionStatus::Failed);
			expect($declinedTx->message)->toContain('Insufficient funds.');
		} finally {
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('handles 3DS initialize/completeReturn, Hosted Checkout Form, and pre-settlement capture', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => 'iyzico-3ds-' . bin2hex(random_bytes(3)),
			'title' => 'iyzico 3DS & Checkout Form',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key-3ds',
				'secret_key' => 'sandbox-secret-key-3ds',
			],
		]);
		$handle = (string) $gwEntry->getUnformatted('handle');

		try {
			// A. 3DS initialize -> Redirect -> completeReturn
			$raw3dsHtml = '<!doctype html><html><body><form id="acs"></form></body></html>';
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_3ds_3001',
				'threeDSHtmlContent' => base64_encode($raw3dsHtml),
			]);

			$tx3ds = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(15000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-3ds-1',
				cardData: ['number' => '5528790000000008', 'exp_month' => '10', 'exp_year' => '29', 'cvc' => '321'],
				metadata: ['require_3ds' => true],
			));

			expect($tx3ds->status)->toBe(TransactionStatus::Redirect);
			expect($tx3ds->externalReference)->toBe('iyz_3ds_3001');
			expect($tx3ds->responseData['threeDSHtmlContent'] ?? '')->toBe($raw3dsHtml);

			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_3ds_3001',
				'currency' => 'TRY',
				'paidPrice' => 150.00,
				'itemTransactions' => [
					['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_3ds_1', 'price' => 150.00, 'paidPrice' => 150.00],
				],
			]);
			$completed3ds = $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_3ds_3001',
			]);
			expect($completed3ds->status)->toBe(TransactionStatus::Success);
			expect($completed3ds->responseData['primaryPaymentTransactionId'] ?? '')->toBe('ptx_3ds_1');
			expect($fake->recorded[1]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/3dsecure/auth');

			// B. Hosted Checkout Form initialize -> Redirect -> completeReturn
			$fake->queueJson([
				'status' => 'success',
				'token' => 'cf_tok_4001',
				'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/checkoutform/v2/auth?token=cf_tok_4001',
				'checkoutFormContent' => '<div id="iyzipay-checkout-form"></div>',
			]);
			$txCf = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(25000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-cf-1',
			));
			expect($txCf->status)->toBe(TransactionStatus::Redirect);
			expect($txCf->redirectUrl())->toBe('https://sandbox-api.iyzipay.com/checkoutform/v2/auth?token=cf_tok_4001');
			expect($fake->recorded[2]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/iyzipos/checkoutform/initialize/auth/ecom');

			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_cf_pay_4001',
				'currency' => 'TRY',
				'paidPrice' => 250.00,
				'itemTransactions' => [
					['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_cf_1', 'price' => 250.00, 'paidPrice' => 250.00],
				],
			]);
			$completedCf = $payments->service()->completeReturn($txCf->hash, ['token' => 'cf_tok_4001']);
			expect($completedCf->status)->toBe(TransactionStatus::Success);
			expect($completedCf->externalReference)->toBe('iyz_cf_pay_4001');
			expect($completedCf->responseData['primaryPaymentTransactionId'] ?? '')->toBe('ptx_cf_1');
			expect($fake->recorded[3]['url'])->toBe('https://sandbox-api.iyzipay.com/payment/iyzipos/checkoutform/auth/ecom/detail');

			// C. Pre-settlement 3DS capture() completes 3DS auth; failed mdStatus fails cleanly; partial capture throws WireException
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_3ds_cap_5001',
				'threeDSHtmlContent' => base64_encode('<html><body>3DS</body></html>'),
			]);
			$pending3dsTx = $payments->authorize(new PaymentIntentRequest(
				amount: Money::fromMinor(12000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-3ds-cap-1',
				cardData: ['number' => '5528790000000008', 'exp_month' => '10', 'exp_year' => '29', 'cvc' => '321'],
				metadata: ['require_3ds' => true],
			));
			expect($pending3dsTx->status)->toBe(TransactionStatus::Redirect);

			$standaloneFake = new FakeIyzicoTransport();
			$standaloneGateway = new IyzicoGateway($standaloneFake);
			$standaloneFake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_3ds_cap_5001',
				'currency' => 'TRY',
				'paidPrice' => 120.00,
				'itemTransactions' => [['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_3ds_cap_1']],
			]);
			$gwCfg = $payments->gateways()->getGateway($handle, true)?->toDriverConfig() ?? [];
			$capOutcome = $standaloneGateway->capture($pending3dsTx, Money::fromMinor(12000, 'TRY'), $gwCfg);
			expect($capOutcome->status)->toBe(TransactionStatus::Success);
			expect($capOutcome->rawResponse['primaryPaymentTransactionId'] ?? '')->toBe('ptx_3ds_cap_1');

			// Failed 3DS callback (mdStatus = 0) marks failed without hitting /payment/3dsecure/auth
			$failed3ds = $payments->service()->completeReturn($pending3dsTx->hash, [
				'status' => 'failure',
				'mdStatus' => '0',
				'paymentId' => 'iyz_3ds_cap_5001',
			]);
			expect($failed3ds->status)->toBe(TransactionStatus::Failed);

			expect(fn () => $payments->capture($completed3ds, Money::fromMinor(1000, 'TRY')))
				->toThrow(WireException::class);
		} finally {
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('queries BIN installments, manages saved card sources, subscriptions, and verifies webhooks', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$secret = 'sandbox-secret-key-full';
		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => 'iyzico-full-' . bin2hex(random_bytes(3)),
			'title' => 'iyzico Full Capabilities',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key-full',
				'secret_key' => $secret,
			],
		]);
		$handle = (string) $gwEntry->getUnformatted('handle');
		$driver = $payments->drivers()->getDriver('iyzico');
		assert($driver instanceof IyzicoGateway);
		$driverCfg = $payments->gateways()->getGateway($handle, true)?->toDriverConfig() ?? [];

		try {
			// 1. BIN installment query
			$fake->queueJson([
				'status' => 'success',
				'installmentDetails' => [[
					'binNumber' => '543081',
					'cardAssociation' => 'MASTER_CARD',
					'cardFamily' => 'Bonus',
					'bankName' => 'Garanti BBVA',
					'installmentPrices' => [
						['installmentNumber' => 1, 'installmentPrice' => 100.00, 'totalPrice' => 100.00],
						['installmentNumber' => 3, 'installmentPrice' => 35.08, 'totalPrice' => 105.25],
					],
				]],
			]);
			$installments = $payments->installments($handle, '543081991234', Money::fromMinor(10000, 'TRY'));
			expect(count($installments))->toBe(2);
			expect($installments[0]->interestRate)->toBe('0.00');
			expect($installments[1]->installmentCount)->toBe(3);
			expect($installments[1]->totalAmount->amountMinor)->toBe(10525);
			expect($installments[1]->installmentAmount->amountMinor)->toBe(3508);
			expect($installments[1]->bankName)->toBe('Garanti BBVA');
			expect($installments[1]->cardFamily)->toBe('Bonus');
			expect($installments[1]->cardBrand)->toBe('mastercard');
			expect($installments[1]->interestRate)->toBe('5.25');
			expect($fake->recorded[0]['json']['binNumber'])->toBe('543081');

			// 2. Saved sources: create -> pay with saved source -> delete
			$fake->queueJson([
				'status' => 'success',
				'cardUserKey' => 'cuk_999',
				'cardToken' => 'ctok_888',
				'cardAlias' => 'Work Card',
				'binNumber' => '552879',
				'lastFourDigits' => '0008',
				'cardAssociation' => 'MASTER_CARD',
				'cardFamily' => 'Paraf',
				'cardBankName' => 'Halk Bankası',
			]);
			$savedSrc = $payments->sources()->saveSource(
				gatewayHandle: $handle,
				sourcePayload: [
					'card_number' => '5528790000000008',
					'exp_month' => 12,
					'exp_year' => 2030,
					'card_holder_name' => 'Ada Lovelace',
					'email' => 'ada@example.com',
					'label' => 'Work Card',
				],
				contactId: null,
				userId: 41,
				setDefault: true,
			);
			expect($savedSrc->token)->toBe('ctok_888');
			expect($savedSrc->meta['card_user_key'] ?? '')->toBe('cuk_999');

			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_saved_pay_1',
				'itemTransactions' => [['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_saved_1']],
			]);
			$savedTx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(4500, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-saved-1',
				userId: 41,
				paymentSourceId: $savedSrc->id,
			));
			expect($savedTx->status)->toBe(TransactionStatus::Success);
			expect($fake->recorded[2]['json']['paymentCard']['cardToken'] ?? '')->toBe('ctok_888');
			expect($fake->recorded[2]['json']['paymentCard']['cardUserKey'] ?? '')->toBe('cuk_999');

			$fake->queueJson(['status' => 'success']);
			expect($payments->sources()->deleteSource($savedSrc->id, null, 41))->toBeTrue();
			expect($fake->recorded[3]['method'])->toBe('DELETE');
			expect($fake->recorded[3]['url'])->toBe('https://sandbox-api.iyzipay.com/cardstorage/card');

			$setupIntent = $driver->createSetupIntent(['email' => 'ada@example.com', 'user_id' => 41], $driverCfg);
			expect($setupIntent['mode'] ?? '')->toBe('cardstorage');

			// 3. Subscriptions v2 lifecycle (direct + checkoutform + activate + details)
			$fake->queueJson([
				'status' => 'success',
				'data' => [
					'referenceCode' => 'sub_iyz_5001',
					'customerReferenceCode' => 'cust_iyz_5001',
					'pricingPlanReferenceCode' => 'plan_basic',
					'subscriptionStatus' => 'ACTIVE',
					'startDate' => 1718000000000,
					'endDate' => 1720678400000,
				],
			]);
			$sub = $driver->createSubscription([
				'plan_ref' => 'plan_basic',
				'customer_name' => 'Ada Lovelace',
				'customer_email' => 'ada@example.com',
				'card_data' => ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
			], $driverCfg);
			expect($sub['subscriptionId'])->toBe('sub_iyz_5001');
			expect($sub['status'])->toBe('active');

			$fake->queueJson([
				'status' => 'success',
				'token' => 'sub_cf_tok_1',
				'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/subscription/cf?token=sub_cf_tok_1',
			]);
			$subCf = $driver->createSubscription([
				'plan_ref' => 'plan_basic',
				'checkout_mode' => 'checkout_form',
				'callback_url' => 'https://example.com/sub-callback',
				'customer_name' => 'Ada Lovelace',
				'customer_email' => 'ada@example.com',
			], $driverCfg);
			expect($subCf['checkoutToken'])->toBe('sub_cf_tok_1');
			expect($subCf['paymentPageUrl'])->toBe('https://sandbox-api.iyzipay.com/subscription/cf?token=sub_cf_tok_1');

			$fake->queueJson(['status' => 'success']);
			$upgraded = $driver->switchPlan('sub_iyz_5001', 'plan_pro', $driverCfg);
			expect($upgraded['planRef'])->toBe('plan_pro');

			$fake->queueJson([
				'status' => 'success',
				'data' => [
					'referenceCode' => 'sub_iyz_5001',
					'customerReferenceCode' => 'cust_iyz_5001',
					'pricingPlanReferenceCode' => 'plan_pro',
					'subscriptionStatus' => 'ACTIVE',
				],
			]);
			$subDetails = $driver->getSubscriptionDetails('sub_iyz_5001', $driverCfg);
			expect($subDetails['planRef'])->toBe('plan_pro');
			expect($subDetails['status'])->toBe('active');

			$fake->queueJson(['status' => 'success', 'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/card-update/form']);
			expect($driver->customerPortalUrl('cust_iyz_5001', 'https://example.com/return', $driverCfg))
				->toBe('https://sandbox-api.iyzipay.com/card-update/form');

			$fake->queueJson(['status' => 'success']);
			$canceled = $driver->cancelSubscription('sub_iyz_5001', true, $driverCfg);
			expect($canceled['status'])->toBe('canceled');

			$fake->queueJson(['status' => 'success', 'data' => ['referenceCode' => 'sub_iyz_5001', 'subscriptionStatus' => 'PENDING']]);
			$fake->queueJson(['status' => 'success']);
			expect($driver->reactivateSubscription('sub_iyz_5001', $driverCfg)['status'])->toBe('active');

			expect(fn () => $driver->pauseSubscription('sub_iyz_5001', $driverCfg))
				->toThrow(WireException::class);

			// 4. Inbound X-IYZ-SIGNATURE-V3 webhook verification (direct payment + subscription)
			$fake->queueJson([
				'status' => 'success',
				'token' => 'cf_wh_tok',
				'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/checkoutform/v2/auth?token=cf_wh_tok',
			]);
			$pendingTx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(7500, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-wh-1',
			));

			$directWebhookBody = (string) json_encode([
				'iyziEventType' => 'CHECKOUT_FORM_AUTH',
				'iyziReferenceCode' => 'iyz_evt_wh_1',
				'iyziPaymentId' => 'iyz_pay_wh_999',
				'token' => 'cf_wh_tok',
				'paymentConversationId' => $pendingTx->hash,
				'status' => 'SUCCESS',
			], JSON_UNESCAPED_SLASHES);
			$directWebhookArr = json_decode($directWebhookBody, true);
			$directSig = IyzicoAuthSigner::computeWebhookSignature($secret, $directWebhookArr);

			// Invalid signature returns 401
			$badWh = $payments->webhooks()->handleIncoming($handle, $directWebhookBody, [
				'x-iyz-signature-v3' => 'invalid_sig',
			]);
			expect($badWh['status'])->toBe(401);

			// Valid signature settles transaction and deduplicates repeats
			$okWh = $payments->webhooks()->handleIncoming($handle, $directWebhookBody, [
				'x-iyz-signature-v3' => $directSig,
			]);
			expect($okWh['status'])->toBe(200);
			expect($okWh['webhookStatus'])->toBe(WebhookStatus::Processed);
			expect($payments->service()->getTransaction($pendingTx->id)?->status)->toBe(TransactionStatus::Success);

			$dupWh = $payments->webhooks()->handleIncoming($handle, $directWebhookBody, [
				'x-iyz-signature-v3' => $directSig,
			]);
			expect($dupWh['duplicate'])->toBeTrue();

			// Direct API payment webhook format (`paymentId`, `status`, `iyziReferenceCode`)
			$apiWhPayload = [
				'iyziEventType' => 'API_AUTH',
				'iyziReferenceCode' => 'iyz_api_evt_' . bin2hex(random_bytes(4)),
				'paymentId' => 'iyz_api_pay_77',
				'paymentConversationId' => 'conv_api_77',
				'status' => 'SUCCESS',
			];
			$apiWhSig = IyzicoAuthSigner::computeWebhookSignature($secret, $apiWhPayload);
			$parsedApiEvent = $driver->verifyAndParseWebhook(
				(string) json_encode($apiWhPayload),
				['x-iyz-signature-v3' => $apiWhSig],
				$driverCfg
			);
			expect(str_starts_with($parsedApiEvent->externalEventId, 'iyz_'))->toBeTrue();
			$mutatedRefPayload = $apiWhPayload;
			$mutatedRefPayload['iyziReferenceCode'] = 'iyz_api_evt_mutated_' . bin2hex(random_bytes(4));
			$parsedMutatedEvent = $driver->verifyAndParseWebhook(
				(string) json_encode($mutatedRefPayload),
				['x-iyz-signature-v3' => $apiWhSig],
				$driverCfg
			);
			expect($parsedMutatedEvent->externalEventId)->toBe($parsedApiEvent->externalEventId);
			expect($parsedApiEvent->transactionExternalReference)->toBe('iyz_api_pay_77');
			expect($parsedApiEvent->newStatus)->toBe(TransactionStatus::Success);

			// Subscription webhook canonical _subscription mapping
			$subWhPayload = [
				'merchantId' => 554433,
				'eventType' => 'subscription.order.success',
				'iyziReferenceCode' => 'iyz_sub_evt_1',
				'subscriptionReferenceCode' => 'sub_iyz_5001',
				'orderReferenceCode' => 'ord_iyz_5001',
				'customerReferenceCode' => 'cust_iyz_5001',
				'pricingPlanReferenceCode' => 'plan_pro',
				'status' => 'SUCCESS',
				'price' => '199.00',
				'currency' => 'TRY',
			];
			$subWhSig = IyzicoAuthSigner::computeWebhookSignature($secret, $subWhPayload);
			$parsedSubEvent = $driver->verifyAndParseWebhook(
				(string) json_encode($subWhPayload),
				['x-iyz-signature-v3' => $subWhSig],
				$driverCfg
			);
			expect($parsedSubEvent->payload['_subscription'] ?? null)->toBeArray();
			expect(array_keys($parsedSubEvent->payload['_subscription']))->toBe([
				'external_subscription_id',
				'external_customer_id',
				'status',
				'plan_ref',
				'current_period_start',
				'current_period_end',
				'trial_ends_at',
				'cancel_at_period_end',
				'invoice_id',
				'invoice_number',
				'invoice_pdf_url',
				'amount_minor',
				'tax_minor',
				'currency',
				'event_kind',
			]);
			expect($parsedSubEvent->payload['_subscription']['external_subscription_id'])->toBe('sub_iyz_5001');
			expect($parsedSubEvent->payload['_subscription']['external_customer_id'])->toBe('cust_iyz_5001');
			expect($parsedSubEvent->payload['_subscription']['status'])->toBe('active');
			expect($parsedSubEvent->payload['_subscription']['plan_ref'])->toBe('plan_pro');
			expect($parsedSubEvent->payload['_subscription']['invoice_id'])->toBe('ord_iyz_5001');
			expect($parsedSubEvent->payload['_subscription']['amount_minor'])->toBe(19900);
			expect($parsedSubEvent->payload['_subscription']['currency'])->toBe('TRY');
			expect($parsedSubEvent->payload['_subscription']['event_kind'])->toBe('invoice.paid');
		} finally {
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('rejects return ID substitution, branch switching, conversationId mismatch, currency mismatch, and underpayment on completeReturn', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => 'iyzico-sec-' . bin2hex(random_bytes(3)),
			'title' => 'iyzico Security Hardening',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key-sec',
				'secret_key' => 'sandbox-secret-key-sec',
			],
		]);
		$handle = (string) $gwEntry->getUnformatted('handle');

		try {
			// 1. Initialize 3DS transaction
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_3ds_sec_1',
				'threeDSHtmlContent' => base64_encode('<html><body>3DS</body></html>'),
			]);
			$tx3ds = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(15000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-sec-3ds',
				cardData: ['number' => '5528790000000008', 'exp_month' => '10', 'exp_year' => '29', 'cvc' => '321'],
				metadata: ['require_3ds' => true, 'conversation_id' => 'conv_sec_3ds_1'],
			));
			expect($tx3ds->status)->toBe(TransactionStatus::Redirect);
			$recordedBeforeTamper = count($fake->recorded);

			// Conflicting ?paymentId= on 3DS (both success and failure callback params)
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_attacker_paid_3ds',
			]))->toThrow(WireException::class);

			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'failure',
				'mdStatus' => '0',
				'paymentId' => 'iyz_attacker_paid_3ds',
			]))->toThrow(WireException::class);

			// Branch switching ?token= on 3DS must never switch to checkout_form
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'token' => 'cf_attacker_paid_token',
			]))->toThrow(WireException::class);

			// Conflicting conversationId on 3DS callback
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_3ds_sec_1',
				'conversationId' => 'conv_attacker_other',
			]))->toThrow(WireException::class);

			// None of the pre-flight rejections should have called iyzico API
			expect(count($fake->recorded))->toBe($recordedBeforeTamper);

			// Currency mismatch from iyzico 3DS auth response
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_3ds_sec_1',
				'conversationId' => 'conv_sec_3ds_1',
				'currency' => 'USD',
				'paidPrice' => 150.00,
			]);
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_3ds_sec_1',
			]))->toThrow(WireException::class);

			// Underpayment rejection (paidPrice < expected 150.00 TRY)
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_3ds_sec_1',
				'conversationId' => 'conv_sec_3ds_1',
				'currency' => 'TRY',
				'paidPrice' => 10.00,
			]);
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_3ds_sec_1',
			]))->toThrow(WireException::class);

			// Response conversationId mismatch
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_3ds_sec_1',
				'conversationId' => 'conv_wrong_order',
				'currency' => 'TRY',
				'paidPrice' => 150.00,
			]);
			expect(fn () => $payments->service()->completeReturn($tx3ds->hash, [
				'status' => 'success',
				'mdStatus' => '1',
			]))->toThrow(WireException::class);

			// Ledger transaction must still be Redirect after all rejected attempts
			expect($payments->service()->getTransaction($tx3ds->id)?->status)->toBe(TransactionStatus::Redirect);

			// 2. Initialize Checkout Form transaction
			$fake->queueJson([
				'status' => 'success',
				'token' => 'cf_sec_tok_2',
				'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/checkoutform/v2/auth?token=cf_sec_tok_2',
				'checkoutFormContent' => '<div>CF</div>',
			]);
			$txCf = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(25000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-sec-cf',
				metadata: ['conversation_id' => 'conv_sec_cf_2'],
			));
			expect($txCf->status)->toBe(TransactionStatus::Redirect);
			$cfRecordedBeforeTamper = count($fake->recorded);

			// Conflicting ?token= on Checkout Form
			expect(fn () => $payments->service()->completeReturn($txCf->hash, [
				'token' => 'cf_attacker_other_tok',
			]))->toThrow(WireException::class);
			expect(count($fake->recorded))->toBe($cfRecordedBeforeTamper);

			// Checkout Form underpayment rejection
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_cf_pay_sec_2',
				'conversationId' => 'conv_sec_cf_2',
				'currency' => 'TRY',
				'paidPrice' => '100.00',
			]);
			expect(fn () => $payments->service()->completeReturn($txCf->hash, [
				'token' => 'cf_sec_tok_2',
			]))->toThrow(WireException::class);
			expect($payments->service()->getTransaction($txCf->id)?->status)->toBe(TransactionStatus::Redirect);

			// 3. Standalone checks: branch switch on legacy 3DS record (without mode) & empty externalReference fallback
			$standaloneFake = new FakeIyzicoTransport();
			$standaloneGateway = new IyzicoGateway($standaloneFake);
			$gwCfg = $payments->gateways()->getGateway($handle, true)?->toDriverConfig() ?? [];

			$legacy3dsTx = TransactionRecord::fromRow([
				'id' => 'tx-legacy-3ds',
				'hash' => str_repeat('a', 64),
				'type' => TransactionType::Purchase->value,
				'status' => TransactionStatus::Redirect->value,
				'amount_minor' => 15000,
				'currency' => 'TRY',
				'external_reference' => 'iyz_legacy_3ds_99',
			]);
			expect(fn () => $standaloneGateway->completeReturn($legacy3dsTx, ['token' => 'cf_attacker_tok'], $gwCfg))
				->toThrow(WireException::class);
			expect(count($standaloneFake->recorded))->toBe(0);

			$emptyRef3dsTx = TransactionRecord::fromRow([
				'id' => 'tx-empty-ref',
				'hash' => str_repeat('b', 64),
				'type' => TransactionType::Purchase->value,
				'status' => TransactionStatus::Redirect->value,
				'amount_minor' => 10000,
				'currency' => 'TRY',
				'external_reference' => '',
			]);
			$standaloneFake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_fallback_1',
				'currency' => 'TRY',
				'paidPrice' => '100.00',
			]);
			$fallbackOutcome = $standaloneGateway->completeReturn($emptyRef3dsTx, [
				'status' => 'success',
				'mdStatus' => '1',
				'paymentId' => 'iyz_fallback_1',
			], $gwCfg);
			expect($fallbackOutcome->status)->toBe(TransactionStatus::Success);
			expect($fallbackOutcome->externalReference)->toBe('iyz_fallback_1');
		} finally {
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('discovers and boots PaymentsIyzico lazily via Payments::pullDriverModules() without eager autoloading', function (): void {
		$info = (require dirname(__DIR__, 2) . '/PaymentsIyzico.info.php');
		expect($info['autoload'])->toBeFalse()
			->and($info['singular'])->toBeTrue()
			->and($info['paymentsDriver'])->toBeTrue();

		$booted = bootPaymentsIyzicoForTesting();
		$payments = $booted['payments'];
		$payments->resetPullDiscoveryCache();
		$drivers = $payments->drivers();
		$drivers->reset();

		$resolved = $drivers->getDriver('iyzico');
		expect($resolved->driverKey())->toBe('iyzico');
	});

	it('extracts 64-hex tx_hash from /_payments/return/ returnUrl when conversation_id and payableReference are omitted', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => 'iyzico-ret-' . bin2hex(random_bytes(3)),
			'title' => 'iyzico Return URL Hash',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key-ret',
				'secret_key' => 'sandbox-secret-key-ret',
			],
		]);
		$handle = (string) $gwEntry->getUnformatted('handle');

		try {
			$expectedHash = str_repeat('a', 64);
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_pay_ret_1',
				'conversationId' => $expectedHash,
				'fraudStatus' => 1,
				'installment' => 1,
				'itemTransactions' => [
					['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_ret_1', 'price' => '50.00', 'paidPrice' => '50.00'],
				],
			]);

			$tx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(5000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-ret-1',
				customerName: 'Ada Lovelace',
				customerEmail: 'ada@example.com',
				returnUrl: 'https://shop.example.com/_payments/return/' . $expectedHash,
				cardData: [
					'number' => '5528790000000008',
					'exp_month' => '12',
					'exp_year' => '2030',
					'cvc' => '123',
				],
			));

			expect($tx->status)->toBe(TransactionStatus::Success)
				->and($fake->recorded[0]['json']['conversationId'] ?? '')->toBe($expectedHash);
		} finally {
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('integrates honestly with Payments invoicing and customer billing portal APIs within iyzico capability bounds', function (): void {
		$driver = new IyzicoGateway(new FakeIyzicoTransport());
		expect($driver->capabilities()->handlesInvoicing)->toBeFalse()
			->and($driver->capabilities()->supportsCustomerPortal)->toBeFalse()
			->and($driver)->not->toBeInstanceOf(\Totoglu\Payments\Contract\InvoiceGatewayInterface::class);

		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];
		$pw = $payments->wire();

		$gwHandle = 'iyzico_inv_' . substr(bin2hex(random_bytes(4)), 0, 8);
		$gwEntry = $payments->gateways()->saveGateway([
			'title' => 'iyzico Billing Test',
			'handle' => $gwHandle,
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-key',
				'secret_key' => 'sandbox-secret-key',
			],
		]);

		$buyer = $pw->users->add('iyzico_buyer_' . substr(bin2hex(random_bytes(3)), 0, 6));
		$buyer->pass = 'Str0ngPass!99';
		$buyer->save();

		$otherUser = $pw->users->add('iyzico_other_' . substr(bin2hex(random_bytes(3)), 0, 6));
		$otherUser->pass = 'Str0ngPass!99';
		$otherUser->save();

		$createdTxIds = [];
		$createdSubId = '';
		$origUser = $pw->user;

		try {
			// 1. One-time iyzico transaction WITHOUT invoice URL -> hasInvoicePdf === false, resolveInvoicePdfUrl === ''
			$txNoPdf = $payments->tables()->insertTransaction([
				'id' => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0, 0x0fff), random_int(0, 0xffffffffffff)),
				'hash' => bin2hex(random_bytes(32)),
				'gateway_handle' => $gwHandle,
				'driver_key' => 'iyzico',
				'type' => 'purchase',
				'status' => 'success',
				'amount_minor' => 25000,
				'currency' => 'TRY',
				'payment_amount_minor' => 25000,
				'payment_currency' => 'TRY',
				'tax_minor' => 0,
				'invoice_number' => '',
				'invoice_pdf_url' => '',
				'external_reference' => 'iyz_pay_no_pdf_1',
				'payable_module' => 'Orders',
				'payable_type' => 'order',
				'payable_id' => 'ord-iyz-1',
				'payable_reference' => 'Order #IYZ-1',
				'user_id' => (int) $buyer->id,
			]);
			$createdTxIds[] = $txNoPdf->id;

			// 2. One-time iyzico transaction WITH merchant-attached e-invoice PDF URL
			$txWithPdf = $payments->tables()->insertTransaction([
				'id' => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0, 0x0fff), random_int(0, 0xffffffffffff)),
				'hash' => bin2hex(random_bytes(32)),
				'gateway_handle' => $gwHandle,
				'driver_key' => 'iyzico',
				'type' => 'purchase',
				'status' => 'success',
				'amount_minor' => 50000,
				'currency' => 'TRY',
				'payment_amount_minor' => 50000,
				'payment_currency' => 'TRY',
				'tax_minor' => 8333,
				'invoice_number' => 'EARSIV-2026-0001',
				'invoice_pdf_url' => 'https://merchant.example.com/invoices/EARSIV-2026-0001.pdf',
				'external_reference' => 'iyz_pay_with_pdf_2',
				'payable_module' => 'Orders',
				'payable_type' => 'order',
				'payable_id' => 'ord-iyz-2',
				'payable_reference' => 'Order #IYZ-2',
				'user_id' => (int) $buyer->id,
			]);
			$createdTxIds[] = $txWithPdf->id;

			$list = $payments->listInvoicesForUser($buyer);
			expect($list)->toHaveCount(2);

			$byId = [];
			foreach ($list as $item) {
				$byId[$item['id']] = $item;
			}
			expect($byId[$txNoPdf->id]['hasInvoicePdf'])->toBeFalse()
				->and($byId[$txNoPdf->id]['customerPortalAvailable'])->toBeFalse()
				->and($byId[$txWithPdf->id]['hasInvoicePdf'])->toBeTrue()
				->and($byId[$txWithPdf->id]['invoiceNumber'])->toBe('EARSIV-2026-0001');

			expect($payments->resolveInvoicePdfUrl($txNoPdf->id, $buyer))->toBe('')
				->and($payments->resolveInvoicePdfUrl($txWithPdf->id, $buyer))->toBe('https://merchant.example.com/invoices/EARSIV-2026-0001.pdf');

			// Ownership enforcement
			expect(static fn () => $payments->resolveInvoicePdfUrl($txWithPdf->id, $otherUser))
				->toThrow(\ProcessWire\WirePermissionException::class);

			// Admin unified invoices view includes the merchant-invoiced transaction
			$superuser = $pw->users->get('id=41');
			$pw->users->setCurrentUser($superuser);
			$provider = new \Totoglu\Payments\Provider\SubscriptionInvoicesDataProvider();
			$pw->wire($provider);
			$page = $provider->query(['search' => 'EARSIV-2026-0001']);
			expect($page->total)->toBe(1)
				->and($page->items[0]->id)->toBe($txWithPdf->id);

			// 3. iyzico subscription falls back cleanly to signed local self-service portal URL
			$sub = $payments->tables()->insertSubscription([
				'id' => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0, 0x0fff), random_int(0, 0xffffffffffff)),
				'plan_handle' => 'pro-try',
				'gateway_handle' => $gwHandle,
				'driver_key' => 'iyzico',
				'external_subscription_id' => 'sub_iyz_local_1',
				'external_customer_id' => 'cust_iyz_local_1',
				'user_id' => (int) $buyer->id,
				'customer_email' => 'buyer@example.com',
				'customer_name' => 'Deniz Buyer',
				'status' => 'active',
				'amount_minor' => 19900,
				'currency' => 'TRY',
				'billing_interval' => 'month',
				'interval_count' => 1,
			]);
			$createdSubId = $sub->id;

			$portalUrl = $payments->customerPortalUrlForUser($buyer, '/account/billing');
			expect($portalUrl)->toContain('/_payments/portal/');
		} finally {
			$pw->users->setCurrentUser($origUser);
			$db = $pw->database;
			foreach ($createdTxIds as $tid) {
				$tbl = $db->escapeTable($payments->tables()->tableName(\Totoglu\Payments\Storage\PaymentsTableManager::TABLE_TRANSACTIONS));
				$stmt = $db->prepare("DELETE FROM `{$tbl}` WHERE `id` = :id");
				$stmt->bindValue(':id', $tid, \PDO::PARAM_STR);
				$db->execute($stmt);
			}
			if ($createdSubId !== '') {
				$tbl = $db->escapeTable($payments->tables()->tableName(\Totoglu\Payments\Storage\PaymentsTableManager::TABLE_SUBSCRIPTIONS));
				$stmt = $db->prepare("DELETE FROM `{$tbl}` WHERE `id` = :id");
				$stmt->bindValue(':id', $createdSubId, \PDO::PARAM_STR);
				$db->execute($stmt);
			}
			$payments->gateways()->deleteGateway($gwEntry->id);
			if ($buyer->id > 0) {
				$pw->users->delete($buyer);
			}
			if ($otherUser->id > 0) {
				$pw->users->delete($otherUser);
			}
		}
	});

	it('supports Global Platform v1.1 contracts: fetchTransactionStatus, commission fee/net extraction, and B2B billingAddress/taxId', function (): void {
		$fake = new FakeIyzicoTransport();
		$gateway = new IyzicoGateway($fake);
		expect($gateway)->toBeInstanceOf(\Totoglu\Payments\Contract\TransactionStatusGatewayInterface::class);

		$config = [
			'api_key' => 'sandbox-api-key',
			'secret_key' => 'sandbox-secret-key',
		];

		// 1. fetchTransactionStatus queries POST /payment/detail and extracts iyziCommissionFee + merchantPayoutAmount
		$fake->queueJson([
			'status' => 'success',
			'paymentStatus' => 'SUCCESS',
			'paymentId' => 'iyz_detail_901',
			'conversationId' => 'conv_901',
			'currency' => 'TRY',
			'paidPrice' => '100.00',
			'iyziCommissionFee' => '0.25',
			'iyziCommissionRateAmount' => '2.50',
			'merchantPayoutAmount' => '97.25',
		]);

		$tx = new \Totoglu\Payments\Domain\TransactionRecord(
			id: 'tx-iyz-detail-1',
			hash: 'h1',
			parentId: null,
			gatewayHandle: 'iyzico_tr',
			driverKey: 'iyzico',
			type: \Totoglu\Payments\Domain\TransactionType::Purchase,
			status: TransactionStatus::Pending,
			amount: Money::fromMinor(10000, 'TRY'),
			paymentAmount: Money::fromMinor(10000, 'TRY'),
			fxRate: '1.00000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-iyz-detail',
			externalReference: 'iyz_detail_901',
			payableModule: 'Orders',
			payableType: 'order',
			payableId: '901',
			payableReference: 'ORD-901',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: ['conversationId' => 'conv_901'],
			createdAt: '2026-04-01 10:00:00',
			updatedAt: '2026-04-01 10:00:00',
		);

		$outcome = $gateway->fetchTransactionStatus($tx, $config);
		expect($outcome->status)->toBe(TransactionStatus::Success)
			->and($outcome->feeMinor)->toBe(275)
			->and($outcome->netMinor)->toBe(9725)
			->and($fake->recorded[0]['url'])->toContain('/payment/detail');
	});

	it('supports v1.2 marketplace splits in basketItems, sub-merchant onboarding, and item payout approval', function (): void {
		$fake = new FakeIyzicoTransport();
		$gateway = new IyzicoGateway($fake);
		$config = [
			'api_key' => 'sandbox-iyz-market-key',
			'secret_key' => 'sandbox-iyz-market-secret',
			'mode' => 'sandbox',
		];

		// 1. PaymentIntentRequest::$splits populates subMerchantKey & subMerchantPrice with exact basket parity
		$basket = \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Marketplace Order',
			platformFeeMinor: 1000,
			splits: [
				['destination' => 'sub_key_vendor_1', 'amountMinor' => 9000, 'reference' => 'ITEM-V1'],
			],
		));
		expect($basket['paidPrice'])->toBe('100.00')
			->and($basket['basketItems'][0]['subMerchantKey'] ?? null)->toBe('sub_key_vendor_1')
			->and($basket['basketItems'][0]['subMerchantPrice'] ?? null)->toBe('90.00');

		// 2. createSubMerchantAccount (POST /onboarding/submerchant)
		$fake->queueJson([
			'status' => 'success',
			'subMerchantKey' => 'smk_live_901',
		]);
		$acct = $gateway->createSubMerchantAccount([
			'name' => 'Vendor One',
			'email' => 'vendor1@example.test',
			'iban' => 'TR330006100519786457841326',
			'address' => 'Istanbul, Turkey',
			'gsmNumber' => '+905350000000',
			'identityNumber' => '11111111111',
		], $config);
		expect($acct['accountId'])->toBe('smk_live_901')
			->and($acct['status'])->toBe('active')
			->and($fake->recorded[0]['url'])->toContain('/onboarding/submerchant');

		// 3. createTransfer (POST /payment/iyzipos/item/approve)
		$fake->queueJson([
			'status' => 'success',
			'paymentTransactionId' => 'ptx_item_77',
		]);
		$transfer = $gateway->createTransfer('smk_live_901', Money::fromMinor(9000, 'TRY'), 'ptx_item_77', $config);
		expect($transfer['transferId'])->toBe('ptx_item_77')
			->and($transfer['status'])->toBe('approved')
			->and($fake->recorded[1]['url'])->toContain('/payment/iyzipos/item/approve');

		// 4. Mixed explicit + implicit splits preserve explicit vendor payout and deduct platformFeeMinor cleanly
		$mixedBasket = \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Mixed Split Order',
			platformFeeMinor: 1000,
			splits: [
				['destination' => 'sub_vendor_a', 'amountMinor' => 6000, 'reference' => 'ITEM-A'],
				['destination' => 'sub_vendor_b', 'amountMinor' => 0, 'reference' => 'ITEM-B'],
			],
		));
		expect($mixedBasket['paidPrice'])->toBe('100.00')
			->and($mixedBasket['basketItems'][0]['subMerchantPrice'] ?? null)->toBe('60.00')
			->and($mixedBasket['basketItems'][1]['subMerchantPrice'] ?? null)->toBe('30.00');

		// 5. Over-allocated explicit splits + platform fee fail closed
		expect(static fn() => \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Over-allocated Order',
			platformFeeMinor: 1000,
			splits: [
				['destination' => 'sub_vendor_a', 'amountMinor' => 6000],
				['destination' => 'sub_vendor_b', 'amountMinor' => 4000],
			],
		)))->toThrow(\ProcessWire\WireException::class);

		// 6. Unequal rawItems + 2 implicit splits + platform fee distribute vendor net proportionally without clamping loss
		$unequalRawBasket = \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Unequal Raw Items',
			platformFeeMinor: 1000,
			metadata: [
				'items' => [
					['id' => 'A', 'name' => 'Item A', 'price_minor' => 2000],
					['id' => 'B', 'name' => 'Item B', 'price_minor' => 8000],
				],
			],
			splits: [
				['destination' => 'sub_a', 'amountMinor' => 0],
				['destination' => 'sub_b', 'amountMinor' => 0],
			],
		));
		expect($unequalRawBasket['paidPrice'])->toBe('100.00')
			->and($unequalRawBasket['basketItems'][0]['subMerchantPrice'] ?? null)->toBe('18.00')
			->and($unequalRawBasket['basketItems'][1]['subMerchantPrice'] ?? null)->toBe('72.00');

		// 7. Unpriced item and priced + $0 free-gift items retain marketplace splits with exact parity
		$unpricedBasket = \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Unpriced Service',
			platformFeeMinor: 1000,
			metadata: ['items' => [['id' => 'SRV-1', 'name' => 'Consulting']]],
			splits: [['destination' => 'sub_vendor_1', 'amountMinor' => 9000]],
		));
		expect($unpricedBasket['basketItems'][0]['subMerchantKey'] ?? null)->toBe('sub_vendor_1')
			->and($unpricedBasket['basketItems'][0]['subMerchantPrice'] ?? null)->toBe('90.00');

		$giftBasket = \Totoglu\PaymentsIyzico\IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			description: 'Laptop + Gift',
			metadata: [
				'items' => [
					['id' => 'SKU-1', 'name' => 'Laptop', 'price_minor' => 10000],
					['id' => 'GIFT', 'name' => 'Free Sticker', 'price_minor' => 0],
				],
			],
			splits: [['destination' => 'sub_vendor_1', 'amountMinor' => 10000]],
		));
		expect($giftBasket['basketItems'][0]['subMerchantKey'] ?? null)->toBe('sub_vendor_1')
			->and($giftBasket['basketItems'][0]['subMerchantPrice'] ?? null)->toBe('99.99')
			->and($giftBasket['basketItems'][1]['subMerchantKey'] ?? null)->toBe('sub_vendor_1')
			->and($giftBasket['basketItems'][1]['subMerchantPrice'] ?? null)->toBe('0.01');
	});

	it('evaluates fraudStatus and in-flight statuses, preserves 3DS paymentId, guards non-scalar webhook fields, validates base URL paths and paymentPageUrl, and reports partial refund failures', function (): void {
		$fake = new FakeIyzicoTransport();
		$gateway = new IyzicoGateway($fake);
		$config = [
			'mode' => 'sandbox',
			'api_key' => 'sandbox-api-audit-1',
			'secret_key' => 'sandbox-secret-audit-1',
		];

		// 1. configSchema URL types & webhook_tolerance_seconds
		$byName = [];
		foreach ($gateway->configSchema() as $field) {
			$byName[$field['name']] = $field;
		}
		expect($byName['sandbox_base_url']['type'] ?? null)->toBe('url')
			->and($byName['live_base_url']['type'] ?? null)->toBe('url')
			->and($byName['webhook_tolerance_seconds']['type'] ?? null)->toBe('integer');

		// 2. validateBaseUrl rejects non-empty path
		expect(static fn() => \Totoglu\PaymentsIyzico\IyzicoHttpClient::validateBaseUrl('https://sandbox-api.iyzipay.com/v2'))
			->toThrow(\ProcessWire\WireException::class);

		// 3. P0-3: fraudStatus -1 -> Failed, fraudStatus 0 -> Pending on direct auth
		$cardReq = new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			payableReference: 'FRAUD-1',
			customerName: 'Ada Lovelace',
			customerEmail: 'ada@example.com',
			cardData: ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
		);
		$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_f_neg', 'fraudStatus' => -1]);
		expect($gateway->purchase($cardReq, $config)->status)->toBe(TransactionStatus::Failed);

		$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_f_zero', 'fraudStatus' => 0]);
		expect($gateway->purchase($cardReq, $config)->status)->toBe(TransactionStatus::Pending);

		// 4. P1-15: 3DS initialize omitting paymentId leaves externalReference empty so numeric callback paymentId succeeds
		$fake->queueJson(['status' => 'success', 'threeDSHtmlContent' => base64_encode('<html>3ds</html>')]);
		$init3ds = $gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(10000, 'TRY'),
			payableReference: 'THREEDS-1',
			customerName: 'Ada Lovelace',
			customerEmail: 'ada@example.com',
			returnUrl: 'https://shop.example.com/return',
			metadata: ['require_3ds' => true],
			cardData: ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
		), $config);
		expect($init3ds->externalReference)->toBe('');

		// 5. P0-3: buildCompletionOutcome treats INIT_CHECKOUT_FORM as Pending
		$cfTx = new TransactionRecord(
			id: 'tx-iyz-cf-1',
			hash: str_repeat('c', 64),
			parentId: null,
			gatewayHandle: 'iyz_test',
			driverKey: 'iyzico',
			type: TransactionType::Purchase,
			status: TransactionStatus::Pending,
			amount: Money::fromMinor(10000, 'TRY'),
			paymentAmount: Money::fromMinor(10000, 'TRY'),
			fxRate: '1.000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-iyz-cf-1',
			externalReference: 'tok_cf_pending',
			payableModule: 'Shop',
			payableType: 'order',
			payableId: '1',
			payableReference: 'ORD-CF-1',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: ['mode' => 'checkout_form', 'checkout_reference' => 'tok_cf_pending'],
			createdAt: '2026-12-01 00:00:00',
			updatedAt: '2026-12-01 00:00:00',
		);
		$fake->queueJson(['status' => 'success', 'paymentStatus' => 'INIT_CHECKOUT_FORM', 'token' => 'tok_cf_pending']);
		expect($gateway->completeReturn($cfTx, ['token' => 'tok_cf_pending'], $config)->status)->toBe(TransactionStatus::Pending);

		// 6. P1-16: non-scalar webhook JSON field fails cleanly without PHP warnings
		expect(static fn() => $gateway->verifyAndParseWebhook(
			'{"iyziEventType":"PAYMENT_API","paymentId":["nested"],"status":"SUCCESS"}',
			['X-IYZ-SIGNATURE-V3' => 'deadbeef'],
			$config
		))->toThrow(\ProcessWire\WireException::class, 'Invalid X-IYZ-SIGNATURE-V3 webhook signature.');

		// 7. P1-18: createSubscription sanitizes non-HTTPS paymentPageUrl to empty string
		$fake->queueJson(['status' => 'success', 'token' => 'sub_tok_1', 'paymentPageUrl' => 'javascript:alert(1)']);
		$subInit = $gateway->createSubscription([
			'plan_ref' => 'plan_ref_1',
			'checkout_mode' => 'checkout_form',
			'customer_email' => 'ada@example.com',
			'customer_name' => 'Ada Lovelace',
			'return_url' => 'https://shop.example.com/sub-cb',
		], $config);
		expect($subInit['paymentPageUrl'])->toBe('');

		// 8. P1-20: multi-item refund failure preserves already-refunded item ID in exception message
		$multiTx = new TransactionRecord(
			id: 'tx-iyz-mref-1',
			hash: str_repeat('d', 64),
			parentId: null,
			gatewayHandle: 'iyz_test',
			driverKey: 'iyzico',
			type: TransactionType::Purchase,
			status: TransactionStatus::Success,
			amount: Money::fromMinor(10000, 'TRY'),
			paymentAmount: Money::fromMinor(10000, 'TRY'),
			fxRate: '1.000000',
			taxMinor: 0,
			invoiceNumber: '',
			invoicePdfUrl: '',
			idempotencyKey: 'idem-iyz-mref-1',
			externalReference: 'iyz_pay_mref',
			payableModule: 'Shop',
			payableType: 'order',
			payableId: '2',
			payableReference: 'ORD-MREF-1',
			contactId: null,
			userId: 0,
			paymentSourceId: null,
			message: '',
			responseData: [
				'paymentId' => 'iyz_pay_mref',
				'itemTransactions' => [
					['paymentTransactionId' => 'ptx_item_1', 'price' => '50.00', 'paidPrice' => '50.00'],
					['paymentTransactionId' => 'ptx_item_2', 'price' => '50.00', 'paidPrice' => '50.00'],
				],
			],
			createdAt: '2026-12-01 00:00:00',
			updatedAt: '2026-12-01 00:00:00',
		);
		$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_pay_mref', 'hostReference' => 'hr_1']);
		$fake->queueJson(['status' => 'failure', 'errorCode' => '5099', 'errorMessage' => 'Second item declined']);
		expect(static fn() => $gateway->refund($multiTx, Money::fromMinor(8000, 'TRY'), 'Partial', $config))
			->toThrow(\ProcessWire\WireException::class, 'Already refunded items: ptx_item_1');
	});

	it('completes end-to-end Payments orchestrator contracts: return framing, webhook-to-refund hydration, sequential multi-item refunds, saved-source subscriptions, and reconciliation', function (): void {
		$boot = \ProcessWire\bootPaymentsIyzicoForTesting();
		$payments = $boot['payments'];
		$pw = $payments->wire();

		$fake = new FakeIyzicoTransport();
		$payments->setHttpTransport($fake);

		$secret = 'sandbox-secret-e2e-iyz';
		$merchantId = '998877';
		$handle = 'iyzico-e2e-' . bin2hex(random_bytes(3));
		$gwEntry = $payments->gateways()->saveGateway([
			'handle' => $handle,
			'title' => 'iyzico E2E Gateway',
			'driver_key' => 'iyzico',
			'mode' => 'sandbox',
			'is_active' => 1,
			'credentials' => [
				'api_key' => 'sandbox-api-e2e-iyz',
				'secret_key' => $secret,
				'merchant_id' => $merchantId,
			],
		]);

		$planHandle = 'iyz-e2e-plan-' . bin2hex(random_bytes(3));
		$planEntry = $payments->plans()->savePlan([
			'handle' => $planHandle,
			'title' => 'Pro Monthly TRY',
			'gateway_handle' => $handle,
			'external_plan_ref' => 'iyz_plan_ref_pro',
			'amount_minor' => 29900,
			'currency' => 'TRY',
			'billing_interval' => 'month',
			'interval_count' => 1,
			'is_active' => 1,
		]);

		$invoicePaidFired = 0;
		$hookId = $pw->addHookAfter('Payments::afterInvoicePaid', function () use (&$invoicePaidFired): void {
			$invoicePaidFired++;
		});

		try {
			// 1. Checkout Form webhook with non-hash conversationId settles via token -> upgrades externalReference -> refund hydrates itemTransactions via /payment/detail
			$fake->queueJson([
				'status' => 'success',
				'token' => 'cf_e2e_tok_1',
				'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/checkoutform/v2/auth?token=cf_e2e_tok_1',
			]);
			$cfTx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(12000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-cf-e2e-1',
				metadata: ['conversation_id' => 'custom-non-hash-conv-1'],
			));
			expect($cfTx->status)->toBe(TransactionStatus::Redirect)
				->and($cfTx->externalReference)->toBe('cf_e2e_tok_1');

			$cfWhPayload = [
				'iyziEventType' => 'CHECKOUT_FORM_AUTH',
				'iyziPaymentId' => 'iyz_pay_cf_e2e_1',
				'token' => 'cf_e2e_tok_1',
				'paymentConversationId' => 'custom-non-hash-conv-1',
				'status' => 'SUCCESS',
			];
			$cfWhBody = (string) json_encode($cfWhPayload, JSON_UNESCAPED_SLASHES);
			$cfWhSig = IyzicoAuthSigner::computeWebhookSignature($secret, $cfWhPayload);
			$cfWhRes = $payments->webhooks()->handleIncoming($handle, $cfWhBody, ['x-iyz-signature-v3' => $cfWhSig]);
			expect($cfWhRes['status'])->toBe(200)
				->and($cfWhRes['webhookStatus'])->toBe(WebhookStatus::Processed);

			$settledCf = $payments->service()->getTransaction($cfTx->id);
			expect($settledCf)->not->toBeNull()
				->and($settledCf->status)->toBe(TransactionStatus::Success)
				->and($settledCf->externalReference)->toBe('iyz_pay_cf_e2e_1')
				->and($settledCf->responseData['previous_external_reference'] ?? '')->toBe('cf_e2e_tok_1');

			// Refund after webhook settlement hydrates itemTransactions from /payment/detail
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_pay_cf_e2e_1',
				'itemTransactions' => [
					['itemId' => 'ITEM-1', 'paymentTransactionId' => 'ptx_hyd_1', 'price' => '120.00', 'paidPrice' => '120.00'],
				],
			]);
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_pay_cf_e2e_1',
				'paymentTransactionId' => 'ptx_hyd_1',
				'hostReference' => 'hr_hyd_1',
			]);
			$hydRefund = $payments->refund($cfTx->id, Money::fromMinor(4000, 'TRY'), 'Post-webhook refund');
			expect($hydRefund->status)->toBe(TransactionStatus::Success);
			$detailCall = $fake->recorded[count($fake->recorded) - 2];
			$refundCall = $fake->recorded[count($fake->recorded) - 1];
			expect($detailCall['url'])->toContain('/payment/detail')
				->and($refundCall['url'])->toContain('/payment/refund')
				->and($refundCall['json']['paymentTransactionId'] ?? '')->toBe('ptx_hyd_1')
				->and($refundCall['json']['price'] ?? '')->toBe('40.00');

			// 2. Sequential partial refunds across 2 multi-item paymentTransactionIds
			$fake->queueJson([
				'status' => 'success',
				'paymentId' => 'iyz_pay_seq_2',
				'fraudStatus' => 1,
				'itemTransactions' => [
					['itemId' => 'A', 'paymentTransactionId' => 'ptx_seq_1', 'price' => '50.00', 'paidPrice' => '50.00'],
					['itemId' => 'B', 'paymentTransactionId' => 'ptx_seq_2', 'price' => '50.00', 'paidPrice' => '50.00'],
				],
			]);
			$multiPaidTx = $payments->purchase(new PaymentIntentRequest(
				amount: Money::fromMinor(10000, 'TRY'),
				gatewayHandle: $handle,
				payableModule: 'PaymentsIyzicoTest',
				payableType: 'order',
				payableId: 'ord-seq-ref-1',
				cardData: ['number' => '5528790000000008', 'exp_month' => '12', 'exp_year' => '2030', 'cvc' => '123'],
			));
			expect($multiPaidTx->status)->toBe(TransactionStatus::Success);

			// First partial refund: 50.00 TRY -> exhausts ptx_seq_1
			$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_pay_seq_2', 'paymentTransactionId' => 'ptx_seq_1', 'hostReference' => 'hr_seq_1']);
			$ref1 = $payments->refund($multiPaidTx->id, Money::fromMinor(5000, 'TRY'), 'First item');
			expect($ref1->status)->toBe(TransactionStatus::Success)
				->and($fake->recorded[count($fake->recorded) - 1]['json']['paymentTransactionId'] ?? '')->toBe('ptx_seq_1');

			// Second partial refund: 30.00 TRY -> must target ptx_seq_2, not already-exhausted ptx_seq_1
			$fake->queueJson(['status' => 'success', 'paymentId' => 'iyz_pay_seq_2', 'paymentTransactionId' => 'ptx_seq_2', 'hostReference' => 'hr_seq_2']);
			$ref2 = $payments->refund($multiPaidTx->id, Money::fromMinor(3000, 'TRY'), 'Second item');
			expect($ref2->status)->toBe(TransactionStatus::Success)
				->and($fake->recorded[count($fake->recorded) - 1]['json']['paymentTransactionId'] ?? '')->toBe('ptx_seq_2')
				->and($fake->recorded[count($fake->recorded) - 1]['json']['price'] ?? '')->toBe('30.00');

			// 3. Saved-source subscription -> SUBSCRIPTION_ORDER_SUCCESS (merchant_id fallback) -> deferred cancel (0 HTTP) -> immediate cancel -> switchPlan period dates
			$fake->queueJson([
				'status' => 'success',
				'cardUserKey' => 'cuk_sub_e2e_1',
				'cardToken' => 'ctok_sub_e2e_1',
				'lastFourDigits' => '0008',
				'cardAssociation' => 'MASTER_CARD',
			]);
			$savedSource = $payments->sources()->saveSource(
				gatewayHandle: $handle,
				sourcePayload: [
					'card_number' => '5528790000000008',
					'exp_month' => 12,
					'exp_year' => 2030,
					'card_holder_name' => 'Ada Lovelace',
					'email' => 'ada@example.com',
				],
				contactId: null,
				userId: 41,
				setDefault: true,
			);

			$fake->queueJson([
				'status' => 'success',
				'data' => [
					'referenceCode' => 'sub_iyz_e2e_1',
					'customerReferenceCode' => 'cust_iyz_e2e_1',
					'pricingPlanReferenceCode' => 'iyz_plan_ref_pro',
					'subscriptionStatus' => 'ACTIVE',
					'startDate' => 1767225600000,
					'endDate' => 1769904000000,
				],
			]);
			$subRecord = $payments->subscribe([
				'plan_handle' => $planHandle,
				'user_id' => 41,
				'customer_email' => 'ada@example.com',
				'customer_name' => 'Ada Lovelace',
				'payment_source_id' => $savedSource->id,
				'metadata' => [
					'city' => 'Ankara',
					'identity_number' => '22222222222',
				],
			]);
			expect($subRecord->externalSubscriptionId)->toBe('sub_iyz_e2e_1')
				->and($subRecord->status)->toBe(\Totoglu\Payments\Domain\SubscriptionStatus::Active);
			$subInitReq = $fake->recorded[count($fake->recorded) - 1]['json'];
			expect($subInitReq['paymentCard']['cardToken'] ?? '')->toBe('ctok_sub_e2e_1')
				->and($subInitReq['paymentCard']['cardUserKey'] ?? '')->toBe('cuk_sub_e2e_1')
				->and($subInitReq['customer']['identityNumber'] ?? '')->toBe('22222222222');

			// Subscription webhook WITHOUT merchantId in JSON -> verified via gateway merchant_id fallback -> marks invoice paid & fires afterInvoicePaid
			$subWh = [
				'eventType' => 'SUBSCRIPTION_ORDER_SUCCESS',
				'subscriptionReferenceCode' => 'sub_iyz_e2e_1',
				'orderReferenceCode' => 'ord_iyz_e2e_inv_1',
				'customerReferenceCode' => 'cust_iyz_e2e_1',
				'pricingPlanReferenceCode' => 'iyz_plan_ref_pro',
				'status' => 'SUCCESS',
				'paidPrice' => '299.00',
				'currency' => 'TRY',
			];
			$subWhSig = IyzicoAuthSigner::computeWebhookSignature($secret, $subWh, $merchantId);
			$beforeWebhookInvoicePaid = $invoicePaidFired;
			$subWhRes = $payments->webhooks()->handleIncoming($handle, (string) json_encode($subWh), ['x-iyz-signature-v3' => $subWhSig]);
			expect($subWhRes['status'])->toBe(200)
				->and($invoicePaidFired)->toBe($beforeWebhookInvoicePaid + 1);
			$subInvoices = $payments->tables()->findInvoicesForSubscription($subRecord->id);
			$matchedInv = null;
			foreach ($subInvoices as $inv) {
				if ($inv->externalInvoiceId === 'ord_iyz_e2e_inv_1') {
					$matchedInv = $inv;
				}
			}
			expect($matchedInv)->not->toBeNull()
				->and($matchedInv->status)->toBe('paid');

			// Deferred cancel (immediately: false) makes ZERO outbound HTTP calls and sets cancelAtPeriodEnd=true
			$recordedBeforeDeferred = count($fake->recorded);
			$deferredSub = $payments->subscriptions()->cancel($subRecord->id, false);
			expect(count($fake->recorded))->toBe($recordedBeforeDeferred)
				->and($deferredSub->status)->toBe(\Totoglu\Payments\Domain\SubscriptionStatus::Active)
				->and($deferredSub->cancelAtPeriodEnd)->toBeTrue();

			// Immediate cancel calls POST /v2/subscription/subscriptions/{ref}/cancel
			$fake->queueJson(['status' => 'success']);
			$canceledSub = $payments->subscriptions()->cancel($subRecord->id, true);
			expect(count($fake->recorded))->toBe($recordedBeforeDeferred + 1)
				->and($fake->recorded[count($fake->recorded) - 1]['url'])->toContain('/v2/subscription/subscriptions/sub_iyz_e2e_1/cancel')
				->and($canceledSub->status)->toBe(\Totoglu\Payments\Domain\SubscriptionStatus::Canceled);

			// switchPlan extracts updated startDate / endDate
			$driver = $payments->drivers()->getDriver('iyzico');
			expect($driver)->toBeInstanceOf(IyzicoGateway::class);
			$gwCfg = $payments->gateways()->getGateway($handle, true)?->toDriverConfig() ?? [];
			$fake->queueJson([
				'status' => 'success',
				'data' => [
					'referenceCode' => 'sub_iyz_e2e_1',
					'pricingPlanReferenceCode' => 'iyz_plan_ref_enterprise',
					'subscriptionStatus' => 'ACTIVE',
					'startDate' => 1769904000000,
					'endDate' => 1772323200000,
				],
			]);
			$switched = $driver->switchPlan('sub_iyz_e2e_1', 'iyz_plan_ref_enterprise', $gwCfg);
			expect($switched['planRef'])->toBe('iyz_plan_ref_enterprise')
				->and($switched['currentPeriodStart'])->toBe('2026-02-01 00:00:00')
				->and($switched['currentPeriodEnd'])->toBe('2026-03-01 00:00:00');

			// 4. Stale transaction reconciliation via PaymentService::reconcileStaleTransactions()
			$staleTx = $payments->tables()->insertTransaction([
				'id' => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0, 0x0fff), random_int(0, 0xffffffffffff)),
				'hash' => bin2hex(random_bytes(32)),
				'gateway_handle' => $handle,
				'driver_key' => 'iyzico',
				'type' => 'purchase',
				'status' => 'pending',
				'amount_minor' => 8500,
				'currency' => 'TRY',
				'payment_amount_minor' => 8500,
				'payment_currency' => 'TRY',
				'external_reference' => 'iyz_stale_pay_1',
				'payable_module' => 'PaymentsIyzicoTest',
				'payable_type' => 'order',
				'payable_id' => 'ord-stale-1',
				'response_json' => (string) json_encode(['conversationId' => 'conv_stale_1']),
				'created_at' => gmdate('Y-m-d H:i:s', time() - 7200),
				'updated_at' => gmdate('Y-m-d H:i:s', time() - 7200),
			]);
			$fake->queueJson([
				'status' => 'success',
				'paymentStatus' => 'SUCCESS',
				'paymentId' => 'iyz_stale_pay_1',
				'conversationId' => 'conv_stale_1',
				'currency' => 'TRY',
				'paidPrice' => '85.00',
				'itemTransactions' => [
					['itemId' => 'S1', 'paymentTransactionId' => 'ptx_stale_1', 'price' => '85.00', 'paidPrice' => '85.00'],
				],
			]);
			$recSummary = $payments->service()->reconcileStaleTransactions(30, 50);
			expect($recSummary['checked'])->toBeGreaterThanOrEqual(1)
				->and($payments->service()->getTransaction($staleTx->id)?->status)->toBe(TransactionStatus::Success);
		} finally {
			$pw->removeHook($hookId);
			$payments->plans()->deletePlan($planEntry->id);
			$payments->gateways()->deleteGateway($gwEntry->id);
		}
	});

	it('hardens IDOR metadata.payment_source_id, settles 3DS without paymentStatus, sends paymentConversationId, normalizes relative callbackUrl, preserves non-TRY sub currency, and reactivates ACTIVE subscriptions cleanly', function (): void {
		$fake = new FakeIyzicoTransport();
		$gateway = new IyzicoGateway($fake);
		$secret = 'sandbox-secret-hardening';
		$cfg = [
			'api_key' => 'sandbox-api-hardening',
			'secret_key' => $secret,
			'mode' => 'sandbox',
		];

		// 1. 3DS /payment/3dsecure/auth omitting paymentStatus settles to Success
		$tx3ds = TransactionRecord::fromRow([
			'id' => 'tx-iyz-3ds-nostatus',
			'hash' => str_repeat('a', 64),
			'type' => TransactionType::Purchase->value,
			'status' => TransactionStatus::Redirect->value,
			'amount_minor' => 15000,
			'currency' => 'TRY',
			'payment_amount_minor' => 15000,
			'payment_currency' => 'TRY',
			'external_reference' => 'iyz_3ds_real_1',
			'response_json' => (string) json_encode(['mode' => '3ds', 'paymentId' => 'iyz_3ds_real_1', 'conversationId' => 'conv_3ds_1']),
		]);
		$fake->queueJson([
			'status' => 'success',
			'phase' => 'AUTH',
			'paymentId' => 'iyz_3ds_real_1',
			'conversationId' => 'conv_3ds_1',
			'currency' => 'TRY',
			'paidPrice' => '150.00',
			'fraudStatus' => 1,
			'itemTransactions' => [['paymentTransactionId' => 'ptx_3ds_1', 'price' => '150.00', 'paidPrice' => '150.00']],
		]);
		$out3ds = $gateway->completeReturn($tx3ds, ['status' => 'success', 'mdStatus' => '1', 'paymentId' => 'iyz_3ds_real_1'], $cfg);
		expect($out3ds->status)->toBe(TransactionStatus::Success);

		// 2. initiatePayment & customerPortalUrl normalize relative callbackUrl to https://
		$fake->queueJson(['status' => 'success', 'token' => 'cf_rel_1', 'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/cf?token=cf_rel_1']);
		$gateway->purchase(new PaymentIntentRequest(
			amount: Money::fromMinor(5000, 'TRY'),
			payableReference: 'REL-1',
			returnUrl: '/_payments/return/' . str_repeat('b', 64),
		), $cfg);
		expect($fake->recorded[count($fake->recorded) - 1]['json']['callbackUrl'] ?? '')->toMatch('#^https?://.+/_payments/return/#');

		$fake->queueJson(['status' => 'success', 'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/cu']);
		$gateway->customerPortalUrl('cust_rel_1', '/account/billing', $cfg);
		expect($fake->recorded[count($fake->recorded) - 1]['json']['callbackUrl'] ?? '')->toMatch('#^https?://.+/account/billing$#');

		// 3. fetchTransactionStatus includes paymentConversationId on POST /payment/detail
		$detailTx = TransactionRecord::fromRow([
			'id' => 'tx-iyz-det-conv',
			'hash' => str_repeat('c', 64),
			'type' => TransactionType::Purchase->value,
			'status' => TransactionStatus::Pending->value,
			'amount_minor' => 5000,
			'currency' => 'TRY',
			'payment_amount_minor' => 5000,
			'payment_currency' => 'TRY',
			'external_reference' => '',
			'response_json' => (string) json_encode(['conversationId' => 'conv_lookup_1']),
		]);
		$fake->queueJson([
			'status' => 'success',
			'paymentStatus' => 'SUCCESS',
			'paymentId' => 'iyz_det_1',
			'conversationId' => 'conv_lookup_1',
			'currency' => 'TRY',
			'paidPrice' => '50.00',
		]);
		$gateway->fetchTransactionStatus($detailTx, $cfg);
		expect($fake->recorded[count($fake->recorded) - 1]['json']['paymentConversationId'] ?? '')->toBe('conv_lookup_1');

		// 4. Subscription webhook omitting currency emits '' (not hardcoded TRY)
		$subWh = [
			'merchantId' => 111222,
			'eventType' => 'subscription.order.success',
			'subscriptionReferenceCode' => 'sub_eur_1',
			'orderReferenceCode' => 'ord_eur_1',
			'customerReferenceCode' => 'cust_eur_1',
			'status' => 'SUCCESS',
			'paidPrice' => '25.00',
		];
		$subSig = IyzicoAuthSigner::computeWebhookSignature($secret, $subWh);
		$parsedSub = $gateway->verifyAndParseWebhook((string) json_encode($subWh), ['x-iyz-signature-v3' => $subSig], $cfg);
		expect($parsedSub->payload['_subscription']['currency'] ?? null)->toBe('');

		// 5. CHECKOUT_FORM_AUTH _settlement_meta omits checkout_token (avoids SecretBox '[REDACTED]' shadowing)
		$cfWh = [
			'iyziEventType' => 'CHECKOUT_FORM_AUTH',
			'iyziPaymentId' => 'iyz_cf_noredact_1',
			'token' => 'cf_tok_noredact_1',
			'paymentConversationId' => 'conv_cf_1',
			'status' => 'SUCCESS',
		];
		$cfSig = IyzicoAuthSigner::computeWebhookSignature($secret, $cfWh);
		$parsedCf = $gateway->verifyAndParseWebhook((string) json_encode($cfWh), ['x-iyz-signature-v3' => $cfSig], $cfg);
		expect($parsedCf->payload['_settlement_meta']['checkout_reference'] ?? '')->toBe('cf_tok_noredact_1')
			->and(array_key_exists('checkout_token', $parsedCf->payload['_settlement_meta'] ?? []))->toBeFalse();

		// 6. reactivateSubscription on ACTIVE subscription skips /activate, while CANCELED / UPGRADED / empty throws
		$reqBeforeReact = count($fake->recorded);
		$fake->queueJson(['status' => 'success', 'data' => ['referenceCode' => 'sub_act_1', 'subscriptionStatus' => 'ACTIVE']]);
		$react = $gateway->reactivateSubscription('sub_act_1', $cfg);
		expect($react['status'])->toBe('active')
			->and($react['cancelAtPeriodEnd'])->toBeFalse()
			->and(count($fake->recorded))->toBe($reqBeforeReact + 1)
			->and($fake->recorded[$reqBeforeReact]['method'])->toBe('GET');

		$fake->queueJson(['status' => 'success', 'data' => ['referenceCode' => 'sub_can_1', 'subscriptionStatus' => 'CANCELED']]);
		expect(static fn() => $gateway->reactivateSubscription('sub_can_1', $cfg))->toThrow(\ProcessWire\WireException::class);

		// 6b. THREEDS_AUTH webhook (no token) emits _settlement_meta with paymentId + external_reference
		$tdsWh = [
			'iyziEventType' => 'THREEDS_AUTH',
			'paymentId' => '24567890',
			'paymentConversationId' => str_repeat('a', 64),
			'status' => 'SUCCESS',
		];
		$tdsSig = IyzicoAuthSigner::computeWebhookSignature($secret, $tdsWh);
		$parsedTds = $gateway->verifyAndParseWebhook((string) json_encode($tdsWh), ['x-iyz-signature-v3' => $tdsSig], $cfg);
		expect($parsedTds->payload['_settlement_meta']['paymentId'] ?? '')->toBe('24567890')
			->and($parsedTds->payload['_settlement_meta']['external_reference'] ?? '')->toBe('24567890');

		// 6c. normalizeAbsoluteUrl rejects javascript: and protocol-relative //evil.com callback URLs
		expect(static fn() => $gateway->customerPortalUrl('cust_bad_1', 'javascript:alert(1)', $cfg))
			->toThrow(\ProcessWire\WireException::class);
		expect(static fn() => $gateway->customerPortalUrl('cust_bad_1', '//evil.com/cb', $cfg))
			->toThrow(\ProcessWire\WireException::class);

		// 7. createSubscription ignores metadata.payment_source_id (blocks IDOR), falls back to metadata.callback_url when top-level return_url is ''
		$fake->queueJson(['status' => 'success', 'token' => 'sub_cf_no_idor', 'paymentPageUrl' => 'https://sandbox-api.iyzipay.com/sub?t=1']);
		$subNoIdor = $gateway->createSubscription([
			'plan_ref' => 'plan_1',
			'return_url' => '',
			'metadata' => [
				'payment_source_id' => '00000000-0000-7000-8000-000000000099',
				'callback_url' => 'https://shop.example.com/sub-cb',
			],
		], $cfg);
		expect($subNoIdor['checkoutToken'] ?? '')->toBe('sub_cf_no_idor')
			->and($fake->recorded[count($fake->recorded) - 1]['url'])->toContain('/v2/subscription/checkoutform/initialize')
			->and($fake->recorded[count($fake->recorded) - 1]['json']['callbackUrl'] ?? '')->toBe('https://shop.example.com/sub-cb');

		// 8. Off-domain HTTPS paymentPageUrl is rejected while iyzico.com / iyzipay.com hosts are accepted
		$fake->queueJson(['status' => 'success', 'token' => 'sub_tok_evil', 'paymentPageUrl' => 'https://evil.example.com/phish']);
		$subEvilUrl = $gateway->createSubscription([
			'plan_ref' => 'plan_1',
			'checkout_mode' => 'checkout_form',
			'return_url' => 'https://shop.example.com/sub-cb',
		], $cfg);
		expect($subEvilUrl['paymentPageUrl'] ?? null)->toBe('');

		$fake->queueJson(['status' => 'success', 'token' => 'sub_tok_good', 'paymentPageUrl' => 'https://checkout.iyzico.com/sub?t=1']);
		$subGoodUrl = $gateway->createSubscription([
			'plan_ref' => 'plan_1',
			'checkout_mode' => 'checkout_form',
			'return_url' => 'https://shop.example.com/sub-cb',
		], $cfg);
		expect($subGoodUrl['paymentPageUrl'] ?? null)->toBe('https://checkout.iyzico.com/sub?t=1');

		// 9. Oversized webhook payload is rejected before JSON decoding
		$oversizedBody = str_repeat('a', 1_048_577);
		expect(static fn() => $gateway->verifyAndParseWebhook(
			$oversizedBody,
			['x-iyz-signature-v3' => 'deadbeef'],
			$cfg
		))->toThrow(WireException::class, 'exceeds maximum allowed size');

		// 10. Unsigned non-scalar webhook fields & array-typed return params do not trigger PHP warnings
		$nonScalarSubWh = [
			'merchantId' => 111222,
			'eventType' => 'subscription.order.success',
			'subscriptionReferenceCode' => 'sub_ns_1',
			'orderReferenceCode' => 'ord_ns_1',
			'customerReferenceCode' => 'cust_ns_1',
			'status' => 'SUCCESS',
			'pricingPlanReferenceCode' => ['bad'],
			'amount_minor' => ['bad'],
			'message' => ['bad'],
		];
		$nonScalarSig = IyzicoAuthSigner::computeWebhookSignature($secret, $nonScalarSubWh);
		$parsedNonScalar = $gateway->verifyAndParseWebhook(
			(string) json_encode($nonScalarSubWh),
			['x-iyz-signature-v3' => $nonScalarSig],
			$cfg
		);
		expect($parsedNonScalar->message)->toBe('')
			->and($parsedNonScalar->payload['_subscription']['plan_ref'] ?? null)->toBe('')
			->and($parsedNonScalar->payload['_subscription']['amount_minor'] ?? null)->toBe(0);

		$fake->queueJson([
			'status' => 'success',
			'paymentStatus' => 'SUCCESS',
			'paymentId' => 'iyz_3ds_real_1',
			'conversationId' => 'conv_3ds_1',
			'currency' => 'TRY',
			'paidPrice' => '150.00',
			'fraudStatus' => 1,
		]);
		$arrayReturnOutcome = $gateway->completeReturn($tx3ds, [
			'token' => ['ignored'],
			'paymentId' => ['ignored'],
			'conversationId' => ['ignored'],
			'status' => ['ignored'],
			'mdStatus' => ['ignored'],
		], $cfg);
		expect($arrayReturnOutcome->status)->toBe(TransactionStatus::Success);
	});
});
