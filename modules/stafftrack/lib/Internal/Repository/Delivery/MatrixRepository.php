<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Model\Delivery\MatrixTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\MatrixProjectionCache;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\StoredMatrix;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\WithTravelMode;

/**
 * The travel matrices of the dates (PRD Р2): a row of a date keeps its places, the time and the meters between them in
 * the order of the places, and the moment the background retry of the date holds it till. A row with no places only
 * holds the retry of a date that has no matrix yet.
 *
 * @phpstan-type DecodedMatrix array{
 *     keys: array<string, int>,
 *     places: array<string, array{lat: float, lon: float, snap: ?float}>,
 *     seconds: array,
 *     meters: array,
 *     ways?: array<string, bool>,
 * }
 *
 * The repository neither validates nor opens a transaction. The writes of a date go under its lock ({@see lock()}).
 */
class MatrixRepository
{
	use WithTravelMode;

	public const STATUS_READY = 'ready';
	public const STATUS_EMPTY = 'empty';

	/** Seconds an operation waits for the matrix of a date another one writes: a write takes a moment. */
	private const LOCK_TIMEOUT = 1;
	/** The lock has a connection of its own: MySQL 5.6 keeps one named lock per session, the runs hold theirs. */
	private const LOCK_CONNECTION_NAME = 'stafftrack_delivery_matrix_lock';
	private const MODULE_ID = 'stafftrack';
	private const DATE_FORMAT = 'Y-m-d';
	private const STORED_DATE_BATCH = 1000;
	private const STORED_READ_LIMIT = 8;

	/**
	 * @return StoredMatrix|null null when the date has no matrix or its row does not decode
	 */
	public function get(Date $date): ?StoredMatrix
	{
		$row = $this->readRow($date);

		return $row === null ? null : $this->present($date, $row);
	}

	/**
	 * @param list<string> $modes
	 * @param list<string>|null $requiredPlaces only versions with every required place
	 * @return array<string, string> content version by profile, without transferring the matrix cells
	 */
	public function versions(Date $date, array $modes, ?array $requiredPlaces = null): array
	{
		$select = $requiredPlaces === null ? ['PROFILE', 'CONTENT_VERSION'] : ['PROFILE', 'CONTENT_VERSION', 'PLACES'];
		$rows = MatrixTable::query()
			->setSelect($select)
			->registerRuntimeField(new ExpressionField('CONTENT_VERSION', 'CONCAT(MD5(%s), MD5(%s), MD5(%s))', [
				'PLACES',
				'SECONDS',
				'METERS',
			]))
			->where('RUN_DATE', $date)
			->whereIn('PROFILE', $modes)
			->fetchAll()
		;
		if ($requiredPlaces !== null)
		{
			$rows = array_filter($rows, function (array $row) use ($requiredPlaces): bool {
				$keys = array_column($this->decode($row['PLACES']), 'key');

				return $keys !== [] && array_diff($requiredPlaces, $keys) === [];
			});
		}

		return array_column($rows, 'CONTENT_VERSION', 'PROFILE');
	}

	/**
	 * @param list<string>|null $placeKeys null reads every matrix cell
	 * @return array{matrix: ?StoredMatrix, version: string}|null
	 */
	public function getVersionedForPlaces(Date $date, ?array $placeKeys): ?array
	{
		$selected = $placeKeys === null ? null : array_fill_keys($placeKeys, true);
		$cache = $selected === null ? null : new MatrixProjectionCache($date, $this->mode);
		if ($cache !== null)
		{
			$version = $this->versions($date, [$this->mode])[$this->mode] ?? null;
			if ($version !== null)
			{
				$cached = $cache->read($version, $selected);
				if ($cached !== null)
				{
					return ['matrix' => $this->project($cached, $selected), 'version' => $version];
				}
			}
		}

		$row = $this->readRow($date);
		if ($row === null)
		{
			return null;
		}

		$version = $this->versionOf($row);
		$data = $this->decodeRow($date, $row);
		if ($cache !== null && $data !== null)
		{
			$data['ways'] = $this->ways($data['seconds'], $data['keys']);
			$cache->write($version, $data);
		}

		return ['matrix' => $data === null ? null : $this->project($data, $selected), 'version' => $version];
	}

	/** @param array{PLACES: string, SECONDS: string, METERS: string} $row */
	private function versionOf(array $row): string
	{
		return md5($row['PLACES']) . md5($row['SECONDS']) . md5($row['METERS']);
	}

	/** @return array{PLACES: string, SECONDS: string, METERS: string}|null */
	private function readRow(Date $date): ?array
	{
		$row = MatrixTable::query()
			->setSelect(['PLACES', 'SECONDS', 'METERS'])
			->where('RUN_DATE', $date)
			->where('PROFILE', $this->mode)
			->fetch()
		;

		if (
			!is_string($row['PLACES'] ?? null)
			|| !is_string($row['SECONDS'] ?? null)
			|| !is_string($row['METERS'] ?? null)
		)
		{
			return null;
		}

		return ['PLACES' => $row['PLACES'], 'SECONDS' => $row['SECONDS'], 'METERS' => $row['METERS']];
	}

	/**
	 * Reads stored matrices without buffering the entire requested period.
	 *
	 * @param list<Date> $dates
	 * @return \Generator<string, StoredMatrix> by date
	 */
	public function eachStoredForDates(array $dates): \Generator
	{
		foreach (array_chunk($dates, self::STORED_DATE_BATCH) as $batch)
		{
			$lastDate = null;
			do
			{
				$query = MatrixTable::query()
					->setSelect(['RUN_DATE', 'PLACES', 'SECONDS', 'METERS'])
					->whereIn('RUN_DATE', $batch)
					->where('PROFILE', $this->mode)
					->setOrder(['RUN_DATE' => 'ASC'])
					->setLimit(self::STORED_READ_LIMIT)
				;
				if ($lastDate !== null)
				{
					$query->where('RUN_DATE', '>', $lastDate);
				}

				$count = 0;
				$rows = $query->exec();
				while ($row = $rows->fetch())
				{
					$count++;
					$lastDate = $row['RUN_DATE'];
					$matrix = $this->present($lastDate, $row);
					if ($matrix !== null)
					{
						yield $lastDate->format(self::DATE_FORMAT) => $matrix;
					}
				}
			}
			while ($count === self::STORED_READ_LIMIT);
		}
	}

	/**
	 * Replaces the matrix of the date; the retry it holds stays.
	 *
	 * @return string the version of the stored content
	 * @throws PersistenceException
	 */
	public function save(Date $date, StoredMatrix $matrix): string
	{
		$keys = array_keys($matrix->places);
		$places = [];
		$seconds = [];
		$meters = [];
		foreach ($keys as $from)
		{
			$place = $matrix->places[$from];
			$places[] = ['key' => $from, 'lat' => $place['lat'], 'lon' => $place['lon'], 'snap' => $place['snap']];
			$secondsRow = [];
			$metersRow = [];
			foreach ($keys as $to)
			{
				$secondsRow[] = $matrix->seconds[$from][$to] ?? null;
				$metersRow[] = $matrix->meters[$from][$to] ?? null;
			}
			$seconds[] = $secondsRow;
			$meters[] = $metersRow;
		}

		$row = [
			'PLACES' => Json::encode($places),
			'SECONDS' => Json::encode($seconds),
			'METERS' => Json::encode($meters),
			'STATUS' => $keys === [] ? self::STATUS_EMPTY : self::STATUS_READY,
		];
		$this->write($date, $row);

		return $this->versionOf($row);
	}

	public function retryUntil(Date $date): ?DateTime
	{
		$row = MatrixTable::query()
			->setSelect(['RETRY_UNTIL'])
			->where('RUN_DATE', $date)
			->where('PROFILE', $this->mode)
			->fetch()
		;
		$until = is_array($row) ? $row['RETRY_UNTIL'] : null;

		return $until instanceof DateTime ? $until : null;
	}

	/**
	 * Holds the date for its background retry till the moment; the matrix of the date stays.
	 *
	 * @throws PersistenceException
	 */
	public function setRetryUntil(Date $date, DateTime $until): void
	{
		$this->write($date, ['RETRY_UNTIL' => $until]);
	}

	/**
	 * @return int the matrices deleted
	 */
	public function deleteBefore(Date $date): int
	{
		$connection = $this->connection();
		$connection->queryExecute(
			'DELETE FROM ' . MatrixTable::getTableName()
			. ' WHERE RUN_DATE < ' . $connection->getSqlHelper()->convertToDbDate($date),
		);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * A named lock of the matrix of a date, taken to write it. It belongs to the database, so it holds between the
	 * nodes of a portal, and to a connection of its own, so it does not let the lock of the runs go.
	 *
	 * @return bool false when another operation writes the matrix of the date longer than the wait allows
	 */
	public function lock(Date $date): bool
	{
		return $this->lockConnection()->lock($this->lockName($date), self::LOCK_TIMEOUT);
	}

	public function tryLock(Date $date): bool
	{
		return $this->lockConnection()->lock($this->lockName($date), 0);
	}

	public function unlock(Date $date): void
	{
		$this->lockConnection()->unlock($this->lockName($date));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws PersistenceException
	 */
	private function write(Date $date, array $fields): void
	{
		$row = MatrixTable::query()
			->setSelect(['ID'])
			->where('RUN_DATE', $date)
			->where('PROFILE', $this->mode)
			->fetch()
		;
		$fields['DATE_UPDATE'] = new DateTime();
		if (is_array($row))
		{
			$this->check(MatrixTable::update((int)$row['ID'], $fields), 'update the matrix of a date');

			return;
		}

		$empty = Json::encode([]);
		$this->check(
			MatrixTable::add($fields + [
				'RUN_DATE' => $date,
				'PROFILE' => $this->mode,
				'PLACES' => $empty,
				'SECONDS' => $empty,
				'METERS' => $empty,
				'STATUS' => self::STATUS_EMPTY,
			]),
			'add the matrix of a date',
		);
	}

	/** @param array<string, mixed> $row */
	private function present(Date $date, array $row): ?StoredMatrix
	{
		$data = $this->decodeRow($date, $row);

		return $data === null ? null : $this->project($data, null);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return DecodedMatrix|null
	 */
	private function decodeRow(Date $date, array $row): ?array
	{
		$places = $this->decode($row['PLACES'] ?? null);
		$seconds = $this->decode($row['SECONDS'] ?? null);
		$meters = $this->decode($row['METERS'] ?? null);
		if ($places === [])
		{
			return null;
		}

		$count = count($places);
		if (
			!array_is_list($places)
			|| !$this->isSquare($seconds, $count)
			|| !$this->isSquare($meters, $count)
		)
		{
			return $this->broken($date);
		}

		$keys = [];
		$placesByKey = [];
		foreach ($places as $index => $place)
		{
			if (
				!is_array($place)
				|| !is_string($place['key'] ?? null)
				|| !is_numeric($place['lat'] ?? null)
				|| !is_numeric($place['lon'] ?? null)
			)
			{
				return $this->broken($date);
			}

			$snap = $place['snap'] ?? null;
			$keys[$place['key']] = $index;
			$placesByKey[$place['key']] = [
				'lat' => (float)$place['lat'],
				'lon' => (float)$place['lon'],
				'snap' => is_numeric($snap) ? (float)$snap : null,
			];
		}

		return ['keys' => $keys, 'places' => $placesByKey, 'seconds' => $seconds, 'meters' => $meters];
	}

	/**
	 * @param DecodedMatrix $data
	 * @param array<string, true>|null $selected
	 */
	private function project(array $data, ?array $selected): StoredMatrix
	{
		['keys' => $keys, 'places' => $placesByKey, 'seconds' => $seconds, 'meters' => $meters] = $data;
		$secondsByKey = $metersByKey = array_fill_keys(array_keys($keys), []);
		$waysByPlace = [];
		$included = $selected === null ? $keys : array_intersect_key($keys, $selected);
		foreach ($included as $from => $i)
		{
			if ($selected !== null)
			{
				$waysByPlace[$from] = $data['ways'][$from] ?? $this->hasWay($seconds, $i, $keys);
			}
			foreach ($included as $to => $j)
			{
				$secondsByKey[$from][$to] = is_numeric($seconds[$i][$j]) ? (int)$seconds[$i][$j] : null;
				$metersByKey[$from][$to] = is_numeric($meters[$i][$j]) ? (int)$meters[$i][$j] : null;
			}
		}

		return new StoredMatrix($placesByKey, $secondsByKey, $metersByKey, $waysByPlace);
	}

	/**
	 * @param array<string, int> $keys
	 * @return array<string, bool>
	 */
	private function ways(array $seconds, array $keys): array
	{
		return array_map(fn (int $index): bool => $this->hasWay($seconds, $index, $keys), $keys);
	}

	/** @param array<string, int> $keys */
	private function hasWay(array $seconds, int $index, array $keys): bool
	{
		foreach ($keys as $other)
		{
			if ($index !== $other && (is_numeric($seconds[$index][$other]) || is_numeric($seconds[$other][$index])))
			{
				return true;
			}
		}

		return count($keys) === 1;
	}

	/**
	 * @return array<mixed>
	 */
	private function decode(mixed $json): array
	{
		if (!is_string($json))
		{
			return [];
		}

		try
		{
			$value = Json::decode($json);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($value) ? $value : [];
	}

	/**
	 * @param array<mixed> $values
	 */
	private function isSquare(array $values, int $count): bool
	{
		if (!array_is_list($values) || count($values) !== $count)
		{
			return false;
		}

		foreach ($values as $row)
		{
			if (!is_array($row) || !array_is_list($row) || count($row) !== $count)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * A matrix that does not decode is asked anew: its places are not logged.
	 */
	private function broken(Date $date): null
	{
		AddMessage2Log(
			'MatrixRepository: the matrix of ' . $date->format(self::DATE_FORMAT) . ' does not decode',
			self::MODULE_ID,
		);

		return null;
	}

	private function lockName(Date $date): string
	{
		return 'stafftrack.delivery.matrix.' . $date->format(self::DATE_FORMAT) . '.' . $this->mode;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}

	private function lockConnection(): Connection
	{
		$pool = Application::getInstance()->getConnectionPool();
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::LOCK_CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::LOCK_CONNECTION_NAME)
		;

		return $connection;
	}

	/**
	 * @throws PersistenceException
	 */
	private function check(Result $result, string $action): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot ' . $action . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}
	}
}
