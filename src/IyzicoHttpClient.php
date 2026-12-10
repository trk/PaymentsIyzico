<?php

declare(strict_types=1);

namespace Totoglu\PaymentsIyzico;

use ProcessWire\WireException;
use Totoglu\Payments\Contract\HttpTransportInterface;

/**
 * Signed JSON REST client for iyzico v2 endpoints over `Payments` `HttpTransportInterface`.
 */
final class IyzicoHttpClient
{
	public function __construct(
		private readonly HttpTransportInterface $transport,
	) {
	}

	/**
	 * Execute a signed `IYZWSv2` JSON HTTP request against an iyzico REST endpoint.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 * @throws WireException
	 */
	public function request(
		string $method,
		string $baseUrl,
		string $uriPath,
		array $payload,
		string $apiKey,
		string $secretKey,
		?string $randomKey = null,
		int $timeoutSeconds = 15,
	): array {
		$normMethod = strtoupper(trim($method));
		$cleanBase = self::validateBaseUrl($baseUrl);

		$cleanPath = IyzicoAuthSigner::extractUriPath($uriPath);
		$url = $cleanBase . $cleanPath;
		$jsonBody = '';

		if ($normMethod === 'GET') {
			if ($payload !== []) {
				$url .= '?' . http_build_query($payload);
			}
		} elseif ($payload !== []) {
			try {
				$jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				throw new WireException('Failed to encode iyzico JSON request payload: ' . $e->getMessage());
			}
		}

		$signed = IyzicoAuthSigner::signRequest($apiKey, $secretKey, $cleanPath, $jsonBody, $randomKey);
		$headers = [
			'Accept' => 'application/json',
			'Content-Type' => 'application/json',
			'Authorization' => $signed['authorization'],
			'x-iyzi-rnd' => $signed['randomKey'],
		];

		try {
			$response = $this->transport->request($normMethod, $url, $headers, $jsonBody, $timeoutSeconds);
		} catch (\Throwable $e) {
			throw new WireException('iyzico HTTP transport error: ' . self::scrubSecrets($e->getMessage(), $apiKey, $secretKey), 0, $e);
		}

		$decoded = $response->json();
		if (!$response->isSuccess()) {
			$msg = self::scrubSecrets(
				self::extractErrorMessage($decoded, "iyzico API returned HTTP {$response->statusCode}."),
				$apiKey,
				$secretKey
			);
			throw new WireException($msg);
		}

		if ($decoded === []) {
			throw new WireException('iyzico API returned an empty or malformed JSON response.');
		}

		return $decoded;
	}

	/**
	 * Extract a human-readable, credential-free error description from an iyzico JSON error payload.
	 *
	 * @param array<string, mixed> $decoded
	 */
	public static function extractErrorMessage(array $decoded, string $fallback): string
	{
		$rawCode = $decoded['errorCode'] ?? null;
		$code = is_scalar($rawCode) ? trim((string) $rawCode) : '';
		$rawMsg = $decoded['errorMessage'] ?? $decoded['message'] ?? null;
		$msg = is_scalar($rawMsg) ? trim((string) $rawMsg) : '';
		if ($msg === '') {
			return $fallback;
		}

		return $code !== '' ? "[{$code}] {$msg}" : $msg;
	}

	/**
	 * Enforce strict HTTPS scheme, well-formed URL, and absence of embedded credentials.
	 *
	 * @throws WireException
	 */
	public static function validateBaseUrl(string $rawBaseUrl): string
	{
		$base = rtrim(trim($rawBaseUrl), '/');
		if ($base === '' || preg_match('/[\x00-\x1F\x7F]/', $base) === 1) {
			throw new WireException('iyzico API base URL cannot be empty or contain control characters.');
		}

		$parts = parse_url($base);
		$host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''))) : '';
		$isValidHostname = preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) === 1;
		$isIyzicoHost = $isValidHostname && ($host === 'iyzipay.com' || str_ends_with($host, '.iyzipay.com'));
		if (
			!is_array($parts)
			|| strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
			|| !$isIyzicoHost
			|| isset($parts['user'])
			|| isset($parts['pass'])
			|| isset($parts['query'])
			|| isset($parts['fragment'])
			|| (isset($parts['path']) && trim((string) $parts['path'], '/') !== '')
			|| (isset($parts['port']) && (int) $parts['port'] !== 443)
		) {
			throw new WireException('iyzico API base URL must be a valid https:// URL hosted on iyzipay.com without embedded credentials, path, query, or fragment.');
		}

		return $base;
	}

	private static function scrubSecrets(string $message, string $apiKey, string $secretKey): string
	{
		$scrubbed = $message;
		$needles = [];
		foreach ([$apiKey, trim($apiKey), $secretKey, trim($secretKey)] as $candidate) {
			if ($candidate !== '' && !in_array($candidate, $needles, true)) {
				$needles[] = $candidate;
			}
		}
		foreach ($needles as $needle) {
			$scrubbed = str_replace($needle, '[REDACTED]', $scrubbed);
		}
		$replaced = preg_replace('/\bIYZWSv2\s+\S+/i', '[REDACTED]', $scrubbed);

		return is_string($replaced) ? $replaced : $scrubbed;
	}
}
