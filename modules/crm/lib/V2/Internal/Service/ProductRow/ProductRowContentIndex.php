<?php

namespace Bitrix\Crm\V2\Internal\Service\ProductRow;

/**
 * Groups product row snapshots by content, so that a lookup compares a row only with rows that may equal it.
 *
 * The comparer matches a field when it is set on both sides and the values are loosely equal (==), or when it is
 * set on neither side. Every such pair of values gets the same key part, so different keys prove that rows differ,
 * while rows with the same key still have to be compared.
 *
 * @internal
 */
final class ProductRowContentIndex
{
	private const KEY_FIELDS = ['PRICE', 'PRODUCT_NAME', 'QUANTITY', 'SORT'];

	/** @var list<array> */
	private array $snapshots = [];
	/** @var list<string|null> */
	private array $keys = [];
	/** @var array<int, array<string, list<int>>> group => key => occurrences */
	private array $buckets = [];
	/** @var array<int, list<int>> group => occurrences without a key */
	private array $unkeyed = [];
	/** @var array<int, array<int, true>> */
	private array $members = [];
	/** @var array<int, array<string, int>> */
	private array $positions = [];

	public function add(array $snapshot): int
	{
		$this->snapshots[] = $snapshot;
		$this->keys[] = self::getKey($snapshot);

		return count($this->snapshots) - 1;
	}

	public function getSnapshot(int $occurrence): array
	{
		return $this->snapshots[$occurrence];
	}

	public function join(int $group, int $occurrence): void
	{
		$this->members[$group][$occurrence] = true;
		$key = $this->keys[$occurrence];
		if ($key === null)
		{
			$this->unkeyed[$group][] = $occurrence;
		}
		else
		{
			$this->buckets[$group][$key][] = $occurrence;
		}
	}

	public function hasMembers(int $group): bool
	{
		return !empty($this->members[$group]);
	}

	/**
	 * Snapshots of the group members that may equal the occurrence.
	 *
	 * @return \Generator<array>
	 */
	public function getCandidates(int $group, int $occurrence): \Generator
	{
		foreach ($this->getCandidateOccurrences($group, $occurrence) as $snapshot)
		{
			yield $snapshot;
		}
	}

	public function leave(int $group, int $occurrence): void
	{
		unset($this->members[$group][$occurrence]);
	}

	/** @return \Generator<int, array> */
	public function getCandidateOccurrences(int $group, int $occurrence): \Generator
	{
		$key = $this->keys[$occurrence];
		if ($key === null)
		{
			foreach ($this->members[$group] ?? [] as $candidate => $_)
			{
				yield $candidate => $this->snapshots[$candidate];
			}

			return;
		}

		$keyed = $this->getAvailableBucket($group, $key);
		$unkeyed = $this->getAvailableBucket($group, null);
		while ($keyed->valid() || $unkeyed->valid())
		{
			$queue = !$unkeyed->valid() || ($keyed->valid() && $keyed->current() < $unkeyed->current())
				? $keyed : $unkeyed;
			$candidate = $queue->current();

			yield $candidate => $this->snapshots[$candidate];

			$queue->next();
		}
	}

	/** @return \Generator<int> */
	private function getAvailableBucket(int $group, ?string $key): \Generator
	{
		$bucket = $key === null ? ($this->unkeyed[$group] ?? []) : ($this->buckets[$group][$key] ?? []);
		$position = $this->positions[$group][$key ?? ''] ?? 0;
		$count = count($bucket);
		while ($position < $count && !isset($this->members[$group][$bucket[$position]]))
		{
			$position++;
		}
		$this->positions[$group][$key ?? ''] = $position;
		for (; $position < $count; $position++)
		{
			$candidate = $bucket[$position];
			if (isset($this->members[$group][$candidate]))
			{
				yield $candidate;
			}
		}
	}

	private static function getKey(array $snapshot): ?string
	{
		$key = '';
		foreach (self::KEY_FIELDS as $name)
		{
			$part = self::getKeyPart($snapshot[$name] ?? null);
			if ($part === null)
			{
				return null;
			}
			$key .= $part;
		}

		return $key;
	}

	/**
	 * Numbers and numeric strings are loosely equal by numeric value, other strings only to the same string.
	 * Booleans, objects and infinite numbers may be loosely equal to values of several parts, so they get none.
	 */
	private static function getKeyPart(mixed $value): ?string
	{
		if ($value === null)
		{
			return 'n;';
		}

		if (is_string($value) && !is_numeric($value))
		{
			return 's' . hash('xxh128', $value) . ';';
		}

		if (is_int($value) || is_string($value) || (is_float($value) && is_finite($value)))
		{
			$number = (float)$value;

			// -0.0 == 0.0, but their binary forms differ
			return 'f' . bin2hex(pack('E', $number == 0 ? 0.0 : $number)) . ';';
		}

		return null;
	}
}
