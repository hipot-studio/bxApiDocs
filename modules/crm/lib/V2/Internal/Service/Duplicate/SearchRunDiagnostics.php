<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Main\Application;

final class SearchRunDiagnostics
{
	private static ?self $current = null;
	private static ?int $sampleRunId = null;
	private static array $sampledPairs = [];

	private array $operations = [];
	private array $values = [
		'valueRequestedIds' => 0,
		'valueUniqueIds' => 0,
		'valueRepeatedIds' => 0,
		'valueRows' => 0,
		'valueTextBytes' => 0,
		'valueFetchDurationMs' => 0.0,
		'valueHydrateDurationMs' => 0.0,
		'valueReuseDistanceSum' => 0,
		'valueReuseDistanceMax' => 0,
		'valueReuseDistanceUpTo100' => 0,
		'valueReuseDistanceUpTo1000' => 0,
		'valueReuseDistanceUpTo5000' => 0,
		'valueReuseDistanceOver5000' => 0,
	];
	private array $valueLastPosition = [];
	private array $valuePositionTree = [];
	private int $valuePosition = 0;
	private array $buckets = [
		'total' => 0,
		'rows' => 0,
		'single' => 0,
		'from2To10' => 0,
		'from11To50' => 0,
		'from51To200' => 0,
		'over200' => 0,
	];
	private array $pairs = [
		'candidates' => 0,
		'alreadyGrouped' => 0,
		'dismissed' => 0,
		'compared' => 0,
		'matched' => 0,
		'sampledCompared' => 0,
		'sampledRepeated' => 0,
	];

	private function __construct(private readonly int $runId)
	{
	}

	public static function start(int $runId): void
	{
		if (self::$sampleRunId !== $runId)
		{
			self::$sampleRunId = $runId;
			self::$sampledPairs = [];
		}

		if (function_exists('memory_reset_peak_usage'))
		{
			memory_reset_peak_usage();
		}

		self::$current = new self($runId);
	}

	public static function current(): ?self
	{
		return self::$current;
	}

	public static function finish(): ?array
	{
		$current = self::$current;
		self::$current = null;
		if ($current === null)
		{
			return null;
		}

		return [
			'runId' => $current->runId,
			'operations' => $current->operations,
			'values' => $current->values,
			'buckets' => $current->buckets,
			'pairs' => $current->pairs,
			'pairSampleDenominator' => 256,
			'memoryPeakBytes' => memory_get_peak_usage(true),
			'memoryEndBytes' => memory_get_usage(true),
		];
	}

	public function record(string $operation, int $startedAt, int $units = 0): void
	{
		$this->operations[$operation] ??= [
			'calls' => 0,
			'durationMs' => 0.0,
			'units' => 0,
			'sqlCount' => 0,
			'sqlTimeMs' => 0.0,
		];
		$this->operations[$operation]['calls']++;
		$this->operations[$operation]['durationMs'] += (hrtime(true) - $startedAt) / 1_000_000;
		$this->operations[$operation]['units'] += $units;
	}

	public function recordBucketStorage(string $operation, int $startedAt, int $units = 0): void
	{
		$this->record('bucketStorage.' . $operation, $startedAt, $units);
	}

	/** @param callable(): mixed $operation @param int|callable(mixed): int $units */
	public function scopedOperation(string $name, callable $operation, int|callable $units = 0): mixed
	{
		$connection = Application::getConnection();
		$tracker = $connection->getTracker();
		$ownsTracker = $tracker === null;
		if ($ownsTracker)
		{
			$tracker = $connection->startTracker(true);
		}
		else
		{
			$connection->startTracker();
		}

		$queryCount = $tracker->getCounter();
		$queryTime = $tracker->getTime();
		$startedAt = hrtime(true);
		$result = null;
		try
		{
			$result = $operation();
			return $result;
		}
		finally
		{
			try
			{
				$unitCount = is_callable($units) ? (int)$units($result) : $units;
				$this->record($name, $startedAt, $unitCount);
				$this->operations[$name]['sqlCount'] += max(0, $tracker->getCounter() - $queryCount);
				$this->operations[$name]['sqlTimeMs'] += max(0.0, $tracker->getTime() - $queryTime) * 1000;
			}
			finally
			{
				if ($ownsTracker)
				{
					$connection->stopTracker();
					$connection->setTracker(null);
				}
			}
		}
	}

	/** @param int[] $entityIds */
	public function observeValueRequest(array $entityIds): void
	{
		foreach ($entityIds as $entityId)
		{
			$this->values['valueRequestedIds']++;
			$previous = $this->valueLastPosition[$entityId] ?? null;
			if ($previous === null)
			{
				$this->values['valueUniqueIds']++;
			}
			else
			{
				$this->values['valueRepeatedIds']++;
				$distance = $this->valuePositionSum($this->valuePosition)
					- $this->valuePositionSum($previous);
				$this->values['valueReuseDistanceSum'] += $distance;
				$this->values['valueReuseDistanceMax'] = max(
					$this->values['valueReuseDistanceMax'],
					$distance,
				);
				$bucket = match (true)
				{
					$distance <= 100 => 'valueReuseDistanceUpTo100',
					$distance <= 1000 => 'valueReuseDistanceUpTo1000',
					$distance <= 5000 => 'valueReuseDistanceUpTo5000',
					default => 'valueReuseDistanceOver5000',
				};
				$this->values[$bucket]++;
				$this->changeValuePosition($previous, -1);
			}

			$this->valuePosition++;
			$this->valueLastPosition[$entityId] = $this->valuePosition;
			$this->changeValuePosition($this->valuePosition, 1);
		}
	}

	/** @param array<int, array<string, mixed>> $rows */
	public function observeValueRows(array $rows): void
	{
		$this->values['valueRows'] += count($rows);
		foreach ($rows as $row)
		{
			$this->values['valueTextBytes'] += strlen((string)$row['ORIGINAL_VALUE'])
				+ strlen((string)$row['NORMALIZED_VALUE']);
		}
	}

	public function recordValueFetch(int $startedAt): void
	{
		$this->values['valueFetchDurationMs'] += (hrtime(true) - $startedAt) / 1_000_000;
	}

	public function recordValueHydration(int $startedAt): void
	{
		$this->values['valueHydrateDurationMs'] += (hrtime(true) - $startedAt) / 1_000_000;
	}

	private function changeValuePosition(int $position, int $delta): void
	{
		while ($position <= 1_073_741_824)
		{
			$this->valuePositionTree[$position] = ($this->valuePositionTree[$position] ?? 0) + $delta;
			$position += $position & -$position;
		}
	}

	private function valuePositionSum(int $position): int
	{
		$sum = 0;
		while ($position > 0)
		{
			$sum += $this->valuePositionTree[$position] ?? 0;
			$position -= $position & -$position;
		}

		return $sum;
	}

	public function observeBucket(int $size): void
	{
		$this->buckets['total']++;
		$this->buckets['rows'] += $size;
		if ($size === 1)
		{
			$this->buckets['single']++;
		}
		elseif ($size <= 10)
		{
			$this->buckets['from2To10']++;
		}
		elseif ($size <= 50)
		{
			$this->buckets['from11To50']++;
		}
		elseif ($size <= 200)
		{
			$this->buckets['from51To200']++;
		}
		else
		{
			$this->buckets['over200']++;
		}
	}

	public function addPairs(int $candidates, int $alreadyGrouped, int $dismissed, int $compared, int $matched): void
	{
		$this->pairs['candidates'] += $candidates;
		$this->pairs['alreadyGrouped'] += $alreadyGrouped;
		$this->pairs['dismissed'] += $dismissed;
		$this->pairs['compared'] += $compared;
		$this->pairs['matched'] += $matched;
	}

	public function observeComparedPair(int $left, int $right): void
	{
		$key = $left . ':' . $right;
		if ((crc32($key) & 255) !== 0)
		{
			return;
		}

		$this->pairs['sampledCompared']++;
		if (isset(self::$sampledPairs[$key]))
		{
			$this->pairs['sampledRepeated']++;
		}
		else
		{
			self::$sampledPairs[$key] = true;
		}
	}
}
