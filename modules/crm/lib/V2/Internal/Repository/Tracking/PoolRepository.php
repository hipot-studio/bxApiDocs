<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Tracking;

use Bitrix\Crm\Tracking\Internals\PhoneNumberTable;
use Bitrix\Crm\Tracking\Internals\PoolTable;
use Bitrix\Crm\V2\Internal\Entity\Tracking\CommunicationKind;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

/**
 * The own values of the pool - the numbers and the emails added by hand - in the table the screen of the pool and
 * the distribution of legacy read. The lines of the telephony are no rows of it.
 *
 * The rows are read without the cache of the ORM and written through the ORM. The table has no unique key on the
 * kind and the value, so a value may be stored more than once. A value is looked for as stored, as the screen does
 * it when it appends one, but a removal removes every row of the kind whose value normalizes to it: legacy stored
 * some values as typed before its normalizer changed, and they are listed as stored.
 *
 * @internal
 */
final class PoolRepository
{
	/**
	 * @return list<string> the stored values of the kind, by ID, as stored
	 */
	public function listValues(CommunicationKind $kind): array
	{
		$rows =
			PoolTable::query()
				->setSelect(['VALUE'])
				->where('TYPE_ID', $kind->typeId())
				->setOrder(['ID' => 'ASC'])
				->exec()
		;

		$values = [];
		while ($row = $rows->fetch())
		{
			$values[] = (string)$row['VALUE'];
		}

		return $values;
	}

	public function has(CommunicationKind $kind, string $value): bool
	{
		return $this->rowIdsOf($kind, $value, 1) !== [];
	}

	/**
	 * @throws SystemException
	 */
	public function add(CommunicationKind $kind, string $value): void
	{
		self::assertWritten(
			PoolTable::add([
				'TYPE_ID' => $kind->typeId(),
				'VALUE' => $value,
				'DATE_CREATE' => new DateTime(),
			]),
			'add',
		);
	}

	/**
	 * Removes every row of the kind whose value, normalized, is the value: the row stored as typed and the one
	 * stored normalized alike. A value out of the table is left as it is.
	 *
	 * @param string $value the normalized value
	 * @throws SystemException
	 */
	public function remove(CommunicationKind $kind, string $value): void
	{
		foreach ($this->rowIdsNormalizedTo($kind, $value) as $rowId)
		{
			self::assertWritten(PoolTable::delete($rowId), 'remove');
		}
	}

	/**
	 * Whether calls came to the number, as the screen of the pool tells it.
	 *
	 * Legacy reads the use of every number once per process and keeps it, so a call counted later in the process
	 * is not seen here.
	 */
	public function isUsed(string $phone): bool
	{
		return (int)PhoneNumberTable::getUsingByNumber($phone)['cnt'] > 0;
	}

	/**
	 * @return list<int>
	 */
	private function rowIdsOf(CommunicationKind $kind, string $value, int $limit = 0): array
	{
		$query =
			PoolTable::query()
				->setSelect(['ID'])
				->where('TYPE_ID', $kind->typeId())
				->where('VALUE', $value)
				->setOrder(['ID' => 'ASC'])
		;
		if ($limit > 0)
		{
			$query->setLimit($limit);
		}

		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	/**
	 * The rows of the kind are read and normalized one by one: the table is small and has no index on VALUE.
	 *
	 * @return list<int> the rows of the kind whose value, normalized, is the value, by ID
	 */
	private function rowIdsNormalizedTo(CommunicationKind $kind, string $value): array
	{
		$rows =
			PoolTable::query()
				->setSelect(['ID', 'VALUE'])
				->where('TYPE_ID', $kind->typeId())
				->setOrder(['ID' => 'ASC'])
				->exec()
		;

		$rowIds = [];
		while ($row = $rows->fetch())
		{
			if ($kind->normalize((string)$row['VALUE']) === $value)
			{
				$rowIds[] = (int)$row['ID'];
			}
		}

		return $rowIds;
	}

	/**
	 * @throws SystemException
	 */
	private static function assertWritten(Result $result, string $operation): void
	{
		if (!$result->isSuccess())
		{
			throw new SystemException(
				"Failed to {$operation} the value of the pool of tracking: "
				. implode('; ', $result->getErrorMessages()),
			);
		}
	}
}
