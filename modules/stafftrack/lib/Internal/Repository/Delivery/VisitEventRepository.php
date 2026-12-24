<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Model\Delivery\VisitEventTable;

/**
 * Events of the visits waiting to be applied in CRM, in the order they were written.
 *
 * @phpstan-type StoredVisitEvent array{
 *     id: int,
 *     visitId: int,
 *     type: string,
 *     data: array,
 *     authorId: int,
 *     dateCreate: DateTime,
 *     attempts: int,
 * }
 */
class VisitEventRepository
{
	/** The events one statement of a batch write takes. */
	private const WRITE_CHUNK = 500;

	/**
	 * @return int identifier of the event
	 * @throws PersistenceException
	 */
	public function add(int $visitId, string $type, array $data, int $authorId): int
	{
		$result = VisitEventTable::add([
			'VISIT_ID' => $visitId,
			'TYPE' => $type,
			'DATA' => Json::encode($data),
			'AUTHOR_ID' => $authorId,
		]);

		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot add the event ' . $type . ' of the visit ' . $visitId
				. ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}

		return (int)$result->getId();
	}

	/**
	 * Adds the same event to each of the visits, one statement for a chunk of them.
	 *
	 * @param list<int> $visitIds
	 * @throws PersistenceException
	 */
	public function addMany(array $visitIds, string $type, array $data, int $authorId): void
	{
		$json = Json::encode($data);
		foreach (array_chunk($visitIds, self::WRITE_CHUNK) as $chunk)
		{
			$result = VisitEventTable::addMulti(
				array_map(
					static fn (int $visitId): array => [
						'VISIT_ID' => $visitId,
						'TYPE' => $type,
						'DATA' => $json,
						'AUTHOR_ID' => $authorId,
					],
					$chunk,
				),
				true,
			);

			if (!$result->isSuccess())
			{
				throw new PersistenceException(
					'Cannot add the events ' . $type . ' of the visits ' . implode(', ', $chunk)
					. ': ' . implode('; ', $result->getErrorMessages()),
					errors: $result->getErrors(),
				);
			}
		}
	}

	/**
	 * @param list<int> $excludedVisitIds visits whose events are not listed
	 * @return list<StoredVisitEvent> by identifier
	 */
	public function listPending(int $limit, array $excludedVisitIds = []): array
	{
		if ($limit <= 0)
		{
			return [];
		}

		$query = VisitEventTable::query()
			->setSelect(['ID', 'VISIT_ID', 'TYPE', 'DATA', 'AUTHOR_ID', 'DATE_CREATE', 'ATTEMPTS'])
			->where('IS_SENT', 'N')
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
		;
		if ($excludedVisitIds !== [])
		{
			$query->whereNotIn('VISIT_ID', array_map('intval', $excludedVisitIds));
		}

		$rows = $query->fetchAll();

		return array_values(array_map(
			fn (array $row): array => [
				'id' => (int)$row['ID'],
				'visitId' => (int)$row['VISIT_ID'],
				'type' => (string)$row['TYPE'],
				'data' => $this->decode((string)$row['DATA']),
				'authorId' => (int)$row['AUTHOR_ID'],
				'dateCreate' => $row['DATE_CREATE'],
				'attempts' => (int)$row['ATTEMPTS'],
			],
			$rows,
		));
	}

	public function markSent(int $id): void
	{
		$this->connection()->queryExecute(
			'UPDATE ' . VisitEventTable::getTableName() . " SET IS_SENT = 'Y' WHERE ID = " . $id,
		);
	}

	public function incrementAttempts(int $id): void
	{
		$this->connection()->queryExecute(
			'UPDATE ' . VisitEventTable::getTableName() . ' SET ATTEMPTS = ATTEMPTS + 1 WHERE ID = ' . $id,
		);
	}

	/**
	 * Deletes every event of the visit, sent or not: the visit is deleted and has no copy to refresh.
	 */
	public function deleteByVisit(int $visitId): void
	{
		$this->connection()->queryExecute(
			'DELETE FROM ' . VisitEventTable::getTableName() . ' WHERE VISIT_ID = ' . $visitId,
		);
	}

	/**
	 * The copy of the visit in CRM is stale while the visit has events not applied there.
	 */
	public function latestId(int $visitId): ?int
	{
		$row = VisitEventTable::query()
			->setSelect(['ID'])
			->where('VISIT_ID', $visitId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? (int)$row['ID'] : null;
	}

	public function hasPending(int $visitId): bool
	{
		$row = VisitEventTable::query()
			->setSelect(['ID'])
			->where('VISIT_ID', $visitId)
			->where('IS_SENT', 'N')
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	private function decode(string $json): array
	{
		try
		{
			$data = Json::decode($json);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($data) ? $data : [];
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
