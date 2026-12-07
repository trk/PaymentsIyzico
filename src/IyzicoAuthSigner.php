<?php

declare(strict_types=1);

namespace Totoglu\PaymentsIyzico;

use ProcessWire\WireException;

/**
 * Deterministic iyzico `IYZWSv2` HMAC-SHA256 request signer and `X-IYZ-SIGNATURE-V3` webhook verifier.
 */
final class IyzicoAuthSigner
{
	/**
	 * Generate a unique nonce string for `IYZWSv2` authorization signing.
	 */
	public static function generateRandomKey(): string
	{
		return sprintf('%.0f%s', microtime(true) * 10000, bin2hex(random_bytes(4)));
	}

	/**
	 * Extract the normalized URI path without scheme, host, or query parameters.
	 */
	public static function extractUriPath(string $uriOrPath): string
	{
		$trimmed = trim($uriOrPath);
		if ($trimmed === '') {
			return '/';
		}

		$parsed = parse_url($trimmed, PHP_URL_PATH);
		$path = is_string($parsed) && $parsed !== '' ? $parsed : $trimmed;
		$qPos = strpos($path, '?');
		if ($qPos !== false) {
			$path = substr($path, 0, $qPos);
		}

		return '/' . ltrim($path, '/');
	}

	/**
	 * Build the canonical `randomKey + uriPath + jsonBody` signing payload.
	 */
	public static function buildSignaturePayload(string $randomKey, string $uriPath, string $jsonBody = ''): string
	{
		return $randomKey . self::extractUriPath($uriPath) . $jsonBody;
	}

	/**
	 * Sign an outbound iyzico REST v2 request using HMAC-SHA256 (`IYZWSv2`).
	 *
	 * @return array{authorization: string, randomKey: string, signature: string}
	 * @throws WireException
	 */
	public static function signRequest(
		string $apiKey,
		string $secretKey,
		string $uriPath,
		string $jsonBody = '',
		?string $randomKey = null,
	): array {
		$cleanApiKey = trim($apiKey);
		$cleanSecretKey = trim($secretKey);
		if ($cleanApiKey === '' || $cleanSecretKey === '') {
			throw new WireException('iyzico api_key and secret_key are required for IYZWSv2 request signing.');
		}

		$rnd = ($randomKey !== null && trim($randomKey) !== '') ? trim($randomKey) : self::generateRandomKey();
		$dataToSign = self::buildSignaturePayload($rnd, $uriPath, $jsonBody);
		$signature = hash_hmac('sha256', $dataToSign, $cleanSecretKey);
		$authContent = sprintf('apiKey:%s&randomKey:%s&signature:%s', $cleanApiKey, $rnd, $signature);

		return [
			'authorization' => 'IYZWSv2 ' . base64_encode($authContent),
			'randomKey' => $rnd,
			'signature' => $signature,
		];
	}

	/**
	 * Convenience wrapper returning the full `Authorization: IYZWSv2 ...` header value.
	 *
	 * @throws WireException
	 */
	public static function buildAuthorizationHeader(
		string $apiKey,
		string $secretKey,
		string $uriPath,
		string $jsonBody = '',
		?string $randomKey = null,
	): string {
		return self::signRequest($apiKey, $secretKey, $uriPath, $jsonBody, $randomKey)['authorization'];
	}

	/**
	 * Compute the canonical lowercase hex `X-IYZ-SIGNATURE-V3` HMAC-SHA256 signature for an iyzico webhook payload.
	 *
	 * Supports all three iyzico v3 formats:
	 * - Subscription: `secretKey + merchantId + eventType + subscriptionReferenceCode + orderReferenceCode + customerReferenceCode`
	 * - HPP / Checkout Form: `secretKey + iyziEventType + iyziPaymentId + token + paymentConversationId + status`
	 * - Direct / 3DS Payment: `secretKey + iyziEventType + paymentId + paymentConversationId + status`
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function computeWebhookSignature(
		string $secretKey,
		array $payload,
		string $fallbackMerchantId = '',
	): string {
		$keyString = self::buildWebhookSignatureInput($secretKey, $payload, $fallbackMerchantId);

		return hash_hmac('sha256', $keyString, trim($secretKey));
	}

	/**
	 * Verify an inbound `X-IYZ-SIGNATURE-V3` header using constant-time comparison (`hash_equals`).
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function verifyWebhookSignature(
		string $secretKey,
		string $signatureHeader,
		array $payload,
		string $fallbackMerchantId = '',
	): bool {
		$cleanSecret = trim($secretKey);
		$cleanSig = strtolower(trim($signatureHeader));
		if ($cleanSecret === '' || $cleanSig === '' || self::hasNonScalarSignatureField($payload)) {
			return false;
		}

		$expected = self::computeWebhookSignature($cleanSecret, $payload, $fallbackMerchantId);

		return hash_equals($expected, $cleanSig);
	}

	/**
	 * Determine whether a decoded webhook payload represents a subscription lifecycle event.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function isSubscriptionWebhookPayload(array $payload): bool
	{
		if (trim(self::scalarField($payload, 'subscriptionReferenceCode')) !== '') {
			return true;
		}

		$eventType = strtolower(trim(self::scalarField($payload, 'eventType', 'iyziEventType')));

		return str_starts_with($eventType, 'subscription.') || str_starts_with($eventType, 'subscription_');
	}

	/**
	 * Construct the exact parameter concatenation input string required by iyzico `X-IYZ-SIGNATURE-V3`.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function buildWebhookSignatureInput(
		string $secretKey,
		array $payload,
		string $fallbackMerchantId = '',
	): string {
		$cleanSecret = trim($secretKey);

		if (self::isSubscriptionWebhookPayload($payload)) {
			$merchantId = self::scalarField($payload, 'merchantId');
			if ($merchantId === '' && trim($fallbackMerchantId) !== '') {
				$merchantId = trim($fallbackMerchantId);
			}
			$eventType = self::scalarField($payload, 'eventType', 'iyziEventType');
			$subscriptionRef = self::scalarField($payload, 'subscriptionReferenceCode');
			$orderRef = self::scalarField($payload, 'orderReferenceCode');
			$customerRef = self::scalarField($payload, 'customerReferenceCode');

			return $cleanSecret . $merchantId . $eventType . $subscriptionRef . $orderRef . $customerRef;
		}

		$iyziEventType = self::scalarField($payload, 'iyziEventType', 'eventType');
		$paymentConversationId = self::scalarField($payload, 'paymentConversationId', 'conversationId');
		$status = self::scalarField($payload, 'status');
		$token = self::scalarField($payload, 'token');

		if ($token !== '') {
			$iyziPaymentId = self::scalarField($payload, 'iyziPaymentId', 'paymentId');

			return $cleanSecret . $iyziEventType . $iyziPaymentId . $token . $paymentConversationId . $status;
		}

		$paymentId = self::scalarField($payload, 'paymentId', 'iyziPaymentId');

		return $cleanSecret . $iyziEventType . $paymentId . $paymentConversationId . $status;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function scalarField(array $payload, string ...$keys): string
	{
		foreach ($keys as $key) {
			if (array_key_exists($key, $payload) && is_scalar($payload[$key])) {
				return (string) $payload[$key];
			}
		}

		return '';
	}

	/**
	 * Reject crafted webhook JSON payloads containing non-scalar values in signature-bearing fields.
	 *
	 * @param array<string, mixed> $payload
	 */
	private static function hasNonScalarSignatureField(array $payload): bool
	{
		foreach ([
			'merchantId',
			'eventType',
			'iyziEventType',
			'subscriptionReferenceCode',
			'orderReferenceCode',
			'customerReferenceCode',
			'paymentConversationId',
			'conversationId',
			'status',
			'token',
			'iyziPaymentId',
			'paymentId',
		] as $field) {
			if (array_key_exists($field, $payload) && $payload[$field] !== null && !is_scalar($payload[$field])) {
				return true;
			}
		}

		return false;
	}
}
