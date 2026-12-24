<?php

namespace Bitrix\StaffTrack\Internal\Repository;

use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\StaffTrack\Dictionary\OfficeAccessGrantMethod;
use Bitrix\StaffTrack\Dictionary\OfficeAccessRequestStatus;
use Bitrix\StaffTrack\Internal\Model\OfficeAccessRequestTable;

/**
 * The reads of the requests to see the staff of an office as the people who manage the access see them. Only
 * the working employees are taken: a dismissed account and a service record keep their rows and stay out of
 * every read, as they stay out of the reads of the staff.
 */
class OfficeAccessListRepository
{
	public const GRANTS_PAGE_LIMIT = 50;
	public const PENDING_LIMIT = 100;

	private const MAX_QUERY_LENGTH = 100;
	private const MAX_QUERY_WORDS = 5;

	/**
	 * The requests to the office waiting for a decision, the earliest first; requests made at one moment come
	 * in the order they were written.
	 *
	 * @return list<array{id: int, revision: int, userId: int, requestedAt: int}> requestedAt - unix seconds
	 */
	public function findPending(int $officeId, string $query = '', int $limit = self::PENDING_LIMIT): array
	{
		if (!mb_check_encoding($query, 'UTF-8'))
		{
			return [];
		}

		$pendingQuery = OfficeAccessRequestTable::query()
			->setSelect(['ID', 'REVISION', 'USER_ID', 'REQUESTED_AT'])
			->where('OFFICE_ID', $officeId)
			->where('STATUS', OfficeAccessRequestStatus::PENDING->value)
			->setOrder(['REQUESTED_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit(max(1, $limit))
		;

		foreach ($this->splitIntoWords($query) as $word)
		{
			$this->whereNameStartsWith($pendingQuery, $word);
		}

		$requests = [];
		foreach ($this->onlyWorkingEmployees($pendingQuery)->fetchAll() as $row)
		{
			$requests[] = [
				'id' => (int)$row['ID'],
				'revision' => (int)$row['REVISION'],
				'userId' => (int)$row['USER_ID'],
				'requestedAt' => $this->toTimestamp($row['REQUESTED_AT']),
			];
		}

		return $requests;
	}

	/**
	 * A page of the open accesses to the office, the latest decision first whichever way the access was given;
	 * accesses decided at one moment come from the latest written. The page continues past the cursor of the
	 * previous one, and a cursor comes back only while there is more: the row past the limit is read to know it.
	 *
	 * Every word of the query is the beginning of the name or of the surname of the person, in any order; the
	 * signs of a pattern in it stand for themselves. Only the first hundred characters of the query are searched,
	 * and of their words the first five different ones; a query that is no valid UTF-8 finds nobody.
	 *
	 * @param array{decidedAt: int, id: int}|null $after the cursor of the previous page; null or an incomplete one
	 *     starts the list
	 * @return array{
	 *     items: list<array{
	 *         id: int,
	 *         revision: int,
	 *         userId: int,
	 *         method: OfficeAccessGrantMethod,
	 *         decidedBy: int,
	 *         decidedAt: int,
	 *     }>,
	 *     cursor: array{decidedAt: int, id: int}|null,
	 * } decidedAt - unix seconds; decidedBy - 0 when nobody is recorded
	 */
	public function findGrantsPage(
		int $officeId,
		?array $after,
		string $query,
		int $limit = self::GRANTS_PAGE_LIMIT,
	): array
	{
		if (!mb_check_encoding($query, 'UTF-8'))
		{
			return [
				'items' => [],
				'cursor' => null,
			];
		}

		$limit = max(1, $limit);

		$grantsQuery = OfficeAccessRequestTable::query()
			->setSelect(['ID', 'REVISION', 'USER_ID', 'GRANT_METHOD', 'DECIDED_BY', 'DECIDED_AT'])
			->where('OFFICE_ID', $officeId)
			->where('STATUS', OfficeAccessRequestStatus::APPROVED->value)
			->setOrder(['DECIDED_AT' => 'DESC', 'ID' => 'DESC'])
			->setLimit($limit + 1)
		;

		$after = $this->normalizeCursor($after);
		if ($after !== null)
		{
			$this->continueAfter($grantsQuery, $after);
		}

		foreach ($this->splitIntoWords($query) as $word)
		{
			$this->whereNameStartsWith($grantsQuery, $word);
		}

		$items = [];
		foreach ($this->onlyWorkingEmployees($grantsQuery)->fetchAll() as $row)
		{
			$items[] = [
				'id' => (int)$row['ID'],
				'revision' => (int)$row['REVISION'],
				'userId' => (int)$row['USER_ID'],
				'method' => OfficeAccessGrantMethod::tryFrom((string)$row['GRANT_METHOD'])
					?? OfficeAccessGrantMethod::REQUEST,
				'decidedBy' => (int)$row['DECIDED_BY'],
				'decidedAt' => $this->toTimestamp($row['DECIDED_AT']),
			];
		}

		$cursor = null;
		if (count($items) > $limit)
		{
			$items = array_slice($items, 0, $limit);
			$last = $items[$limit - 1];
			$cursor = ['decidedAt' => $last['decidedAt'], 'id' => $last['id']];
		}

		return [
			'items' => $items,
			'cursor' => $cursor,
		];
	}

	/**
	 * How many accesses to the office are open, however a list of them is searched or cut.
	 */
	public function countGrants(int $officeId): int
	{
		$query = OfficeAccessRequestTable::query()
			->addSelect(Query::expr()->count('ID'), 'CNT')
			->where('OFFICE_ID', $officeId)
			->where('STATUS', OfficeAccessRequestStatus::APPROVED->value)
		;

		$row = $this->onlyWorkingEmployees($query)->fetch();

		return is_array($row) ? (int)$row['CNT'] : 0;
	}

	/**
	 * How many requests wait for a decision in each of the offices, counted by one grouped query. An office
	 * nobody waits for answers with a zero of its own rather than with a missing key.
	 *
	 * @param int[] $officeIds
	 * @return array<int, int> office id => how many requests wait
	 */
	public function countPendingByOfficeIds(array $officeIds): array
	{
		if ($officeIds === [])
		{
			return [];
		}

		$counts = array_fill_keys(array_map('intval', $officeIds), 0);

		$query = OfficeAccessRequestTable::query()
			->setSelect(['OFFICE_ID'])
			->addSelect(Query::expr()->count('ID'), 'CNT')
			->whereIn('OFFICE_ID', array_keys($counts))
			->where('STATUS', OfficeAccessRequestStatus::PENDING->value)
			->setGroup(['OFFICE_ID'])
		;

		foreach ($this->onlyWorkingEmployees($query)->fetchAll() as $row)
		{
			$counts[(int)$row['OFFICE_ID']] = (int)$row['CNT'];
		}

		return $counts;
	}

	/**
	 * The record of the person is joined on the query rather than declared on the model: the model serves the
	 * transitions of the requests as well, and a field added there would reach all of them.
	 */
	private function onlyWorkingEmployees(Query $query): Query
	{
		return $query
			->registerRuntimeField(
				'USER',
				new Reference(
					'USER',
					UserTable::class,
					Join::on('this.USER_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->where('USER.ACTIVE', 'Y')
			->where('USER.REAL_USER', 'expr', true)
		;
	}

	/**
	 * @param array{decidedAt: int, id: int} $cursor
	 */
	private function continueAfter(Query $query, array $cursor): void
	{
		// The pair is compared column by column: MySQL 5.6 reads no index range for a comparison of row values.
		$decidedAt = DateTime::createFromTimestamp($cursor['decidedAt']);

		$isPastTheCursor = Query::filter()
			->where('DECIDED_AT', '<', $decidedAt)
			->where(
				Query::filter()
					->where('DECIDED_AT', $decidedAt)
					->where('ID', '<', $cursor['id']),
			)
		;
		$isPastTheCursor->logic(ConditionTree::LOGIC_OR);

		$query->where($isPastTheCursor);
	}

	private function whereNameStartsWith(Query $query, string $word): void
	{
		$pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';

		$startsWith = Query::filter()
			->whereLike('USER.NAME', $pattern)
			->whereLike('USER.LAST_NAME', $pattern)
		;
		$startsWith->logic(ConditionTree::LOGIC_OR);

		$query->where($startsWith);
	}

	/**
	 * @return string[]
	 */
	private function splitIntoWords(string $query): array
	{
		$searched = mb_substr(trim($query), 0, self::MAX_QUERY_LENGTH, 'UTF-8');
		$words = preg_split('/\s+/u', $searched, -1, PREG_SPLIT_NO_EMPTY);

		return is_array($words) ? array_slice(array_unique($words), 0, self::MAX_QUERY_WORDS) : [];
	}

	/**
	 * @return array{decidedAt: int, id: int}|null
	 */
	private function normalizeCursor(?array $after): ?array
	{
		$decidedAt = (int)($after['decidedAt'] ?? 0);
		$id = (int)($after['id'] ?? 0);

		return $decidedAt > 0 && $id > 0 ? ['decidedAt' => $decidedAt, 'id' => $id] : null;
	}

	private function toTimestamp(mixed $value): int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : 0;
	}
}
