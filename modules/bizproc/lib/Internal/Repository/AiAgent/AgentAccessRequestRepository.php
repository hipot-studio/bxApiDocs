<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\AiAgent;

use Bitrix\Bizproc\Internal\Model\AiAgent\AgentAccessRequestTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class AgentAccessRequestRepository implements AgentAccessRequestRepositoryInterface
{
	/**
	 * How many rows one write of a batch path takes at a time. The paths of a dismissal and of a removed
	 * owner select every request of a person or of a set of copies, and neither is bounded by the maximum
	 * of the addition: the ids are walked by a cursor over the key in pages of this size, so neither the
	 * memory of the request nor the length of one IN list grows with the portal.
	 */
	private const WRITE_CHUNK_SIZE = 300;

	public function findByPair(int $templateId, int $userId): ?array
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return null;
		}

		$row = AgentAccessRequestTable::query()
			->setSelect(['*'])
			->where('TEMPLATE_ID', $templateId)
			->where('USER_ID', $userId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->normalizeRequest($row) : null;
	}

	public function findById(int $requestId): ?array
	{
		if ($requestId <= 0)
		{
			return null;
		}

		$row = AgentAccessRequestTable::query()
			->setSelect(['*'])
			->where('ID', $requestId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->normalizeRequest($row) : null;
	}

	public function upsertPending(int $templateId, int $userId, ?array $known = null): int
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return 0;
		}

		// The caller that has just read the pair hands it over instead of making this read it again: the
		// race is still answered, because the key of the pair decides the insert and the row of the winner
		// is read back below.
		$request = $known ?? $this->findByPair($templateId, $userId);
		if ($request === null)
		{
			$result = AgentAccessRequestTable::addInsertIgnore([
				'TEMPLATE_ID' => $templateId,
				'USER_ID' => $userId,
				'STATUS' => AgentAccessRequestTable::STATUS_PENDING,
				'DECLINE_COUNT' => 0,
				'IS_OUTCOME_NOTIFIED' => 'N',
				'CREATED_AT' => new DateTime(),
			]);

			$id = (int)$result->getId();
			if ($id > 0)
			{
				return $id;
			}

			// The key of the pair was taken between the read and the write, so the row of the winner is
			// the row of this request as well.
			$request = $this->findByPair($templateId, $userId);
			if ($request === null)
			{
				return 0;
			}
		}

		if ($request['STATUS'] === AgentAccessRequestTable::STATUS_PENDING)
		{
			return $request['ID'];
		}

		return $this->setStatus($request['ID'], AgentAccessRequestTable::STATUS_PENDING, null)
			? $request['ID']
			: 0
		;
	}

	public function setStatus(int $requestId, string $status, ?int $deciderId): bool
	{
		if ($requestId <= 0 || !in_array($status, AgentAccessRequestTable::getStatuses(), true))
		{
			return false;
		}

		$isDecision = $deciderId !== null && $deciderId > 0;

		$fields = [
			'STATUS' => $status,
			'DECIDED_AT' => $isDecision ? new DateTime() : null,
			'DECIDED_BY' => $isDecision ? $deciderId : null,
		];
		if ($status === AgentAccessRequestTable::STATUS_PENDING
			|| ($this->findById($requestId)['STATUS'] ?? null) === AgentAccessRequestTable::STATUS_PENDING)
		{
			$fields['IS_OUTCOME_NOTIFIED'] = 'N';
		}

		return $this->write($requestId, $fields);
	}

	public function markOutcomeNotified(int $requestId): bool
	{
		return $this->write($requestId, ['IS_OUTCOME_NOTIFIED' => 'Y']);
	}

	public function acceptPairs(int $templateId, array $userIds, int $deciderId): array
	{
		$userIds = $this->normalizeIds($userIds);
		if ($templateId <= 0 || $userIds === [])
		{
			return [];
		}

		$rows = AgentAccessRequestTable::getList([
			'select' => ['ID', 'STATUS'],
			'filter' => [
				'=TEMPLATE_ID' => $templateId,
				'@USER_ID' => $userIds,
				'@STATUS' => AgentAccessRequestTable::getLockingStatuses(),
			],
		])->fetchAll();
		$ids = array_map(static fn (array $row): int => (int)$row['ID'], $rows);
		if ($ids !== [] && !AgentAccessRequestTable::updateMulti($ids, [
			'STATUS' => AgentAccessRequestTable::STATUS_ACCEPTED,
			'DECIDED_AT' => $deciderId > 0 ? new DateTime() : null,
			'DECIDED_BY' => $deciderId > 0 ? $deciderId : null,
		], true)->isSuccess())
		{
			throw new \RuntimeException('Unable to accept agent access requests');
		}

		$pendingIds = array_values(array_map(
			static fn (array $row): int => (int)$row['ID'],
			array_filter($rows, static fn (array $row): bool => $row['STATUS'] === AgentAccessRequestTable::STATUS_PENDING),
		));
		if ($pendingIds !== [] && !AgentAccessRequestTable::updateMulti(
			$pendingIds,
			['IS_OUTCOME_NOTIFIED' => 'N'],
			true,
		)->isSuccess())
		{
			throw new \RuntimeException('Unable to record pending agent access outcomes');
		}

		return $pendingIds;
	}

	public function closeLockingPairsOfUser(int $userId, array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($userId <= 0 || $templateIds === [])
		{
			return [];
		}

		return $this->closeByChunks(
			static fn (Query $query): Query => $query
				->where('USER_ID', $userId)
				->whereIn('TEMPLATE_ID', $templateIds)
				->whereIn('STATUS', AgentAccessRequestTable::getLockingStatuses())
			,
			'Unable to release agent access request pairs',
		);
	}

	public function incrementDeclineCount(int $requestId): bool
	{
		if ($requestId <= 0)
		{
			return false;
		}

		// Raised by the database and not by a read followed by a write: two refusals of one pair arriving
		// together would otherwise count as one.
		return $this->write($requestId, [
			'DECLINE_COUNT' => new SqlExpression('?# + 1', 'DECLINE_COUNT'),
		]);
	}

	public function hasAnyByTemplate(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = AgentAccessRequestTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	public function deleteByTemplate(int $templateId): int
	{
		if ($templateId <= 0)
		{
			return 0;
		}

		$filter = ['=TEMPLATE_ID' => $templateId];

		// the number of the rows is read before the delete: deleteByFilter() reports nothing back
		$count = AgentAccessRequestTable::getCount($filter);
		if ($count <= 0)
		{
			return 0;
		}

		AgentAccessRequestTable::deleteByFilter($filter);

		return $count;
	}

	public function listByTemplateAndStatus(int $templateId, string $status): array
	{
		if ($templateId <= 0 || !in_array($status, AgentAccessRequestTable::getStatuses(), true))
		{
			return [];
		}

		$rows = AgentAccessRequestTable::query()
			->setSelect(['*'])
			->where('TEMPLATE_ID', $templateId)
			->where('STATUS', $status)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map([$this, 'normalizeRequest'], $rows);
	}

	public function closePendingByTemplates(array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($templateIds === [])
		{
			return [];
		}

		// The mark of the outcome is left as it is, the way this path has always left it: a request closed
		// together with its owner announces nothing to anybody.
		return $this->closeByChunks(
			static fn (Query $query): Query => $query
				->whereIn('TEMPLATE_ID', $templateIds)
				->where('STATUS', AgentAccessRequestTable::STATUS_PENDING)
			,
			'Unable to close agent access requests',
			resetOutcomeMark: false,
		);
	}

	public function closePendingByUser(int $userId): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		return $this->closeByChunks(
			static fn (Query $query): Query => $query
				->where('USER_ID', $userId)
				->where('STATUS', AgentAccessRequestTable::STATUS_PENDING)
			,
			'Unable to close agent access requests of the user',
		);
	}

	/**
	 * Closes every request the predicate selects and reports the ids, page by page.
	 *
	 * The pages are walked by a cursor over the key and not by an offset: the write takes the row out of
	 * the predicate it was selected by, so a page taken by its number would step over the rows that moved
	 * up. A row inserted behind the cursor is none of this pass - the caller holds the locks of the copies
	 * it answers for - and one inserted ahead of it is written together with its page.
	 *
	 * An undecided request leaves its outcome unannounced, the same way a single close does, so a caller
	 * that replaces single closes marks the pending rows of the page a second time. Both writes stay inside
	 * the transaction of the caller.
	 *
	 * @param callable(Query): Query $narrow
	 * @return list<int> the requests this call closed, in the order of their ids
	 */
	private function closeByChunks(callable $narrow, string $failure, bool $resetOutcomeMark = true): array
	{
		$closed = [];
		$afterId = 0;

		while (true)
		{
			$rows = $narrow(
				AgentAccessRequestTable::query()
					->setSelect(['ID', 'STATUS'])
					->where('ID', '>', $afterId)
					->setOrder(['ID' => 'ASC'])
					->setLimit(self::WRITE_CHUNK_SIZE),
			)->fetchAll();

			if ($rows === [])
			{
				return $closed;
			}

			$ids = array_map(static fn (array $row): int => (int)$row['ID'], $rows);
			$afterId = max($ids);

			if (!AgentAccessRequestTable::updateMulti($ids, [
				'STATUS' => AgentAccessRequestTable::STATUS_CLOSED,
				'DECIDED_AT' => null,
				'DECIDED_BY' => null,
			], true)->isSuccess())
			{
				throw new \RuntimeException($failure);
			}

			if ($resetOutcomeMark)
			{
				$pendingIds = array_values(array_map(
					static fn (array $row): int => (int)$row['ID'],
					array_filter(
						$rows,
						static fn (array $row): bool => $row['STATUS'] === AgentAccessRequestTable::STATUS_PENDING,
					),
				));
				if ($pendingIds !== [] && !AgentAccessRequestTable::updateMulti(
					$pendingIds,
					['IS_OUTCOME_NOTIFIED' => 'N'],
					true,
				)->isSuccess())
				{
					throw new \RuntimeException('Unable to record pending agent access outcomes');
				}
			}

			$closed = [...$closed, ...$ids];

			// A page that came back short is the last one: a set that fits in a single page costs exactly
			// what it cost before the pages.
			if (count($rows) < self::WRITE_CHUNK_SIZE)
			{
				return $closed;
			}
		}
	}

	public function listPendingByUser(int $userId): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$rows = AgentAccessRequestTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->where('STATUS', AgentAccessRequestTable::STATUS_PENDING)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map([$this, 'normalizeRequest'], $rows);
	}

	public function listByUserAndTemplates(int $userId, array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($userId <= 0 || $templateIds === [])
		{
			return [];
		}

		// Only the four fields of the contract: the page of the list reads the status of the row out of
		// this answer and nothing else, so the decision, its moment and the number of refusals never
		// travel with it.
		$rows = AgentAccessRequestTable::query()
			->setSelect(['ID', 'TEMPLATE_ID', 'USER_ID', 'STATUS'])
			->where('USER_ID', $userId)
			->whereIn('TEMPLATE_ID', $templateIds)
			->fetchAll()
		;

		$byTemplate = [];
		foreach ($rows as $row)
		{
			$templateId = (int)$row['TEMPLATE_ID'];
			$byTemplate[$templateId] = [
				'ID' => (int)$row['ID'],
				'TEMPLATE_ID' => $templateId,
				'USER_ID' => (int)$row['USER_ID'],
				'STATUS' => $row['STATUS'],
			];
		}

		return $byTemplate;
	}

	private function write(int $id, array $fields): bool
	{
		try
		{
			return AgentAccessRequestTable::update($id, $fields)->isSuccess();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * @param array<int, int|string> $templateIds
	 * @return list<int>
	 */
	private function normalizeIds(array $templateIds): array
	{
		$ids = [];
		foreach ($templateIds as $templateId)
		{
			$templateId = (int)$templateId;
			if ($templateId > 0)
			{
				$ids[$templateId] = $templateId;
			}
		}

		return array_values($ids);
	}

	private function normalizeRequest(array $row): array
	{
		$row['ID'] = (int)$row['ID'];
		$row['TEMPLATE_ID'] = (int)$row['TEMPLATE_ID'];
		$row['USER_ID'] = (int)$row['USER_ID'];
		$row['DECLINE_COUNT'] = (int)$row['DECLINE_COUNT'];
		$row['DECIDED_BY'] = $row['DECIDED_BY'] === null ? null : (int)$row['DECIDED_BY'];

		return $row;
	}
}
