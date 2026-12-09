<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\AiAgent;

use Bitrix\Bizproc\Internal\Model\AiAgent\AgentMemberTable;
use Bitrix\Main\Type\DateTime;

class AgentMembershipRepository implements AgentMembershipRepositoryInterface
{
	/**
	 * How many rows one write of a batch path takes at a time. The composition of a copy is bounded by no
	 * maximum of its own - the maximum of the addition bounds one call and not what is accumulated - so the
	 * ids are walked by a cursor over the key in pages of this size instead of being held, and sent, whole.
	 */
	private const WRITE_CHUNK_SIZE = 300;

	public function isMember(int $templateId, int $userId): bool
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return false;
		}

		$row = AgentMemberTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->where('USER_ID', $userId)
			->where('STATE', AgentMemberTable::STATE_ACTIVE)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	public function findMember(int $templateId, int $userId): ?array
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return null;
		}

		$row = AgentMemberTable::query()
			->setSelect(['*'])
			->where('TEMPLATE_ID', $templateId)
			->where('USER_ID', $userId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row) ? $this->normalizeMember($row) : null;
	}

	public function getMemberIds(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		return $this->getMemberIdsByTemplates([$templateId])[$templateId] ?? [];
	}

	public function getMemberIdsByTemplates(array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($templateIds === [])
		{
			return [];
		}

		// The order is the one of the unique key of the pair (TEMPLATE_ID, USER_ID), not the one of the
		// primary key: the composition is read by that very key, and asking for an order it does not carry
		// made the base sort the rows of the whole page by hand.
		$rows = AgentMemberTable::query()
			->setSelect(['TEMPLATE_ID', 'USER_ID'])
			->whereIn('TEMPLATE_ID', $templateIds)
			->where('STATE', AgentMemberTable::STATE_ACTIVE)
			->setOrder(['TEMPLATE_ID' => 'ASC', 'USER_ID' => 'ASC'])
			->fetchAll()
		;

		$byTemplate = [];
		foreach ($rows as $row)
		{
			$byTemplate[(int)$row['TEMPLATE_ID']][] = (int)$row['USER_ID'];
		}

		return $byTemplate;
	}

	public function add(int $templateId, int $userId, int $createdBy): bool
	{
		if ($templateId <= 0 || $userId <= 0)
		{
			return false;
		}

		// The pair is the unique key, so the second write of the same pair changes nothing at all instead
		// of refusing: every field is passed explicitly, as the add strategies of the kernel ask.
		AgentMemberTable::addInsertIgnore([
			'TEMPLATE_ID' => $templateId,
			'USER_ID' => $userId,
			'STATE' => AgentMemberTable::STATE_ACTIVE,
			'IS_AUDIENCE_APPLIED' => 'N',
			'AUDIENCE_CONSTANT_IDS' => [],
			'CREATED_AT' => new DateTime(),
			'CREATED_BY' => $createdBy > 0 ? $createdBy : $userId,
		]);

		$member = $this->findMember($templateId, $userId);
		if ($member === null)
		{
			return false;
		}

		if ($member['STATE'] === AgentMemberTable::STATE_ACTIVE)
		{
			return true;
		}

		// A membership awaiting its removal comes back instead of being written anew: the value is still
		// listed in the audience of the agent, and the mark of that write has to survive with it.
		return $this->write($member['ID'], [
			'STATE' => AgentMemberTable::STATE_ACTIVE,
			'REVOKE_REQUESTED_AT' => null,
		]);
	}

	public function addBatch(int $templateId, array $userIds, int $createdBy): bool
	{
		$userIds = $this->normalizeIds($userIds);
		if ($templateId <= 0)
		{
			return false;
		}
		if ($userIds === [])
		{
			return true;
		}

		$rows = [];
		$createdAt = new DateTime();
		foreach ($userIds as $userId)
		{
			$rows[] = [
				'TEMPLATE_ID' => $templateId,
				'USER_ID' => $userId,
				'STATE' => AgentMemberTable::STATE_ACTIVE,
				'IS_AUDIENCE_APPLIED' => 'N',
				'AUDIENCE_CONSTANT_IDS' => [],
				'CREATED_AT' => $createdAt,
				'CREATED_BY' => $createdBy > 0 ? $createdBy : $userId,
			];
		}
		AgentMemberTable::addInsertIgnoreMulti($rows);
		$this->updateByFilter([
			'=TEMPLATE_ID' => $templateId,
			'@USER_ID' => $userIds,
			'=STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
		], [
			'STATE' => AgentMemberTable::STATE_ACTIVE,
			'REVOKE_REQUESTED_AT' => null,
		]);

		return AgentMemberTable::getCount([
			'=TEMPLATE_ID' => $templateId,
			'@USER_ID' => $userIds,
			'=STATE' => AgentMemberTable::STATE_ACTIVE,
		]) === count($userIds);
	}

	public function markRevokeRequested(int $templateId, int $userId): bool
	{
		$member = $this->findMember($templateId, $userId);
		if ($member === null)
		{
			return false;
		}

		if ($member['STATE'] === AgentMemberTable::STATE_PENDING_REVOKE)
		{
			return true;
		}

		return $this->write($member['ID'], [
			'STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
			'REVOKE_REQUESTED_AT' => new DateTime(),
		]);
	}

	public function markRevokeRequestedBatch(int $userId, array $templateIds, DateTime $requestedAt): bool
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($userId <= 0 || $templateIds === [])
		{
			return true;
		}

		// Only the active rows: one already awaiting its removal keeps the moment it was first asked for,
		// and its mark of the audience is none of this write either. The rows leave the selection as they
		// are written, so the pages are walked by a cursor over the key and never held whole.
		$afterId = 0;

		try
		{
			while (true)
			{
				$rows = AgentMemberTable::query()
					->setSelect(['ID'])
					->where('ID', '>', $afterId)
					->where('USER_ID', $userId)
					->whereIn('TEMPLATE_ID', $templateIds)
					->where('STATE', AgentMemberTable::STATE_ACTIVE)
					->setOrder(['ID' => 'ASC'])
					->setLimit(self::WRITE_CHUNK_SIZE)
					->fetchAll()
				;

				if ($rows === [])
				{
					return true;
				}

				$ids = array_map(static fn (array $row): int => (int)$row['ID'], $rows);
				$afterId = max($ids);

				if (!AgentMemberTable::updateMulti($ids, [
					'STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
					'REVOKE_REQUESTED_AT' => $requestedAt,
				], true)->isSuccess())
				{
					return false;
				}

				// A write that reached only a part of the rows must take the whole dismissal back with it,
				// so what the base really holds is counted back instead of being trusted to the result.
				$written = AgentMemberTable::getCount([
					'@ID' => $ids,
					'=STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
				]);
				if ($written !== count($ids))
				{
					return false;
				}

				if (count($rows) < self::WRITE_CHUNK_SIZE)
				{
					return true;
				}
			}
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function markAudienceApplied(int $templateId, int $userId, bool $applied): bool
	{
		$member = $this->findMember($templateId, $userId);
		if ($member === null)
		{
			return false;
		}

		return $this->write($member['ID'], [
			'IS_AUDIENCE_APPLIED' => $applied ? 'Y' : 'N',
		]);
	}

	public function delete(int $templateId, int $userId): bool
	{
		$member = $this->findMember($templateId, $userId);
		if ($member === null)
		{
			return false;
		}

		try
		{
			return AgentMemberTable::delete($member['ID'])->isSuccess();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function hasAnyByTemplate(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$row = AgentMemberTable::query()
			->setSelect(['ID'])
			->where('TEMPLATE_ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	public function deleteByTemplate(int $templateId): void
	{
		if ($templateId > 0)
		{
			AgentMemberTable::deleteByFilter(['=TEMPLATE_ID' => $templateId]);
		}
	}

	public function deletePending(int $templateId, array $userIds): void
	{
		$userIds = $this->normalizeIds($userIds);
		if ($templateId > 0 && $userIds !== [])
		{
			AgentMemberTable::deleteByFilter([
				'=TEMPLATE_ID' => $templateId,
				'@USER_ID' => $userIds,
				'=STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
			]);
		}
	}

	public function deletePendingByIds(array $memberIds): void
	{
		$memberIds = $this->normalizeIds($memberIds);
		if ($memberIds !== [])
		{
			AgentMemberTable::deleteByFilter([
				'@ID' => $memberIds,
				'=STATE' => AgentMemberTable::STATE_PENDING_REVOKE,
			]);
		}
	}

	public function markAudienceAppliedBatch(int $templateId, array $userIds): void
	{
		$userIds = $this->normalizeIds($userIds);
		if ($templateId > 0 && $userIds !== [])
		{
			$this->updateByFilter([
				'=TEMPLATE_ID' => $templateId,
				'@USER_ID' => $userIds,
				'=IS_AUDIENCE_APPLIED' => 'N',
			], ['IS_AUDIENCE_APPLIED' => 'Y']);
		}
	}

	public function listPendingRevoke(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		$rows = AgentMemberTable::query()
			->setSelect(['*'])
			->where('TEMPLATE_ID', $templateId)
			->where('STATE', AgentMemberTable::STATE_PENDING_REVOKE)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map([$this, 'normalizeMember'], $rows);
	}

	public function listPendingRevokeByTemplates(array $templateIds): array
	{
		$templateIds = $this->normalizeIds($templateIds);
		if ($templateIds === [])
		{
			return [];
		}

		$rows = AgentMemberTable::query()
			->setSelect(['*'])
			->whereIn('TEMPLATE_ID', $templateIds)
			->where('STATE', AgentMemberTable::STATE_PENDING_REVOKE)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		return array_map([$this, 'normalizeMember'], $rows);
	}

	public function getAudienceConstantIdsByUser(int $templateId, array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if ($templateId <= 0 || $userIds === [])
		{
			return [];
		}

		$rows = AgentMemberTable::query()->setSelect(['USER_ID', 'AUDIENCE_CONSTANT_IDS'])
			->where('TEMPLATE_ID', $templateId)->whereIn('USER_ID', $userIds)->fetchAll()
		;
		$byUser = [];
		foreach ($rows as $row)
		{
			// A legacy applied flag is not evidence that any particular constant value was inserted.
			$byUser[(int)$row['USER_ID']] = $row['AUDIENCE_CONSTANT_IDS'] ?? [];
		}

		return $byUser;
	}

	public function addAudienceConstantIds(int $templateId, array $addedByConstant): bool
	{
		$byUser = [];
		foreach ($addedByConstant as $constantId => $userIds)
		{
			foreach ($this->normalizeIds($userIds) as $userId)
			{
				$byUser[$userId][] = (string)$constantId;
			}
		}
		if ($byUser === [])
		{
			return true;
		}

		// The whole composition reaches this when the wizard has just written the constants over, so the
		// users are taken in portions: neither the read nor one IN list grows with the size of the agent.
		try
		{
			foreach (array_chunk(array_keys($byUser), self::WRITE_CHUNK_SIZE) as $chunk)
			{
				$rows = AgentMemberTable::query()->setSelect(['ID', 'USER_ID', 'AUDIENCE_CONSTANT_IDS'])
					->where('TEMPLATE_ID', $templateId)->whereIn('USER_ID', $chunk)->fetchAll()
				;
				if (count($rows) !== count($chunk))
				{
					return false;
				}
				$groups = [];
				foreach ($rows as $row)
				{
					$constantIds = array_values(array_unique([
						...($row['AUDIENCE_CONSTANT_IDS'] ?? []),
						...$byUser[(int)$row['USER_ID']],
					]));
					sort($constantIds);
					$key = \Bitrix\Main\Web\Json::encode($constantIds);
					$groups[$key]['constantIds'] = $constantIds;
					$groups[$key]['memberIds'][] = (int)$row['ID'];
				}
				foreach ($groups as $group)
				{
					if (!AgentMemberTable::updateMulti($group['memberIds'], [
						'AUDIENCE_CONSTANT_IDS' => $group['constantIds'],
						'IS_AUDIENCE_APPLIED' => 'Y',
					], true)->isSuccess())
					{
						return false;
					}
				}
			}
		}
		catch (\Throwable)
		{
			return false;
		}

		return true;
	}

	public function listByUser(int $userId): array
	{
		if ($userId <= 0)
		{
			return [];
		}

		$rows = AgentMemberTable::query()
			->setSelect(['*'])
			->where('USER_ID', $userId)
			->setOrder(['TEMPLATE_ID' => 'ASC'])
			->fetchAll()
		;

		return array_map([$this, 'normalizeMember'], $rows);
	}

	/**
	 * Writes every row the filter selects, page by page.
	 *
	 * The pages are walked by a cursor over the key and not by an offset: every caller of this writes a
	 * field the filter stands on, so the row leaves the selection as it is written and a page taken by its
	 * number would step over the rows that moved up. The pass stays inside the transaction of the caller.
	 *
	 * @return list<int> the rows this call wrote, in the order of their ids
	 */
	private function updateByFilter(array $filter, array $fields): array
	{
		$written = [];
		$afterId = 0;

		while (true)
		{
			$rows = AgentMemberTable::getList([
				'select' => ['ID'],
				'filter' => ['>ID' => $afterId] + $filter,
				'order' => ['ID' => 'ASC'],
				'limit' => self::WRITE_CHUNK_SIZE,
			])->fetchAll();

			if ($rows === [])
			{
				return $written;
			}

			$ids = array_map(static fn (array $row): int => (int)$row['ID'], $rows);
			$afterId = max($ids);

			if (!AgentMemberTable::updateMulti($ids, $fields, true)->isSuccess())
			{
				throw new \RuntimeException('Unable to update agent memberships');
			}

			$written = [...$written, ...$ids];

			// A page that came back short is the last one: a set that fits in a single page costs exactly
			// what it cost before the pages, one read and one write.
			if (count($rows) < self::WRITE_CHUNK_SIZE)
			{
				return $written;
			}
		}
	}

	private function write(int $id, array $fields): bool
	{
		try
		{
			return AgentMemberTable::update($id, $fields)->isSuccess();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function normalizeMember(array $row): array
	{
		$row['ID'] = (int)$row['ID'];
		$row['TEMPLATE_ID'] = (int)$row['TEMPLATE_ID'];
		$row['USER_ID'] = (int)$row['USER_ID'];
		$row['CREATED_BY'] = (int)$row['CREATED_BY'];

		return $row;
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
}
