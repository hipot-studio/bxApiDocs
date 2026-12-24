<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Timeman\V2\Internal\Model\RecordStartTable;

class RecordStartRepository
{
	private const READ_CHUNK_SIZE = 300;

	/**
	 * Writes the start data of the record. A repeated save of the same record updates its row and keeps
	 * the moment of the first save.
	 */
	public function save(
		int $recordId,
		int $userId,
		bool $isAutoStart,
		?string $periodKey,
		?string $locationStatus,
	): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$fields = [
			'USER_ID' => $userId,
			'IS_AUTO_START' => $isAutoStart ? 'Y' : 'N',
			'PERIOD_KEY' => $periodKey,
			'LOCATION_STATUS' => $locationStatus,
		];

		$merge = $helper->prepareMerge(
			RecordStartTable::getTableName(),
			['RECORD_ID'],
			$fields + [
				'RECORD_ID' => $recordId,
				'CREATED_AT' => new DateTime(),
			],
			$fields,
		);

		if (($merge[0] ?? '') === '')
		{
			throw new SystemException('Error constructing merge query');
		}

		$connection->queryExecute($merge[0]);
	}

	/**
	 * Returns the record the user's day was auto started with in the period, or null when there was none.
	 *
	 * @return array{recordId: int, createdAt: int}|null
	 */
	public function findAutoStartInPeriod(int $userId, string $periodKey): ?array
	{
		$row = RecordStartTable::query()
			->setSelect(['RECORD_ID', 'CREATED_AT'])
			->where('USER_ID', $userId)
			->where('PERIOD_KEY', $periodKey)
			->where('IS_AUTO_START', 'Y')
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		if (!is_array($row))
		{
			return null;
		}

		return [
			'recordId' => (int)$row['RECORD_ID'],
			'createdAt' => $this->toTimestamp($row['CREATED_AT'] ?? null),
		];
	}

	/**
	 * @param array<int|string> $ids record ids
	 * @return array<int, array{
	 *     recordId: int,
	 *     userId: int,
	 *     isAutoStart: bool,
	 *     periodKey: ?string,
	 *     locationStatus: ?string,
	 *     createdAt: int,
	 * }> start data by record id; records without start data are absent
	 */
	public function findByRecordIds(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));

		if (empty($ids))
		{
			return [];
		}

		$rows = [];
		foreach (array_chunk($ids, self::READ_CHUNK_SIZE) as $chunk)
		{
			$result = RecordStartTable::query()
				->setSelect(['RECORD_ID', 'USER_ID', 'IS_AUTO_START', 'PERIOD_KEY', 'LOCATION_STATUS', 'CREATED_AT'])
				->whereIn('RECORD_ID', $chunk)
				->exec()
			;

			while ($row = $result->fetch())
			{
				$recordId = (int)$row['RECORD_ID'];
				$rows[$recordId] = [
					'recordId' => $recordId,
					'userId' => (int)$row['USER_ID'],
					'isAutoStart' => $row['IS_AUTO_START'] === 'Y',
					'periodKey' => $this->toNullableString($row['PERIOD_KEY'] ?? null),
					'locationStatus' => $this->toNullableString($row['LOCATION_STATUS'] ?? null),
					'createdAt' => $this->toTimestamp($row['CREATED_AT'] ?? null),
				];
			}
		}

		return $rows;
	}

	public function deleteByRecordId(int $recordId): void
	{
		if ($recordId <= 0)
		{
			return;
		}

		RecordStartTable::deleteByFilter(['=RECORD_ID' => $recordId]);
	}

	private function toTimestamp(mixed $value): int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}

	private function toNullableString(mixed $value): ?string
	{
		return $value === null ? null : (string)$value;
	}
}
