<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Approval;

use Bitrix\Bizproc\Internal\Model\Approval\RuleSetTable;
use Bitrix\Bizproc\Internal\Model\Approval\RuleSetUserTable;
use Bitrix\Bizproc\Internal\Model\Approval\RuleTable;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\ConditionGroup;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Rule;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of the rule sets. A set is the unit of the write: its rules are replaced wholesale, so the
 * order of the rules and of the groups inside them is the order the employee gave them and nothing else
 * can leave half of a set behind.
 */
class RuleSetRepository
{
	/** The refusal of the storage to give one employee a second set of their own. */
	private const ERROR_DUPLICATE_OWNER = 'BIZPROC_APPROVAL_RULE_SET_DUPLICATE_OWNER';

	public function getOwnSet(int $userId): ?RuleSet
	{
		return $this->ownSetsOf([$userId])[$userId] ?? null;
	}

	/**
	 * The own set of each of the given employees, by its owner: the very set {@see self::getOwnSet()}
	 * gives, rules included.
	 *
	 * Read by one couple of statements for everybody given: the caller holds a portion of the executors
	 * of one task {@see \Bitrix\Bizproc\Internal\Service\Approval\RuleChainProvider::PERFORMERS_PORTION},
	 * and the rules of the whole portion are hydrated at once.
	 *
	 * @param int[] $userIds
	 * @return array<int, RuleSet>
	 */
	public function ownSetsOf(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if (!$userIds)
		{
			return [];
		}

		$rows = RuleSetTable::getList([
			'filter' => ['@OWNER_ID' => $userIds],
			'order' => ['OWNER_ID' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		$firstOfOwner = [];
		foreach ($rows as $row)
		{
			$firstOfOwner[(int)$row['OWNER_ID']] ??= $row;
		}

		if (!$firstOfOwner)
		{
			return [];
		}

		$rulesBySet = $this->rulesOfSets(array_map(static fn(array $row) => (int)$row['ID'], $firstOfOwner));

		$sets = [];
		foreach ($firstOfOwner as $ownerId => $row)
		{
			$sets[$ownerId] = $this->hydrateSet($row, $rulesBySet);
		}

		return $sets;
	}

	/**
	 * The sets handed to the employee by their heads, in the order of ADR Q2 - the smaller id of the set
	 * first. A set the employee owns is not one of them even when it carries an assignment row: their own
	 * set opens the chain by itself.
	 *
	 * @return RuleSet[]
	 */
	public function getAssignedSets(int $userId): array
	{
		return $this->assignedSetsOf([$userId])[$userId] ?? [];
	}

	/**
	 * The sets handed to each of the given employees by their heads, by the employee: the very sets
	 * {@see self::getAssignedSets()} gives, in the same order.
	 *
	 * Read by one triple of statements for everybody given, rules included: a head hands one set to the
	 * whole department, and reading it per subordinate is reading the same set as many times as the
	 * department has people. The caller gives a bounded portion of the executors of one task
	 * {@see \Bitrix\Bizproc\Internal\Service\Approval\RuleChainProvider::PERFORMERS_PORTION}.
	 *
	 * @param int[] $userIds
	 * @return array<int, RuleSet[]>
	 */
	public function assignedSetsOf(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if (!$userIds)
		{
			return [];
		}

		$assignments = RuleSetUserTable::getList([
			'select' => ['SET_ID', 'USER_ID', 'ASSIGNED_BY'],
			'filter' => ['@USER_ID' => $userIds],
			'order' => ['SET_ID' => 'ASC'],
		])->fetchAll();

		if (!$assignments)
		{
			return [];
		}

		$assignedBy = [];
		foreach ($assignments as $assignment)
		{
			$assignedBy[(int)$assignment['USER_ID']][(int)$assignment['SET_ID']] = (int)$assignment['ASSIGNED_BY'];
		}

		$setIds = $this->normalizeIds(
			array_map(static fn(array $assignment) => (int)$assignment['SET_ID'], $assignments),
		);

		$rows = RuleSetTable::getList([
			'filter' => ['@ID' => $setIds],
			'order' => ['ID' => 'ASC'],
		])->fetchAll();

		if (!$rows)
		{
			return [];
		}

		$rowOfSet = [];
		foreach ($rows as $row)
		{
			$rowOfSet[(int)$row['ID']] = $row;
		}

		$rulesBySet = $this->rulesOfSets(array_keys($rowOfSet));

		$sets = [];
		foreach ($assignedBy as $userId => $headOfSet)
		{
			foreach ($headOfSet as $setId => $headId)
			{
				$row = $rowOfSet[$setId] ?? null;
				if ($row === null || (int)$row['OWNER_ID'] === $userId)
				{
					continue;
				}

				$sets[$userId][] = $this->hydrateSet($row, $rulesBySet, $headId);
			}
		}

		return $sets;
	}

	/**
	 * The employees among the given ones whose own set is in their chain: the set the chain takes is the
	 * first one they own - the same one {@see self::getOwnSet()} reads - and it is taken while it is
	 * switched on and carries at least one rule.
	 *
	 * Read without the rules of the sets and by a couple of statements for everybody: the caller is
	 * selecting the employees the automation has anything to decide for, and the rules of the ones it
	 * has are read by the run itself - all this asks of them is whether there is any.
	 *
	 * @param int[] $userIds
	 * @return list<int>
	 */
	public function withActiveOwnSet(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if (!$userIds)
		{
			return [];
		}

		$rows = RuleSetTable::getList([
			'select' => ['ID', 'OWNER_ID', 'IS_ACTIVE'],
			'filter' => ['@OWNER_ID' => $userIds],
			'order' => ['OWNER_ID' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		$firstOfOwner = [];
		$answered = [];
		foreach ($rows as $row)
		{
			$ownerId = (int)$row['OWNER_ID'];
			if (isset($answered[$ownerId]))
			{
				continue;
			}

			$answered[$ownerId] = true;
			if ($row['IS_ACTIVE'] === 'Y')
			{
				$firstOfOwner[(int)$row['ID']] = $ownerId;
			}
		}

		$withRules = $this->setsWithRules(array_keys($firstOfOwner));

		$owners = [];
		foreach ($firstOfOwner as $setId => $ownerId)
		{
			if (isset($withRules[$setId]))
			{
				$owners[] = $ownerId;
			}
		}

		return $owners;
	}

	/**
	 * The heads who handed each of the given employees a set that is switched on and carries at least one
	 * rule, by the employee and in the order of the sets - the same sets {@see self::getAssignedSets()}
	 * builds the chain of, without their rules. A set the employee owns is not one of them here either.
	 *
	 * Whether a head still leads the employee is not asked here: subordination belongs to the structure
	 * and not to the storage of the sets, and the caller asks it of the heads this selection left.
	 *
	 * @param int[] $userIds
	 * @return array<int, list<int>>
	 */
	public function headsOfActiveAssignedSets(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if (!$userIds)
		{
			return [];
		}

		$assignments = RuleSetUserTable::getList([
			'select' => ['SET_ID', 'USER_ID', 'ASSIGNED_BY'],
			'filter' => ['@USER_ID' => $userIds],
			'order' => ['SET_ID' => 'ASC'],
		])->fetchAll();

		if (!$assignments)
		{
			return [];
		}

		$ownerOfActiveSet = $this->ownersOfActiveSets(
			array_map(static fn(array $assignment) => (int)$assignment['SET_ID'], $assignments),
		);

		$heads = [];
		foreach ($assignments as $assignment)
		{
			$setId = (int)$assignment['SET_ID'];
			$userId = (int)$assignment['USER_ID'];
			$assignedBy = (int)$assignment['ASSIGNED_BY'];

			$owner = $ownerOfActiveSet[$setId] ?? null;
			if ($owner === null || $owner === $userId || $assignedBy <= 0)
			{
				continue;
			}

			$heads[$userId][] = $assignedBy;
		}

		foreach ($heads as $userId => $headIds)
		{
			$heads[$userId] = array_values(array_unique($headIds));
		}

		return $heads;
	}

	/**
	 * Writes the set and replaces its rules with the ones it carries. Everything happens in one
	 * transaction: a rule the storage refuses leaves the set with the rules it had.
	 *
	 * A first save that lost a race - two tabs of the employee, a request sent twice - is written into the
	 * row that won it instead of adding a second one. The storage keeps one set per owner, and a row the
	 * owner cannot see is worse than a write they did not expect: the reads take the set of the smaller id,
	 * so the loser of the race would be invisible in the editor while the hand-out reached it by the
	 * identifier this very save gave back. The second write is what a save a moment later would have been.
	 */
	public function save(RuleSet $set): Result
	{
		$written = $this->write($set);

		if ($set->id !== null || !self::refusedAsDuplicate($written))
		{
			return $written;
		}

		$ownSetId = $this->ownSetIdOf($set->ownerId);
		if ($ownSetId === null)
		{
			return $written;
		}

		return $this->write(new RuleSet(
			id: $ownSetId,
			ownerId: $set->ownerId,
			name: $set->name,
			isActive: $set->isActive,
			rules: $set->rules,
			assignedBy: $set->assignedBy,
		));
	}

	private function write(RuleSet $set): Result
	{
		$result = new Result();

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			$setId = $this->persistSet($set);

			RuleTable::deleteByFilter(['=SET_ID' => $setId]);
			foreach ($set->rules as $rule)
			{
				$this->addRule($setId, $rule);
			}

			$connection->commitTransaction();

			return $result->setData(['id' => $setId]);
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			return $result->addError(new Error(
				$exception->getMessage(),
				$exception instanceof DuplicateEntryException ? self::ERROR_DUPLICATE_OWNER : 0,
			));
		}
	}

	/**
	 * Whether the write was refused because the owner already has a set. The storage says so and not the
	 * read before the write: between the two the employee is one request of their own away from a set.
	 */
	private static function refusedAsDuplicate(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			if ($error->getCode() === self::ERROR_DUPLICATE_OWNER)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The set of the owner the reads of the chain and of the editor take, by id and without its rules
	 * {@see self::ownSetsOf()}.
	 */
	private function ownSetIdOf(int $ownerId): ?int
	{
		$row = RuleSetTable::getList([
			'select' => ['ID'],
			'filter' => ['=OWNER_ID' => $ownerId],
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		return $row ? (int)$row['ID'] : null;
	}

	/**
	 * Removes the set with its rules and with every assignment of it: an assignment of a set that is gone
	 * would keep the set in the chain of a subordinate forever.
	 */
	public function delete(int $setId): Result
	{
		$result = new Result();

		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			RuleTable::deleteByFilter(['=SET_ID' => $setId]);
			RuleSetUserTable::deleteByFilter(['=SET_ID' => $setId]);

			$deleted = RuleSetTable::delete($setId);
			if (!$deleted->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $deleted->getErrorMessages()));
			}

			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$this->rollback($connection);

			return $result->addError(new Error($exception->getMessage()));
		}
	}

	/**
	 * @param int[] $userIds
	 */
	public function assign(int $setId, array $userIds, int $assignedBy): Result
	{
		$result = new Result();

		$userIds = $this->normalizeIds($userIds);
		if (!$userIds)
		{
			return $result;
		}

		$stored = $this->assignedUserIds($setId, $userIds);

		$rows = [];
		foreach (array_diff($userIds, $stored) as $userId)
		{
			$rows[] = [
				'SET_ID' => $setId,
				'USER_ID' => $userId,
				'ASSIGNED_BY' => $assignedBy,
				'ASSIGNED_DATE' => new DateTime(),
			];
		}

		if (!$rows)
		{
			return $result;
		}

		// one statement for the whole hand-out: a head hands a set to every employee of their department
		// at once, and the table has no events a row-by-row write would be needed for
		$added = RuleSetUserTable::addMulti($rows, true);
		if (!$added->isSuccess())
		{
			$result->addError(new Error(implode('; ', $added->getErrorMessages())));
		}

		return $result;
	}

	/**
	 * @param int[] $userIds
	 */
	public function unassign(int $setId, array $userIds): Result
	{
		$userIds = $this->normalizeIds($userIds);
		if ($userIds)
		{
			RuleSetUserTable::deleteByFilter(['=SET_ID' => $setId, '@USER_ID' => $userIds]);
		}

		return new Result();
	}

	private function persistSet(RuleSet $set): int
	{
		$fields = [
			'OWNER_ID' => $set->ownerId,
			'NAME' => $set->name,
			'IS_ACTIVE' => $set->isActive,
			'MODIFIED' => new DateTime(),
		];

		if ($set->id === null)
		{
			$added = RuleSetTable::add($fields + ['CREATED_DATE' => new DateTime()]);
			if (!$added->isSuccess())
			{
				throw new \RuntimeException(implode('; ', $added->getErrorMessages()));
			}

			return (int)$added->getId();
		}

		$updated = RuleSetTable::update($set->id, $fields);
		if (!$updated->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $updated->getErrorMessages()));
		}

		return $set->id;
	}

	private function addRule(int $setId, Rule $rule): void
	{
		$groups = [];
		foreach ($this->sortedGroups($rule->groups) as $group)
		{
			$groups[] = $group->toArray();
		}

		$added = RuleTable::add([
			'SET_ID' => $setId,
			'SORT' => $rule->sort,
			'LOGIC' => $rule->logic,
			'OUTCOME' => $rule->outcome,
			'DOCUMENT_TYPE' => $rule->documentType,
			'GROUPS' => $groups,
		]);

		if (!$added->isSuccess())
		{
			throw new \RuntimeException(implode('; ', $added->getErrorMessages()));
		}
	}

	/**
	 * @param int[] $setIds
	 * @return array<int, int> the owner of every set of the given ones that the chain would take - switched
	 *         on and with a rule in it - by set
	 */
	private function ownersOfActiveSets(array $setIds): array
	{
		$setIds = $this->normalizeIds($setIds);
		if (!$setIds)
		{
			return [];
		}

		$rows = RuleSetTable::getList([
			'select' => ['ID', 'OWNER_ID', 'IS_ACTIVE'],
			'filter' => ['@ID' => $setIds],
		])->fetchAll();

		$owners = [];
		foreach ($rows as $row)
		{
			if ($row['IS_ACTIVE'] === 'Y')
			{
				$owners[(int)$row['ID']] = (int)$row['OWNER_ID'];
			}
		}

		return array_intersect_key($owners, $this->setsWithRules(array_keys($owners)));
	}

	/**
	 * The sets among the given ones that carry at least one rule, as a lookup. A set with none decides
	 * nothing and is out of the chain, so the selection of the employees the automation has something to
	 * decide for must not count it either {@see \Bitrix\Bizproc\Internal\Service\Approval\RuleChainProvider}.
	 *
	 * One statement for every set asked about, and it reads the ids alone: the rules themselves belong
	 * to the run.
	 *
	 * @param int[] $setIds
	 * @return array<int, true>
	 */
	private function setsWithRules(array $setIds): array
	{
		$setIds = $this->normalizeIds($setIds);
		if (!$setIds)
		{
			return [];
		}

		$rows = RuleTable::getList([
			'select' => ['SET_ID'],
			'filter' => ['@SET_ID' => $setIds],
			'group' => ['SET_ID'],
		])->fetchAll();

		$withRules = [];
		foreach ($rows as $row)
		{
			$withRules[(int)$row['SET_ID']] = true;
		}

		return $withRules;
	}

	/**
	 * @param int[] $setIds
	 * @return array<int, Rule[]> rules by the id of their set, each list in SORT order
	 */
	private function rulesOfSets(array $setIds): array
	{
		if (!$setIds)
		{
			return [];
		}

		$rows = RuleTable::getList([
			'filter' => ['@SET_ID' => $setIds],
			'order' => ['SET_ID' => 'ASC', 'SORT' => 'ASC', 'ID' => 'ASC'],
		])->fetchAll();

		$rules = [];
		foreach ($rows as $row)
		{
			$rules[(int)$row['SET_ID']][] = $this->hydrateRule($row);
		}

		return $rules;
	}

	/**
	 * IS_ACTIVE is compared to the letter it is stored as, not cast: a row read as an array carries the
	 * stored value of the field, and casting it would turn the 'N' of a switched-off set into true.
	 *
	 * @param array<int, Rule[]> $rulesBySet
	 */
	private function hydrateSet(array $row, array $rulesBySet, ?int $assignedBy = null): RuleSet
	{
		$setId = (int)$row['ID'];

		return new RuleSet(
			id: $setId,
			ownerId: (int)$row['OWNER_ID'],
			name: (string)$row['NAME'],
			isActive: $row['IS_ACTIVE'] === 'Y',
			rules: $rulesBySet[$setId] ?? [],
			assignedBy: $assignedBy,
		);
	}

	private function hydrateRule(array $row): Rule
	{
		$groups = [];
		foreach (is_array($row['GROUPS'] ?? null) ? $row['GROUPS'] : [] as $group)
		{
			if (is_array($group))
			{
				$groups[] = ConditionGroup::fromArray($group);
			}
		}

		$documentType = $row['DOCUMENT_TYPE'] ?? null;

		return new Rule(
			id: (int)$row['ID'],
			sort: (int)$row['SORT'],
			logic: (string)$row['LOGIC'],
			outcome: (string)$row['OUTCOME'],
			documentType: $documentType === null || $documentType === '' ? null : (string)$documentType,
			groups: $this->sortedGroups($groups),
		);
	}

	/**
	 * @param ConditionGroup[] $groups
	 * @return ConditionGroup[]
	 */
	private function sortedGroups(array $groups): array
	{
		$groups = array_values($groups);
		usort($groups, static fn(ConditionGroup $a, ConditionGroup $b) => $a->sort <=> $b->sort);

		return $groups;
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function assignedUserIds(int $setId, array $userIds): array
	{
		$rows = RuleSetUserTable::getList([
			'select' => ['USER_ID'],
			'filter' => ['=SET_ID' => $setId, '@USER_ID' => $userIds],
		])->fetchAll();

		return array_map(static fn(array $row) => (int)$row['USER_ID'], $rows);
	}

	/**
	 * @return int[]
	 */
	private function normalizeIds(array $ids): array
	{
		$normalized = [];
		foreach ($ids as $id)
		{
			if ((int)$id > 0)
			{
				$normalized[] = (int)$id;
			}
		}

		return array_values(array_unique($normalized));
	}

	/**
	 * A rollback nested in a transaction of the caller rolls the write back to its savepoint and then
	 * reports the nesting by throwing. The write is undone either way and the caller learns of the failure
	 * from the Result, so the signal is not let out in place of that Result.
	 */
	private function rollback(\Bitrix\Main\DB\Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}
}
