<?php

declare(strict_types=1);

namespace Totoglu\PaymentsIyzico;

use ProcessWire\WireException;
use Totoglu\Currency\Domain\RoundingMode;
use Totoglu\Currency\Support\DecimalMath;
use Totoglu\Currency\Value\Money;
use Totoglu\Payments\Domain\PaymentIntentRequest;

/**
 * Builds and calibrates iyzico `basketItems[]` so `sum(basketItems[].price_minor) === paidPrice_minor`
 * with largest-remainder allocation across fractional discounts and multi-quantity carts.
 */
final class IyzicoBasketBuilder
{
	/**
	 * Build a calibrated basket payload from a `PaymentIntentRequest`.
	 *
	 * @return array{
	 *   price: string,
	 *   paidPrice: string,
	 *   priceMinor: int,
	 *   paidPriceMinor: int,
	 *   basketItems: list<array<string, string>>,
	 *   calibratedItems: list<array{id: string, name: string, category1: string, itemType: string, price: string, price_minor: int}>
	 * }
	 * @throws WireException
	 */
	public static function buildFromRequest(PaymentIntentRequest $request): array
	{
		$rawItems = [];
		if (isset($request->metadata['basket_items']) && is_array($request->metadata['basket_items'])) {
			$rawItems = $request->metadata['basket_items'];
		} elseif (isset($request->metadata['items']) && is_array($request->metadata['items'])) {
			$rawItems = $request->metadata['items'];
		}

		$fallbackName = trim($request->description) !== ''
			? trim($request->description)
			: ($request->payableReference !== '' ? 'Payment ' . $request->payableReference : 'Order Payment');

		if ($request->splits !== []) {
			$rawItems = self::applyRequestSplits($request, $rawItems, $fallbackName);
		}

		return self::build($request->amount, $rawItems, $fallbackName);
	}

	/**
	 * Map `PaymentIntentRequest::$splits` onto iyzico `basketItems` (`subMerchantKey` & `subMerchantPrice`)
	 * while preserving exact basket parity.
	 *
	 * @param array<int|string, mixed> $rawItems
	 * @return array<int|string, mixed>
	 */
	private static function applyRequestSplits(PaymentIntentRequest $request, array $rawItems, string $fallbackName): array
	{
		if ($request->platformFeeMinor < 0 || ($request->platformFeeMinor > 0 && $request->platformFeeMinor >= $request->amount->amountMinor)) {
			throw new WireException('iyzico platformFeeMinor must be non-negative and less than total order amount.');
		}

		$validSplits = [];
		$explicitSum = 0;
		foreach ($request->splits as $split) {
			$dest = trim((string) ($split['destination'] ?? ($split['destinationAccountId'] ?? '')));
			if ($dest !== '') {
				$amt = (int) ($split['amountMinor'] ?? 0);
				if ($amt < 0) {
					throw new WireException('iyzico split amountMinor cannot be negative.');
				}
				$explicitSum += $amt;
				$validSplits[] = [
					'destination' => $dest,
					'amountMinor' => $amt,
					'reference' => trim((string) ($split['reference'] ?? '')),
				];
			}
		}

		if ($validSplits === []) {
			return $rawItems;
		}

		if ($explicitSum > $request->amount->amountMinor) {
			throw new WireException('Sum of iyzico marketplace split amounts cannot exceed total order amount.');
		}

		$totalMinor = $request->amount->amountMinor;
		$feeMinor = max(0, $request->platformFeeMinor);
		$currency = $request->amount->currency;
		$minorUnits = $request->amount->minorUnits;

		$splitCount = count($validSplits);
		$implicitIndices = [];
		foreach ($validSplits as $idx => $split) {
			if ($split['amountMinor'] <= 0) {
				$implicitIndices[] = $idx;
			}
		}
		$implicitCount = count($implicitIndices);

		if ($implicitCount === 0 && ($explicitSum + $feeMinor) > $totalMinor) {
			throw new WireException('Sum of iyzico marketplace split amounts and platform fee cannot exceed total order amount.');
		}
		if ($implicitCount > 0 && ($explicitSum + $feeMinor + $implicitCount) > $totalMinor) {
			throw new WireException('Insufficient order amount remaining for iyzico implicit marketplace splits after platform fee.');
		}

		// Compute canonical net payout per split (preserving explicit amountMinor verbatim).
		$netBySplit = [];
		if ($splitCount === 1) {
			$netBySplit[0] = $validSplits[0]['amountMinor'] > 0
				? $validSplits[0]['amountMinor']
				: max(1, $totalMinor - $feeMinor);
		} else {
			$implicitNetByIdx = [];
			if ($implicitCount > 0) {
				$implicitNetPool = $totalMinor - $feeMinor - $explicitSum;
				$extraImplicit = $implicitNetPool - $implicitCount;
				$extraAlloc = $extraImplicit > 0
					? Money::fromMinor($extraImplicit, $currency, $minorUnits)->allocate(array_fill(0, $implicitCount, 1))
					: [];
				foreach ($implicitIndices as $pos => $splitIdx) {
					$implicitNetByIdx[$splitIdx] = 1 + (isset($extraAlloc[$pos]) ? $extraAlloc[$pos]->amountMinor : 0);
				}
			}
			foreach ($validSplits as $idx => $split) {
				$netBySplit[$idx] = $split['amountMinor'] > 0
					? $split['amountMinor']
					: ($implicitNetByIdx[$idx] ?? 1);
			}
		}

		$rawList = array_values($rawItems);
		$nonNegativePositions = [];
		$nonNegativeNormalized = [];
		$nonNegativeRawSum = 0;
		$allPositive = true;
		foreach ($rawList as $pos => $raw) {
			if (!is_array($raw)) {
				continue;
			}
			$lineMinor = self::resolveLineMinor($raw, $request->amount);
			if ($lineMinor < 0) {
				continue;
			}
			if ($lineMinor <= 0) {
				$allPositive = false;
			}
			$nonNegativePositions[] = $pos;
			$nonNegativeNormalized[] = [
				'id' => '',
				'name' => '',
				'category1' => '',
				'category2' => '',
				'itemType' => 'PHYSICAL',
				'subMerchantKey' => '',
				'subMerchantPrice' => '',
				'raw_minor' => $lineMinor,
			];
			$nonNegativeRawSum += $lineMinor;
		}

		if ($nonNegativeNormalized === []) {
			$grossByIdx = [];
			if ($splitCount === 1) {
				$grossByIdx[0] = $totalMinor;
			} else {
				$netSum = array_sum($netBySplit);
				$feePool = max(0, $totalMinor - $netSum);
				$netWeights = [];
				foreach ($validSplits as $idx => $split) {
					$netWeights[] = max(1, $netBySplit[$idx]);
				}
				$feeShares = $feePool > 0
					? Money::fromMinor($feePool, $currency, $minorUnits)->allocate($netWeights)
					: [];
				foreach ($validSplits as $idx => $split) {
					$grossByIdx[$idx] = $netBySplit[$idx] + (isset($feeShares[$idx]) ? $feeShares[$idx]->amountMinor : 0);
				}
			}

			$synthetic = [];
			foreach ($validSplits as $idx => $split) {
				$grossMinor = max(1, $grossByIdx[$idx] ?? 1);
				$netMinor = min($grossMinor, max(1, $netBySplit[$idx] ?? 1));
				$subPriceMoney = Money::fromMinor($netMinor, $currency, $minorUnits);
				$synthetic[] = [
					'id' => $split['reference'] !== '' ? $split['reference'] : ('SPLIT-' . ($idx + 1)),
					'name' => $fallbackName,
					'category1' => 'Marketplace',
					'itemType' => 'PHYSICAL',
					'price_minor' => $grossMinor,
					'subMerchantKey' => $split['destination'],
					'subMerchantPrice' => $subPriceMoney->toMajorString(),
				];
			}

			return $synthetic;
		}

		$calibratedByRawPos = [];
		if ($nonNegativeRawSum === $totalMinor && $allPositive) {
			foreach ($nonNegativePositions as $pIdx => $rawPos) {
				$calibratedByRawPos[$rawPos] = $nonNegativeNormalized[$pIdx]['raw_minor'];
			}
		} elseif (count($nonNegativeNormalized) <= $totalMinor) {
			$allocatedItems = self::allocatePositiveShares($request->amount, $nonNegativeNormalized);
			foreach ($nonNegativePositions as $pIdx => $rawPos) {
				$calibratedByRawPos[$rawPos] = $allocatedItems[$pIdx];
			}
		} else {
			foreach ($nonNegativePositions as $pIdx => $rawPos) {
				$calibratedByRawPos[$rawPos] = max(1, $nonNegativeNormalized[$pIdx]['raw_minor']);
			}
		}

		$unassignedIndices = [];
		$unassignedCalibrated = [];
		foreach ($nonNegativePositions as $rawPos) {
			$raw = $rawList[$rawPos];
			if (!is_array($raw)) {
				continue;
			}
			$existingKey = trim((string) ($raw['subMerchantKey'] ?? $raw['sub_merchant_key'] ?? ''));
			if ($existingKey !== '') {
				continue;
			}
			$unassignedIndices[] = $rawPos;
			$unassignedCalibrated[] = $calibratedByRawPos[$rawPos] ?? 1;
		}

		$unassignedCount = count($unassignedIndices);
		$unassignedSum = array_sum($unassignedCalibrated);

		if ($splitCount === 1) {
			if ($unassignedCount === 0) {
				return $rawList;
			}
			if ($validSplits[0]['amountMinor'] > 0) {
				$totalVendorNet = $validSplits[0]['amountMinor'];
				if ($totalVendorNet > $unassignedSum) {
					throw new WireException('iyzico marketplace vendor net amount cannot exceed unassigned basket item total.');
				}
				if ($totalVendorNet < $unassignedCount) {
					throw new WireException('iyzico marketplace vendor net amount must allocate at least 1 minor unit per basket item.');
				}
				$unassignedFee = $unassignedSum - $totalVendorNet;
			} else {
				if ($feeMinor > ($unassignedSum - $unassignedCount)) {
					throw new WireException('iyzico marketplace platform fee leaves insufficient amount for unassigned basket items.');
				}
				$unassignedFee = $feeMinor;
			}

			$feeShares = self::allocateBoundedFee($unassignedFee, $unassignedCalibrated, $currency, $minorUnits);
			foreach ($unassignedIndices as $uPos => $rawPos) {
				if (!is_array($rawList[$rawPos])) {
					continue;
				}
				$rawList[$rawPos]['subMerchantKey'] = $validSplits[0]['destination'];
				if (!isset($rawList[$rawPos]['subMerchantPrice']) && !isset($rawList[$rawPos]['sub_merchant_price'])) {
					$itemNet = $unassignedCalibrated[$uPos] - $feeShares[$uPos];
					$rawList[$rawPos]['subMerchantPrice'] = Money::fromMinor($itemNet, $currency, $minorUnits)->toMajorString();
				}
			}

			return $rawList;
		}

		if ($unassignedCount !== $splitCount) {
			throw new WireException('iyzico multi-split marketplace orders require unassigned positive basket item count to match split count.');
		}

		$pairedNet = [];
		$implicitCalibrated = [];
		foreach ($validSplits as $idx => $split) {
			$itemCalibrated = $unassignedCalibrated[$idx];
			if ($split['amountMinor'] > 0) {
				if ($split['amountMinor'] > $itemCalibrated) {
					throw new WireException("iyzico marketplace split #{$idx} amount exceeds paired basket item price.");
				}
				$pairedNet[$idx] = $split['amountMinor'];
			} else {
				$implicitCalibrated[] = $itemCalibrated;
			}
		}

		if ($implicitCount > 0) {
			$implicitCalibratedSum = array_sum($implicitCalibrated);
			$implicitNetPool = $unassignedSum - $feeMinor - $explicitSum;
			if ($implicitNetPool < $implicitCount || $implicitNetPool > $implicitCalibratedSum) {
				throw new WireException('iyzico marketplace implicit split net pool cannot be satisfied within paired basket item prices.');
			}
			$implicitFee = $implicitCalibratedSum - $implicitNetPool;
			$implicitFeeShares = self::allocateBoundedFee($implicitFee, $implicitCalibrated, $currency, $minorUnits);
			foreach ($implicitIndices as $pos => $splitIdx) {
				$pairedNet[$splitIdx] = $implicitCalibrated[$pos] - $implicitFeeShares[$pos];
			}
		}

		foreach ($validSplits as $idx => $split) {
			$rawPos = $unassignedIndices[$idx];
			if (!is_array($rawList[$rawPos])) {
				continue;
			}
			$rawList[$rawPos]['subMerchantKey'] = $split['destination'];
			if (!isset($rawList[$rawPos]['subMerchantPrice']) && !isset($rawList[$rawPos]['sub_merchant_price'])) {
				$rawList[$rawPos]['subMerchantPrice'] = Money::fromMinor($pairedNet[$idx], $currency, $minorUnits)->toMajorString();
			}
		}

		return $rawList;
	}

	/**
	 * Allocate `$feeMinor` across `$calibratedMinors` proportionally while strictly guaranteeing
	 * `0 <= feeShare[i] <= calibratedMinors[i] - 1` so every resulting `subMerchantPrice` is `>= 1` minor unit.
	 *
	 * @param list<int> $calibratedMinors
	 * @return list<int>
	 */
	private static function allocateBoundedFee(int $feeMinor, array $calibratedMinors, string $currency, int $minorUnits): array
	{
		$count = count($calibratedMinors);
		$shares = array_fill(0, $count, 0);
		if ($feeMinor <= 0 || $count === 0) {
			return $shares;
		}

		$eligibleIndices = [];
		$eligibleCaps = [];
		foreach ($calibratedMinors as $i => $cal) {
			$cap = max(0, $cal - 1);
			if ($cap > 0) {
				$eligibleIndices[] = $i;
				$eligibleCaps[] = $cap;
			}
		}
		if ($eligibleIndices === []) {
			return $shares;
		}

		$allocated = Money::fromMinor($feeMinor, $currency, $minorUnits)->allocate($eligibleCaps);
		foreach ($eligibleIndices as $pos => $origIdx) {
			$shares[$origIdx] = isset($allocated[$pos]) ? $allocated[$pos]->amountMinor : 0;
		}

		return array_values($shares);
	}

	/**
	 * Build and calibrate `basketItems` to exactly match `$paidTotal` in integer minor units.
	 *
	 * @param array<int|string, mixed> $rawItems
	 * @return array{
	 *   price: string,
	 *   paidPrice: string,
	 *   priceMinor: int,
	 *   paidPriceMinor: int,
	 *   basketItems: list<array<string, string>>,
	 *   calibratedItems: list<array{id: string, name: string, category1: string, itemType: string, price: string, price_minor: int}>
	 * }
	 * @throws WireException
	 */
	public static function build(
		Money $paidTotal,
		array $rawItems = [],
		string $fallbackName = 'Order Payment',
	): array {
		if ($paidTotal->amountMinor <= 0) {
			throw new WireException('iyzico requires a strictly positive payment amount.');
		}

		$normalized = self::normalizeRawItems($paidTotal, $rawItems, $fallbackName);
		$targetMinor = $paidTotal->amountMinor;

		if ($normalized === []) {
			$normalized = [[
				'id' => 'ITEM-1',
				'name' => self::sanitizeText($fallbackName, 'Order Payment', 120),
				'category1' => 'General',
				'category2' => '',
				'itemType' => 'PHYSICAL',
				'subMerchantKey' => '',
				'subMerchantPrice' => '',
				'raw_minor' => $targetMinor,
			]];
		}

		// Collapse into a single consolidated line when target minor units cannot give >= 1 minor unit per line.
		if ($targetMinor < count($normalized)) {
			$uniqueSubMerchants = [];
			foreach ($normalized as $entry) {
				if ($entry['subMerchantKey'] !== '') {
					$uniqueSubMerchants[$entry['subMerchantKey']] = true;
				}
			}
			if (count($uniqueSubMerchants) > 1) {
				throw new WireException('iyzico total amount is too small to split across multiple sub-merchants.');
			}
			$first = $normalized[0];
			$label = self::sanitizeText($fallbackName, $first['name'], 120);
			$normalized = [[
				'id' => $first['id'],
				'name' => $label,
				'category1' => $first['category1'],
				'category2' => $first['category2'],
				'itemType' => $first['itemType'],
				'subMerchantKey' => $first['subMerchantKey'],
				'subMerchantPrice' => $first['subMerchantPrice'],
				'raw_minor' => $targetMinor,
			]];
		}

		$rawSum = 0;
		$allPositive = true;
		foreach ($normalized as $entry) {
			$rawSum += $entry['raw_minor'];
			if ($entry['raw_minor'] <= 0) {
				$allPositive = false;
			}
		}

		/** @var list<int> $allocatedMinors */
		$allocatedMinors = [];
		if ($rawSum === $targetMinor && $allPositive) {
			foreach ($normalized as $entry) {
				$allocatedMinors[] = $entry['raw_minor'];
			}
		} else {
			$allocatedMinors = self::allocatePositiveShares($paidTotal, $normalized);
		}

		$wireItems = [];
		$calibratedItems = [];
		foreach ($normalized as $idx => $entry) {
			$itemMinor = $allocatedMinors[$idx];
			$itemMoney = Money::fromMinor($itemMinor, $paidTotal->currency, $paidTotal->minorUnits);
			$majorStr = $itemMoney->toMajorString();

			$wireItem = [
				'id' => $entry['id'],
				'name' => $entry['name'],
				'category1' => $entry['category1'],
				'itemType' => $entry['itemType'],
				'price' => $majorStr,
			];
			if ($entry['category2'] !== '') {
				$wireItem['category2'] = $entry['category2'];
			}
			if ($entry['subMerchantKey'] !== '') {
				$wireItem['subMerchantKey'] = $entry['subMerchantKey'];
				if ($entry['subMerchantPrice'] !== '') {
					$subMinor = Money::fromMajor($entry['subMerchantPrice'], $paidTotal->currency, $paidTotal->minorUnits)->amountMinor;
					if ($subMinor <= 0) {
						throw new WireException('iyzico basket item subMerchantPrice must be strictly positive.');
					}
					if ($subMinor > $itemMinor) {
						$wireItem['subMerchantPrice'] = $majorStr;
					} else {
						$wireItem['subMerchantPrice'] = $entry['subMerchantPrice'];
					}
				}
			}

			$wireItems[] = $wireItem;
			$calibratedItems[] = [
				'id' => $entry['id'],
				'name' => $entry['name'],
				'category1' => $entry['category1'],
				'itemType' => $entry['itemType'],
				'price' => $majorStr,
				'price_minor' => $itemMinor,
			];
		}

		self::assertParity($calibratedItems, $paidTotal);

		$majorTotal = $paidTotal->toMajorString();

		return [
			'price' => $majorTotal,
			'paidPrice' => $majorTotal,
			'priceMinor' => $targetMinor,
			'paidPriceMinor' => $targetMinor,
			'basketItems' => $wireItems,
			'calibratedItems' => $calibratedItems,
		];
	}

	/**
	 * Verify exact parity between `basketItems` and `$paidTotal` before dispatching to iyzico.
	 *
	 * @param array<int, array<string, mixed>> $basketItems
	 * @throws WireException
	 */
	public static function assertParity(array $basketItems, Money $paidTotal): void
	{
		if ($basketItems === []) {
			throw new WireException('iyzico basketItems cannot be empty.');
		}

		$sumMinor = 0;
		foreach ($basketItems as $idx => $item) {
			if (isset($item['price_minor']) && is_int($item['price_minor'])) {
				$itemMinor = $item['price_minor'];
			} else {
				$rawPrice = $item['price'] ?? null;
				if ((!is_string($rawPrice) && !is_int($rawPrice) && !is_float($rawPrice)) || (is_string($rawPrice) && trim($rawPrice) === '')) {
					throw new WireException("iyzico basket item #{$idx} is missing a valid price.");
				}
				try {
					$fixed = DecimalMath::toFixed($rawPrice, $paidTotal->minorUnits, RoundingMode::HalfUp);
					$itemMinor = Money::fromMajor($fixed, $paidTotal->currency, $paidTotal->minorUnits)->amountMinor;
				} catch (\InvalidArgumentException|\OverflowException $e) {
					throw new WireException("iyzico basket item #{$idx} has an invalid price: " . $e->getMessage(), 0, $e);
				}
			}

			if ($itemMinor <= 0) {
				throw new WireException("iyzico basket item #{$idx} must have a strictly positive price.");
			}

			$sumMinor += $itemMinor;
		}

		if ($sumMinor !== $paidTotal->amountMinor) {
			throw new WireException(sprintf(
				'iyzico basket parity mismatch: basket sum %d minor units does not equal paidPrice %d minor units.',
				$sumMinor,
				$paidTotal->amountMinor
			));
		}
	}

	/**
	 * @param array<int|string, mixed> $rawItems
	 * @return list<array{
	 *   id: string,
	 *   name: string,
	 *   category1: string,
	 *   category2: string,
	 *   itemType: string,
	 *   subMerchantKey: string,
	 *   subMerchantPrice: string,
	 *   raw_minor: int
	 * }>
	 */
	private static function normalizeRawItems(Money $paidTotal, array $rawItems, string $fallbackName): array
	{
		$out = [];
		$idx = 0;

		foreach ($rawItems as $raw) {
			if (!is_array($raw)) {
				continue;
			}

			$lineMinor = self::resolveLineMinor($raw, $paidTotal);
			// Negative discount lines reduce the paidTotal already passed by the caller; omit them as separate iyzico items
			// so positive items are proportionally calibrated to paidTotal.
			if ($lineMinor < 0) {
				continue;
			}

			$idx++;
			$id = self::sanitizeText((string) ($raw['id'] ?? $raw['sku'] ?? ''), 'ITEM-' . $idx, 64);
			$name = self::sanitizeText((string) ($raw['name'] ?? $raw['title'] ?? ''), $fallbackName, 120);
			$category1 = self::sanitizeText((string) ($raw['category1'] ?? $raw['category'] ?? ''), 'General', 64);
			$category2 = self::sanitizeText((string) ($raw['category2'] ?? ''), '', 64);

			$rawType = strtoupper(trim((string) ($raw['itemType'] ?? $raw['item_type'] ?? 'PHYSICAL')));
			$itemType = in_array($rawType, ['PHYSICAL', 'VIRTUAL'], true) ? $rawType : 'PHYSICAL';

			$subMerchantKey = trim((string) ($raw['subMerchantKey'] ?? $raw['sub_merchant_key'] ?? ''));
			$subMerchantPrice = '';
			if (isset($raw['subMerchantPrice']) || isset($raw['sub_merchant_price'])) {
				$rawSubPrice = $raw['subMerchantPrice'] ?? $raw['sub_merchant_price'];
				if ((is_string($rawSubPrice) && trim($rawSubPrice) !== '') || is_int($rawSubPrice) || is_float($rawSubPrice)) {
					try {
						$subMerchantPrice = DecimalMath::toFixed($rawSubPrice, $paidTotal->minorUnits, RoundingMode::HalfUp);
					} catch (\InvalidArgumentException|\OverflowException) {
						$subMerchantPrice = '';
					}
				}
			}

			$out[] = [
				'id' => $id,
				'name' => $name,
				'category1' => $category1,
				'category2' => $category2,
				'itemType' => $itemType,
				'subMerchantKey' => $subMerchantKey,
				'subMerchantPrice' => $subMerchantPrice,
				'raw_minor' => $lineMinor,
			];
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $raw
	 */
	private static function resolveLineMinor(array $raw, Money $paidTotal): int
	{
		$rawQty = $raw['quantity'] ?? $raw['qty'] ?? 1;
		$qty = is_numeric($rawQty) ? max(1, (int) $rawQty) : 1;

		if (array_key_exists('price_minor', $raw) && is_numeric($raw['price_minor'])) {
			return (int) $raw['price_minor'];
		}
		if (array_key_exists('total_minor', $raw) && is_numeric($raw['total_minor'])) {
			return (int) $raw['total_minor'];
		}
		if (array_key_exists('amount_minor', $raw) && is_numeric($raw['amount_minor'])) {
			return (int) $raw['amount_minor'];
		}
		if (array_key_exists('unit_price_minor', $raw) && is_numeric($raw['unit_price_minor'])) {
			return (int) $raw['unit_price_minor'] * $qty;
		}

		$rawMajor = $raw['price'] ?? $raw['total'] ?? $raw['unit_price'] ?? null;
		if ((is_string($rawMajor) && trim($rawMajor) !== '') || is_int($rawMajor) || is_float($rawMajor)) {
			try {
				$fixed = DecimalMath::toFixed($rawMajor, $paidTotal->minorUnits, RoundingMode::HalfUp);
				$baseMinor = Money::fromMajor($fixed, $paidTotal->currency, $paidTotal->minorUnits)->amountMinor;
			} catch (\InvalidArgumentException|\OverflowException) {
				return 0;
			}

			return array_key_exists('unit_price', $raw) && !array_key_exists('price', $raw) && !array_key_exists('total', $raw)
				? $baseMinor * $qty
				: $baseMinor;
		}

		return 0;
	}

	/**
	 * Allocate `$paidTotal` across items using largest-remainder allocation while guaranteeing >= 1 minor per item.
	 *
	 * @param list<array{
	 *   id: string,
	 *   name: string,
	 *   category1: string,
	 *   category2: string,
	 *   itemType: string,
	 *   subMerchantKey: string,
	 *   subMerchantPrice: string,
	 *   raw_minor: int
	 * }> $items
	 * @return list<int>
	 */
	private static function allocatePositiveShares(Money $paidTotal, array $items): array
	{
		$count = count($items);
		$weights = [];
		$totalWeight = 0;
		foreach ($items as $item) {
			$w = max(0, $item['raw_minor']);
			$weights[] = $w;
			$totalWeight += $w;
		}
		if ($totalWeight <= 0) {
			$weights = array_fill(0, $count, 1);
		}

		$remainingMinor = $paidTotal->amountMinor - $count;
		if ($remainingMinor === 0) {
			return array_fill(0, $count, 1);
		}

		$pool = Money::fromMinor($remainingMinor, $paidTotal->currency, $paidTotal->minorUnits);
		$parts = $pool->allocate($weights);

		$result = [];
		foreach ($parts as $part) {
			$result[] = 1 + $part->amountMinor;
		}

		return $result;
	}

	private static function sanitizeText(string $value, string $fallback, int $maxLen): string
	{
		$clean = trim(preg_replace('/\s+/', ' ', $value) ?? '');
		if ($clean === '') {
			$clean = $fallback;
		}
		if ($clean === '') {
			return '';
		}

		return mb_strlen($clean, 'UTF-8') > $maxLen
			? mb_substr($clean, 0, $maxLen, 'UTF-8')
			: $clean;
	}
}
