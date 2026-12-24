<?php

namespace Bitrix\StaffTrack\Internal\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Model\EO_Office_Query;
use Bitrix\StaffTrack\Internal\Model\Office;
use Bitrix\StaffTrack\Internal\Model\OfficeTable;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeCardVersion;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeNetworkMatcher;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeScope;
use Bitrix\StaffTrack\Internal\Service\Office\StoredOfficeAddress;

/**
 * Storage of the office card. Rights, transactions and the fields of an update - DATE_UPDATE and
 * UPDATED_BY among them - belong to the command calling this, not here. The name of the lock of an
 * office is of the storage and lives here; who takes it and around what is again up to the caller.
 */
class OfficeRepository
{
	public const MAX_NETWORKS = 50;
	public const ERROR_NETWORKS_STORAGE = 'STAFFTRACK_OFFICE_NETWORK_STORAGE';

	private const OFFICE_ZONE_BATCH_SIZE = 128;

	/** How long an operation waits for the office it needs, in seconds. */
	private const LOCK_TIMEOUT = 5;

	/** The map another request is already taking is not waited for. */
	private const SNAPSHOT_LOCK_TIMEOUT = 0;

	public function getById(int $id): ?Office
	{
		return OfficeTable::query()
			->setSelect(['*'])
			->where('ID', $id)
			->fetchObject()
		;
	}

	public function findStoredAddress(int $id): ?StoredOfficeAddress
	{
		$office = OfficeTable::query()
			->setSelect(['ADDRESS', 'LATITUDE', 'LONGITUDE'])
			->where('ID', $id)
			->fetchObject()
		;

		return $office === null ? null : StoredOfficeAddress::fromOffice($office);
	}

	public function findCardVersion(int $id): ?string
	{
		$office = OfficeTable::query()
			->setSelect([
				'TITLE',
				'LATITUDE',
				'LONGITUDE',
				'GEO_RADIUS',
				'ADDRESS',
				'WORK_TIME_FROM',
				'WORK_TIME_TO',
				'DESCRIPTION',
				'OFFICE_MANAGER_ID',
				'WORK_DAYS',
			])
			->where('ID', $id)
			->fetchObject()
		;

		return $office === null ? null : OfficeCardVersion::versionOf($office);
	}

	/**
	 * Read anew on every call: a right decided by it in the same request as a write has to see the write.
	 *
	 * @return int|null Null when the office is gone or has no office manager.
	 */
	public function findOfficeManagerId(int $id): ?int
	{
		$row = OfficeTable::query()
			->setSelect(['OFFICE_MANAGER_ID'])
			->where('ID', $id)
			->exec()
			->fetch()
		;

		$officeManagerId = (int)($row['OFFICE_MANAGER_ID'] ?? 0);

		return $officeManagerId > 0 ? $officeManagerId : null;
	}

	/**
	 * @return int[] The offices the person is the office manager of, ascending, read by the index of the column.
	 */
	public function getIdsByOfficeManagerId(int $userId): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$rows = OfficeTable::query()
			->setSelect(['ID'])
			->where('OFFICE_MANAGER_ID', $userId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map(static fn (array $row): int => (int)$row['ID'], $rows);
	}

	/**
	 * The whole directory, alphabetically; the identifier settles the order of offices sharing a title.
	 *
	 * @return Office[]
	 */
	public function getList(): array
	{
		return OfficeTable::query()
			->setSelect(['*'])
			->setOrder(['TITLE' => 'ASC', 'ID' => 'ASC'])
			->fetchCollection()
			->getAll()
		;
	}

	/**
	 * @return Office[]
	 */
	public function getPage(int $limit, int $offset, string $titleQuery = ''): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$query = OfficeTable::query()
			->setSelect(['*'])
			->setOrder(['TITLE' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
			->setOffset(max(0, $offset))
		;

		if ($titleQuery !== '')
		{
			$query->whereLike('TITLE', $this->containsPattern($titleQuery));
		}

		return $query->fetchCollection()->getAll();
	}

	/**
	 * @return Office[]
	 */
	public function getListLimited(int $limit, ?OfficeScope $scope = null): array
	{
		if ($scope?->isEmpty())
		{
			return [];
		}

		return $this->applyScope($this->getSelectorQuery(), $scope)
			->setLimit($limit)
			->fetchCollection()
			->getAll()
		;
	}

	/**
	 * @return Office[]
	 */
	public function findByTitleSubstring(string $query, int $limit, ?OfficeScope $scope = null): array
	{
		if ($scope?->isEmpty())
		{
			return [];
		}

		return $this->applyScope($this->getSelectorQuery(), $scope)
			->whereLike('TITLE', $this->containsPattern($query))
			->setLimit($limit)
			->fetchCollection()
			->getAll()
		;
	}

	private function containsPattern(string $query): string
	{
		return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
	}

	public function hasAnyInScope(OfficeScope $scope, int $excludedOfficeId = 0): bool
	{
		if ($scope->isEmpty())
		{
			return false;
		}

		$query = $this->applyScope(OfficeTable::query(), $scope)
			->setSelect(['ID'])
			->setLimit(1)
		;

		if ($excludedOfficeId > 0)
		{
			$query->whereNot('ID', $excludedOfficeId);
		}

		return $query->fetch() !== false;
	}

	/**
	 * @param int[] $ids
	 * @return Office[]
	 */
	public function getByIds(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
		if (empty($ids))
		{
			return [];
		}

		return $this->getSelectorQuery()
			->whereIn('ID', $ids)
			->fetchCollection()
			->getAll()
		;
	}

	/**
	 * @return array<int, string>
	 */
	public function getAllTitles(): array
	{
		$rows = OfficeTable::query()
			->setSelect(['ID', 'TITLE'])
			->setOrder(['TITLE' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;

		$titles = [];
		foreach ($rows as $row)
		{
			$titles[(int)$row['ID']] = (string)$row['TITLE'];
		}

		return $titles;
	}

	/**
	 * @param int[] $ids
	 * @return array<int, string> office id => title; an office that is gone is left out
	 */
	public function getTitlesByIds(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = OfficeTable::query()
			->setSelect(['ID', 'TITLE'])
			->whereIn('ID', $ids)
			->fetchAll()
		;

		$titles = [];
		foreach ($rows as $row)
		{
			$titles[(int)$row['ID']] = (string)$row['TITLE'];
		}

		return $titles;
	}

	/**
	 * Who sees the staff of each of the given offices, read by one query. A stored value the dictionary does
	 * not know reads as the request mode, the narrower of the two.
	 *
	 * @param int[] $ids
	 * @return array<int, OfficeStaffVisibility> office id => mode; an office that is gone is left out
	 */
	public function getStaffVisibilityByIds(array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = OfficeTable::query()
			->setSelect(['ID', 'STAFF_VISIBILITY'])
			->whereIn('ID', $ids)
			->fetchAll()
		;

		$modes = [];
		foreach ($rows as $row)
		{
			$modes[(int)$row['ID']] = OfficeStaffVisibility::tryFrom((string)$row['STAFF_VISIBILITY'])
				?? OfficeStaffVisibility::REQUEST;
		}

		return $modes;
	}

	/**
	 * The offices of a band of latitude: every one whose latitude stands no further than $meters from
	 * the given one, measured along the meridian by {@see Distance} - the very arithmetic that weighs the
	 * distance over the answer afterwards, so sieve and verdict measure the Earth alike. A rough sieve of
	 * the check for overlapping zones and nothing more: the distance never gives less than the gap in
	 * latitude alone, so an office this band leaves out cannot be an overlapping one.
	 *
	 * Longitude is deliberately left unbounded. A bound on it would carry the crossing of the antimeridian
	 * and the cosine collapsing at the poles into the query and buy next to no selectivity in return: the
	 * band already stands on the leading column of ix_stafftrack_office_coords.
	 *
	 * @return array[] rows of ID, TITLE, LATITUDE, LONGITUDE and GEO_RADIUS as the storage answers with
	 *                 them, ordered by identifier
	 */
	public function findByLatitudeBand(float $latitude, int $meters): array
	{
		return $this->fetchLatitudeBand($latitude, $meters, ['ID', 'TITLE', 'LATITUDE', 'LONGITUDE', 'GEO_RADIUS']);
	}

	/** @return iterable<array{ID: mixed, LATITUDE: mixed, LONGITUDE: mixed, GEO_RADIUS: mixed}> */
	public function iterateOfficeZonesByLatitudeBand(float $latitude, int $meters): iterable
	{
		$delta = Distance::latitudeDegreesFor($meters);
		$isPostgres = Application::getConnection()->getType() === 'pgsql';
		$afterLatitude = null;
		$afterId = 0;

		do
		{
			$query = OfficeTable::query()
				->setSelect(['ID', 'LATITUDE', 'LONGITUDE', 'GEO_RADIUS'])
				->whereBetween('LATITUDE', $latitude - $delta, $latitude + $delta)
				->setOrder(['LATITUDE' => 'ASC', 'ID' => 'ASC'])
				->setLimit(self::OFFICE_ZONE_BATCH_SIZE)
			;
			if ($isPostgres)
			{
				// PostgreSQL 11 can round doubles on output; keep the exact latitude for the cursor.
				$query->registerRuntimeField(new ExpressionField(
					'CURSOR_LATITUDE',
					"encode(float8send(%s), 'hex')",
					['LATITUDE'],
				))->addSelect('CURSOR_LATITUDE');
			}
			if ($afterLatitude !== null)
			{
				$this->seekOfficeZones($query, $isPostgres, $afterLatitude, $afterId);
			}

			$rows = $query->fetchAll();
			foreach ($rows as $row)
			{
				yield $row;
			}
			if (count($rows) < self::OFFICE_ZONE_BATCH_SIZE)
			{
				return;
			}

			$last = end($rows);
			$afterId = (int)$last['ID'];
			$afterLatitude = (float)$last['LATITUDE'];
			if ($isPostgres)
			{
				$decoded = unpack('Elatitude', pack('H*', $last['CURSOR_LATITUDE']));
				$afterLatitude = $decoded['latitude'] ?? throw new SystemException('Invalid office zone cursor');
			}
		}
		while (true);
	}

	private function seekOfficeZones(Query $query, bool $isPostgres, float $latitude, int $id): void
	{
		$latitudeSql = sprintf('%.17H', $latitude);
		if ($isPostgres)
		{
			$query->whereExpr("(%s, %s) > ({$latitudeSql}, {$id})", ['LATITUDE', 'ID']);

			return;
		}

		$query->whereExpr(
			"(%s > {$latitudeSql} OR (%s = {$latitudeSql} AND %s > {$id}))",
			['LATITUDE', 'LATITUDE', 'ID'],
		);
	}

	private function fetchLatitudeBand(float $latitude, int $meters, array $fields): array
	{
		$delta = Distance::latitudeDegreesFor($meters);

		return OfficeTable::query()
			->setSelect($fields)
			->whereBetween('LATITUDE', $latitude - $delta, $latitude + $delta)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;
	}

	/**
	 * The widest zone the directory holds, nothing at all when it holds no office. It is read from the
	 * rows rather than taken from {@see \Bitrix\StaffTrack\Dictionary\OfficeGeoRadius}: the column is
	 * bound by the form of the card alone, and a band narrower than the widest zone actually stored
	 * would miss the office that zone belongs to.
	 */
	public function getMaxGeoRadius(): ?int
	{
		$row = OfficeTable::query()
			->registerRuntimeField(new ExpressionField('MAX_GEO_RADIUS', 'MAX(%s)', ['GEO_RADIUS']))
			->setSelect(['MAX_GEO_RADIUS'])
			->exec()
			->fetch()
		;

		$maxRadius = $row['MAX_GEO_RADIUS'] ?? null;

		return $maxRadius === null ? null : (int)$maxRadius;
	}

	public function getCount(): int
	{
		return (int)OfficeTable::getCount();
	}

	public function add(array $fields): AddResult
	{
		return OfficeTable::add($fields);
	}

	public function update(int $id, array $fields): UpdateResult
	{
		return OfficeTable::update($id, $fields);
	}

	/**
	 * Writes the mode alone: the mode is no part of the card the forms edit, so the date of the update and
	 * the version of the card stay as they are.
	 *
	 * @param int $id
	 * @param OfficeStaffVisibility $mode
	 * @return void
	 */
	public function setStaffVisibility(int $id, OfficeStaffVisibility $mode): void
	{
		$result = OfficeTable::update($id, ['STAFF_VISIBILITY' => $mode->value]);
		if (!$result->isSuccess())
		{
			throw new SystemException('The staff visibility of an office was not written');
		}
	}

	/**
	 * @return list<string>
	 */
	public function getNetworks(int $id): array
	{
		if ($id <= 0)
		{
			return [];
		}

		$row = OfficeTable::query()
			->setSelect(['NETWORKS'])
			->where('ID', $id)
			->fetch()
		;

		return $row === false ? [] : (new OfficeNetworkMatcher())->normalizeNetworks($row['NETWORKS']);
	}

	/**
	 * @param list<string> $networks
	 */
	public function setNetworks(int $id, array $networks): Result
	{
		$normalized = array_slice((new OfficeNetworkMatcher())->normalizeNetworks($networks), -self::MAX_NETWORKS);

		try
		{
			$exists = $id > 0 && OfficeTable::query()->setSelect(['ID'])->where('ID', $id)->fetch() !== false;
			$stored = $exists && OfficeTable::update($id, ['NETWORKS' => $normalized])->isSuccess();
		}
		catch (\Throwable)
		{
			$stored = false;
		}

		return $stored
			? new Result()
			: (new Result())->addError(
				new Error('Failed to store the network of the office', self::ERROR_NETWORKS_STORAGE),
			)
		;
	}

	public function delete(int $id): DeleteResult
	{
		return OfficeTable::delete($id);
	}

	public function getSnapshotFileId(int $id): ?int
	{
		$row = OfficeTable::query()
			->setSelect(['SNAPSHOT_FILE_ID'])
			->where('ID', $id)
			->exec()
			->fetch()
		;

		$fileId = (int)($row['SNAPSHOT_FILE_ID'] ?? 0);

		return $fileId > 0 ? $fileId : null;
	}

	/**
	 * The map of the office read inside the transaction that removes it: the row stays locked until
	 * the commit, so a snapshot taken meanwhile cannot slip a new file in between this read and the
	 * removal and be left in the storage with nothing naming it.
	 */
	public function getSnapshotFileIdForUpdate(int $id): ?int
	{
		$connection = Application::getConnection();
		$tableName = OfficeTable::getTableName();

		$row = $connection
			->query("SELECT SNAPSHOT_FILE_ID FROM {$tableName} WHERE ID = {$id} FOR UPDATE")
			->fetch()
		;

		$fileId = (int)($row['SNAPSHOT_FILE_ID'] ?? 0);

		return $fileId > 0 ? $fileId : null;
	}

	/**
	 * @return bool False when the office is gone or its map is no longer $expectedFileId.
	 */
	public function replaceSnapshotFileId(int $id, ?int $expectedFileId, int $fileId): bool
	{
		$connection = Application::getConnection();
		$tableName = OfficeTable::getTableName();
		$expected = $expectedFileId === null
			? 'SNAPSHOT_FILE_ID IS NULL'
			: 'SNAPSHOT_FILE_ID = ' . $expectedFileId
		;

		$connection->queryExecute(
			"UPDATE {$tableName} SET SNAPSHOT_FILE_ID = {$fileId} WHERE ID = {$id} AND {$expected}",
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * A named lock of one office, taken by the operations that must not overlap: the removal of an
	 * office and the addition of photos to it. The lock belongs to the database rather than to the
	 * process, so it holds between the nodes a portal runs on.
	 *
	 * @return bool False when the office is held by another operation for longer than the wait allows.
	 */
	public function lock(int $id): bool
	{
		return Application::getConnection()->lock($this->getLockName($id), self::LOCK_TIMEOUT);
	}

	public function unlock(int $id): void
	{
		Application::getConnection()->unlock($this->getLockName($id));
	}

	/**
	 * A lock of its own, not the one of the card: taking a map waits on an external service, and the
	 * removal of an office must not queue behind it.
	 */
	public function lockSnapshot(int $id): bool
	{
		return Application::getConnection()->lock($this->getSnapshotLockName($id), self::SNAPSHOT_LOCK_TIMEOUT);
	}

	public function unlockSnapshot(int $id): void
	{
		Application::getConnection()->unlock($this->getSnapshotLockName($id));
	}

	private function getLockName(int $id): string
	{
		return 'stafftrack.office.' . $id;
	}

	private function getSnapshotLockName(int $id): string
	{
		return 'stafftrack.office.snapshot.' . $id;
	}

	/**
	 * @return EO_Office_Query
	 */
	private function getSelectorQuery(): Query
	{
		return OfficeTable::query()
			->setSelect(['ID', 'TITLE', 'ADDRESS', 'STAFF_VISIBILITY'])
			->setOrder(['TITLE' => 'ASC', 'ID' => 'ASC'])
		;
	}

	/**
	 * @param EO_Office_Query $query
	 * @return EO_Office_Query
	 */
	private function applyScope(Query $query, ?OfficeScope $scope): Query
	{
		if ($scope === null || $scope->all)
		{
			return $query;
		}

		$filter = Query::filter();
		$filter->logic(ConditionTree::LOGIC_OR);

		if ($scope->openOffices)
		{
			$filter->where('STAFF_VISIBILITY', OfficeStaffVisibility::ALL->value);
		}

		if ($scope->officeIds !== [] && $scope->listedInAnyMode)
		{
			$filter->whereIn('ID', $scope->officeIds);
		}
		elseif ($scope->officeIds !== [])
		{
			$filter->where(
				Query::filter()
					->whereIn('ID', $scope->officeIds)
					->whereNot('STAFF_VISIBILITY', OfficeStaffVisibility::ALL->value)
			);
		}

		return $query->where($filter);
	}
}
