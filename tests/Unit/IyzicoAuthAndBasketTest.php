<?php // __(file-not-translatable)

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use ProcessWire\WireException;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Domain\PaymentIntentRequest;
use Totoglu\PaymentsIyzico\IyzicoAuthSigner;
use Totoglu\PaymentsIyzico\IyzicoBasketBuilder;
use Totoglu\PaymentsIyzico\IyzicoHttpClient;

describe('IyzicoAuthSigner and IyzicoBasketBuilder', function (): void {
	it('generates deterministic IYZWSv2 Authorization headers for POST JSON and GET query paths', function (): void {
		$apiKey = 'sandbox-api-key-123';
		$secretKey = 'sandbox-secret-key-456';
		$randomKey = '1700000000123456';
		$body = '{"locale":"tr","price":"100.00"}';

		$signed = IyzicoAuthSigner::signRequest($apiKey, $secretKey, '/payment/auth', $body, $randomKey);
		$expectedSig = hash_hmac('sha256', $randomKey . '/payment/auth' . $body, $secretKey);
		$expectedHeader = 'IYZWSv2 ' . base64_encode("apiKey:{$apiKey}&randomKey:{$randomKey}&signature:{$expectedSig}");

		expect($signed['randomKey'])->toBe($randomKey);
		expect($signed['signature'])->toBe($expectedSig);
		expect($signed['authorization'])->toBe($expectedHeader);

		// Query strings must be excluded from the signed URI path
		$signedGet = IyzicoAuthSigner::signRequest(
			$apiKey,
			$secretKey,
			'/v2/subscription/subscriptions/sub_ref_1?locale=tr&page=1',
			'',
			$randomKey
		);
		$expectedGetSig = hash_hmac('sha256', $randomKey . '/v2/subscription/subscriptions/sub_ref_1', $secretKey);
		expect($signedGet['signature'])->toBe($expectedGetSig);
	});

	it('verifies X-IYZ-SIGNATURE-V3 signatures across Direct, HPP, and Subscription formats', function (): void {
		$secretKey = 'wh_iyz_secret_987';

		$directPayload = [
			'iyziEventType' => 'API_AUTH',
			'iyziReferenceCode' => 'iyz_ref_1',
			'paymentId' => '25223114',
			'paymentConversationId' => 'conv_100',
			'status' => 'SUCCESS',
		];
		$directSig = hash_hmac('sha256', $secretKey . 'API_AUTH' . '25223114' . 'conv_100' . 'SUCCESS', $secretKey);
		expect(IyzicoAuthSigner::verifyWebhookSignature($secretKey, $directSig, $directPayload))->toBeTrue();
		expect(IyzicoAuthSigner::verifyWebhookSignature($secretKey, $directSig . 'ff', $directPayload))->toBeFalse();

		$hppPayload = [
			'iyziEventType' => 'CHECKOUT_FORM_AUTH',
			'iyziReferenceCode' => 'iyz_ref_2',
			'iyziPaymentId' => '25223115',
			'token' => 'cf_tok_abc',
			'paymentConversationId' => 'conv_101',
			'status' => 'SUCCESS',
		];
		$hppSig = hash_hmac('sha256', $secretKey . 'CHECKOUT_FORM_AUTH' . '25223115' . 'cf_tok_abc' . 'conv_101' . 'SUCCESS', $secretKey);
		expect(IyzicoAuthSigner::verifyWebhookSignature($secretKey, $hppSig, $hppPayload))->toBeTrue();

		$subPayload = [
			'merchantId' => 9001,
			'eventType' => 'subscription.order.success',
			'subscriptionReferenceCode' => 'sub_ref_77',
			'orderReferenceCode' => 'ord_ref_88',
			'customerReferenceCode' => 'cust_ref_99',
			'status' => 'SUCCESS',
		];
		$subSig = hash_hmac('sha256', $secretKey . '9001' . 'subscription.order.success' . 'sub_ref_77' . 'ord_ref_88' . 'cust_ref_99', $secretKey);
		expect(IyzicoAuthSigner::verifyWebhookSignature($secretKey, $subSig, $subPayload))->toBeTrue();
	});

	it('calibrates basketItems minor totals to exact paidPrice parity under fractional discounts and multi-qty carts', function (): void {
		$paidTotal = Money::fromMinor(8500, 'TRY'); // 85.00 TRY after coupon discount
		$built = IyzicoBasketBuilder::build($paidTotal, [
			['id' => 'SKU-1', 'name' => 'Espresso Beans', 'category1' => 'Coffee', 'unit_price_minor' => 3333, 'quantity' => 2],
			['id' => 'SKU-2', 'name' => 'Ceramic Dripper', 'category1' => 'Gear', 'price_minor' => 3334],
			['id' => 'DISC-1', 'name' => 'Coupon Discount', 'price_minor' => -1500],
		]);

		expect($built['price'])->toBe('85.00');
		expect($built['paidPrice'])->toBe('85.00');
		expect(count($built['basketItems']))->toBe(2);

		$sumMinor = 0;
		foreach ($built['calibratedItems'] as $item) {
			expect($item['price_minor'])->toBeGreaterThan(0);
			$sumMinor += $item['price_minor'];
		}
		expect($sumMinor)->toBe(8500);

		// Also handles small minor amounts below item count cleanly
		$tiny = IyzicoBasketBuilder::build(Money::fromMinor(1, 'TRY'), [
			['id' => 'A', 'name' => 'Item A', 'price_minor' => 50],
			['id' => 'B', 'name' => 'Item B', 'price_minor' => 50],
		], 'Consolidated Tiny Cart');
		expect($tiny['paidPrice'])->toBe('0.01');
		expect(count($tiny['basketItems']))->toBe(1);
		expect($tiny['calibratedItems'][0]['price_minor'])->toBe(1);

		// Request fallback builds single item cleanly
		$reqBuilt = IyzicoBasketBuilder::buildFromRequest(new PaymentIntentRequest(
			amount: Money::fromMinor(12345, 'TRY'),
			payableReference: 'ORD-55',
		));
		expect($reqBuilt['price'])->toBe('123.45');
		expect($reqBuilt['calibratedItems'][0]['price_minor'])->toBe(12345);

		// assertParity rejects mismatched totals
		expect(fn () => IyzicoBasketBuilder::assertParity([
			['id' => 'A', 'price_minor' => 5000],
			['id' => 'B', 'price_minor' => 4999],
		], Money::fromMinor(10000, 'TRY')))->toThrow(WireException::class);
	});

	it('enforces https:// scheme and rejects embedded credentials in iyzico base URLs', function (): void {
		expect(IyzicoHttpClient::validateBaseUrl('https://sandbox-api.iyzipay.com/'))->toBe('https://sandbox-api.iyzipay.com');
		expect(fn () => IyzicoHttpClient::validateBaseUrl('http://sandbox-api.iyzipay.com'))->toThrow(WireException::class);
		expect(fn () => IyzicoHttpClient::validateBaseUrl('javascript://alert(1)'))->toThrow(WireException::class);
		expect(fn () => IyzicoHttpClient::validateBaseUrl('https://user:pass@sandbox-api.iyzipay.com'))->toThrow(WireException::class);
		expect(fn () => IyzicoHttpClient::validateBaseUrl(''))->toThrow(WireException::class);
	});

	it('handles non-scalar error fields in extractErrorMessage without PHP warnings', function (): void {
		expect(IyzicoHttpClient::extractErrorMessage([
			'errorCode' => ['bad'],
			'errorMessage' => ['nested'],
		], 'Fallback error'))->toBe('Fallback error');

		expect(IyzicoHttpClient::extractErrorMessage([
			'errorCode' => '5001',
			'errorMessage' => 'Declined',
		], 'Fallback error'))->toBe('[5001] Declined');
	});
});
