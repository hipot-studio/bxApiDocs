<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\BaseType;
use Bitrix\Bizproc\BaseType\Value\UserIterator;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\LastValues\Dto\CapturedValue;
use Bitrix\Main\Web\Json;

final class TraceValueNormalizer
{
	/**
	 * The depth Json::encode() accepts: a deeper array, a marker of an unsupported leaf included, cannot be stored.
	 */
	private const MAX_ARRAY_DEPTH = 512;

	public function __construct(private readonly int $valueLimit = 1024)
	{
	}

	public function capture(
		mixed $value,
		string $type,
		bool $multiple = false,
		string $mode = 'trace',
	): ?CapturedValue
	{
		if ($mode !== 'trace' && $mode !== 'lastValues')
		{
			throw new \InvalidArgumentException('Unknown capture mode');
		}

		if ($value instanceof UserIterator)
		{
			return $this->captureUserIterator($value, $mode);
		}

		if ($this->isEmptyValue($value))
		{
			return null;
		}

		return $multiple
			? $this->captureCollection($value, $type, $mode)
			: $this->captureSingleValue($value, $type, $mode);
	}

	public function normalizeMap(array $values): array
	{
		$cache = [];
		[$normalized] = $this->normalizeMapValues($values, 1, [], $cache);

		return $normalized;
	}

	private function normalizeMapValues(array $values, int $depth, array $referencePath, array &$cache): array
	{
		if ($depth > self::MAX_ARRAY_DEPTH)
		{
			throw new \InvalidArgumentException('Trace array exceeds maximum nesting depth');
		}

		$normalized = [];
		$height = 1;
		$descendantIds = [];
		foreach ($values as $key => $value)
		{
			if (is_array($value))
			{
				$referenceId = \ReflectionReference::fromArrayElement($values, $key)?->getId();
				$childPath = $this->appendReferenceId($referenceId, $referencePath);
				$childDepth = $depth + 1;
				if ($referenceId !== null && isset($cache[$referenceId]))
				{
					[$childValue, $childHeight, $childIds] = $cache[$referenceId];
					if ($childDepth + $childHeight - 1 > self::MAX_ARRAY_DEPTH)
					{
						throw new \InvalidArgumentException('Trace array exceeds maximum nesting depth');
					}

					foreach ($childIds as $childId => $_)
					{
						if (isset($childPath[$childId]))
						{
							throw new \InvalidArgumentException('Trace array contains a reference cycle');
						}
					}
				}
				else
				{
					[$childValue, $childHeight, $childIds] = $this->normalizeMapValues(
						$value,
						$childDepth,
						$childPath,
						$cache,
					);
					if ($referenceId !== null)
					{
						$cache[$referenceId] = [$childValue, $childHeight, $childIds];
					}
				}

				$normalized[$key] = $childValue;
				$height = max($height, $childHeight + 1);
				if ($referenceId !== null)
				{
					$descendantIds[$referenceId] = true;
				}
				foreach ($childIds as $childId => $_)
				{
					$descendantIds[$childId] = true;
				}

				continue;
			}

			if ($value instanceof UserIterator)
			{
				$normalized[$key] = $this->captureUserIterator($value, 'trace')->value;
				$height = max($height, 2);

				continue;
			}

			if (is_string($value))
			{
				[$normalizedValue] = $this->truncateScalar($value, 'trace');
				$normalized[$key] = $normalizedValue;

				continue;
			}

			$leaf = $this->normalizeLeaf($value, 'trace');
			if (is_array($leaf))
			{
				// the marker is one more level of the encoded map
				if ($depth >= self::MAX_ARRAY_DEPTH)
				{
					throw new \InvalidArgumentException('Trace array exceeds maximum nesting depth');
				}

				$height = max($height, 2);
			}

			$normalized[$key] = $leaf;
		}

		return [$normalized, $height, $descendantIds];
	}

	/**
	 * Emptiness for the capture: null, an empty string and a collection of those produce nothing, while false is
	 * a value the run did produce. CBPHelper::isEmptyValue() cannot be reused here: it counts false as empty on
	 * purpose and the engine relies on that.
	 */
	private function isEmptyValue(mixed $value): bool
	{
		if (is_array($value))
		{
			return array_filter($value, static fn($item) => $item !== null && $item !== '') === [];
		}

		return $value === null || $value === '';
	}

	/**
	 * A chain of employees is one value of its own type whatever multiplicity the field claims: its print, line by
	 * line - the rules, then the steps given out. The print computes no step, so a read of the journal never
	 * moves the chain. Lines past the value limit are dropped whole.
	 */
	private function captureUserIterator(UserIterator $value, string $mode): CapturedValue
	{
		$lines = [];
		$size = 0;
		$truncated = false;
		foreach (BaseType\UserIterator::printLines($value) as $line)
		{
			[$line, $lineTruncated] = $this->truncateScalar($line, $mode);
			if ($lines !== [] && $size + strlen($line) > $this->valueLimit)
			{
				$truncated = true;

				break;
			}

			$lines[] = $line;
			$size += strlen($line);
			$truncated = $truncated || $lineTruncated;
		}

		return new CapturedValue($lines, FieldType::USER_ITERATOR, false, $truncated);
	}

	private function captureSingleValue(mixed $value, string $type, string $mode): ?CapturedValue
	{
		// an array in a single-valued field (a document id, for one) is kept as one scalar value in lastValues
		// mode; trace mode walks it as a collection, because stringifying would call __toString of its objects
		if ($mode === 'trace' && is_array($value))
		{
			return $this->captureCollection($value, $type, $mode);
		}

		$scalar = is_array($value)
			? \CBPHelper::stringify($value)
			: $this->normalizeLeaf($value, $mode);

		if ($scalar === null || $scalar === '')
		{
			return null;
		}

		[$scalar, $truncated] = $this->truncateScalar($scalar, $mode);

		return new CapturedValue($scalar, $type, false, $truncated);
	}

	/**
	 * Keeps the prefix of the collection that fits the value limit. A multiple document value in lastValues mode
	 * is counted and stored by documents: an item is one document identifier and it stays whole, because an
	 * identifier taken apart addresses nothing and the editor reads the identifiers of the snapshot as they are.
	 * The limit is applied on the boundaries of the items only.
	 */
	private function captureCollection(mixed $value, string $type, string $mode): ?CapturedValue
	{
		$isDocumentCollection = $mode === 'lastValues' && $type === FieldType::DOCUMENT;
		$items = $isDocumentCollection
			? $this->enumerateDocumentIds($value)
			: $this->enumerateItems($value, $mode, 1, []);

		return $this->captureCollectionItems($items, $type, $mode, $isDocumentCollection);
	}

	/** Appends actual map entries while retaining only the normalized prefix that fits this capture's limit. */
	public function appendCollectionValue(?CapturedValue $prefix, mixed $value, string $type): ?CapturedValue
	{
		if ($prefix !== null && (!$prefix->multiple || $prefix->type !== $type || !is_array($prefix->value)))
		{
			throw new \InvalidArgumentException('Invalid trace collection prefix');
		}

		return $this->captureCollectionItems(
			$this->enumerateItems($value, 'trace', 1, []),
			$type,
			'trace',
			false,
			$prefix,
		);
	}

	private function captureCollectionItems(
		iterable $items,
		string $type,
		string $mode,
		bool $isDocumentCollection,
		?CapturedValue $prefix = null,
	): ?CapturedValue
	{
		$kept = $prefix?->value ?? [];
		$size = array_sum(array_map(fn($item) => $this->measure($item, $isDocumentCollection), $kept));
		$truncated = $prefix?->truncated ?? false;
		$totalCount = $prefix?->totalCount ?? 0;
		$limitReached = $truncated;

		foreach ($items as $item)
		{
			++$totalCount;

			if ($limitReached)
			{
				continue;
			}

			$itemSize = $this->measure($item, $isDocumentCollection);
			if ($kept !== [] && $size + $itemSize > $this->valueLimit)
			{
				$truncated = true;
				$limitReached = true;

				continue;
			}

			if ($mode === 'trace' && $kept === [] && !is_string($item) && $itemSize > $this->valueLimit)
			{
				$truncated = true;
				$limitReached = true;

				continue;
			}

			if (!$isDocumentCollection)
			{
				[$item, $itemTruncated] = $this->truncateScalar($item, $mode);
				$truncated = $truncated || $itemTruncated;
			}

			$kept[] = $item;
			$size += $this->measure($item, $isDocumentCollection);
		}

		if ($kept === [])
		{
			return null;
		}

		// totalCount is the number of items before the cut by the limit, so the walk goes on after the limit is
		// reached: lastValues counts only the items with a representation (DTO-01), trace counts the markers too
		return new CapturedValue($kept, $type, true, $truncated, $totalCount);
	}

	/**
	 * Yields the leaves of a collection in the order CBPHelper::flatten() lays them out: any depth, keys dropped,
	 * a value that is not an array is a collection of one. Streaming instead of flattening keeps the memory of the
	 * capture at the items the capture keeps, not at the size of the collection the run produced.
	 *
	 * @return \Generator<string|int|float|bool|array>
	 */
	private function enumerateItems(mixed $value, string $mode, int $depth, array $referencePath): \Generator
	{
		if (is_array($value))
		{
			if ($depth > self::MAX_ARRAY_DEPTH)
			{
				throw new \InvalidArgumentException('Trace array exceeds maximum nesting depth');
			}

			foreach ($value as $key => $item)
			{
				$childPath = is_array($item)
					? $this->appendReferenceId(
						\ReflectionReference::fromArrayElement($value, $key)?->getId(),
						$referencePath,
					)
					: $referencePath;
				foreach ($this->enumerateItems($item, $mode, $depth + 1, $childPath) as $leaf)
				{
					yield $leaf;
				}
			}

			return;
		}

		$leaf = $this->normalizeLeaf($value, $mode);
		if ($leaf !== null && $leaf !== '')
		{
			yield $leaf;
		}
	}

	private function appendReferenceId(?string $id, array $referencePath): array
	{
		if ($id !== null)
		{
			if (isset($referencePath[$id]))
			{
				throw new \InvalidArgumentException('Trace array contains a reference cycle');
			}

			$referencePath[$id] = true;
		}

		return $referencePath;
	}

	/**
	 * Yields the document identifiers of a multiple document value, one per document: a top level item is one
	 * identifier whatever its shape, and nothing below it is walked.
	 *
	 * @return \Generator<array|string|int|float|bool>
	 */
	private function enumerateDocumentIds(mixed $value): \Generator
	{
		foreach (is_array($value) ? $value : [$value] as $item)
		{
			if (is_array($item))
			{
				if ($item !== [])
				{
					// keys are dropped so the identifier is stored as a list, the shape the editor reads
					yield array_values($item);
				}

				continue;
			}

			$scalar = $this->normalizeLeaf($item, 'lastValues');
			if ($scalar !== null && $scalar !== '')
			{
				yield $scalar;
			}
		}
	}

	/**
	 * lastValues keeps scalars and string representations and skips the rest; trace keeps JSON representable
	 * scalars and puts a marker in place of anything else without calling __toString().
	 */
	private function normalizeLeaf(mixed $value, string $mode): string|int|float|bool|array|null
	{
		if ($value === null || $value === '')
		{
			return null;
		}

		if ($mode === 'lastValues')
		{
			if (is_scalar($value))
			{
				return $value;
			}

			return \CBPHelper::hasStringRepresentation($value) ? (string)$value : null;
		}

		if (is_scalar($value) && (!is_float($value) || is_finite($value)))
		{
			return $value;
		}

		return ['unserializable' => true, 'type' => get_debug_type($value)];
	}

	/**
	 * @return array{string|int|float|bool|array, bool} value and the truncation flag
	 */
	private function truncateScalar(string|int|float|bool|array $value, string $mode): array
	{
		if (!is_string($value) || strlen($value) <= $this->valueLimit)
		{
			return [$value, false];
		}

		$prefix = $mode === 'trace'
			? mb_strcut($value, 0, $this->valueLimit, 'UTF-8')
			: mb_strcut($value, 0, $this->valueLimit);

		return [$prefix, true];
	}

	/**
	 * A document identifier and a marker have no scalar length of their own and are stored encoded, so the encoded
	 * length is what the value limit is spent on.
	 */
	private function measure(string|int|float|bool|array $value, bool $documentId): int
	{
		return $documentId || is_array($value)
			? strlen(Json::encode($value))
			: strlen((string)$value);
	}
}
