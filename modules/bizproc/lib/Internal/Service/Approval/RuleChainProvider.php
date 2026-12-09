<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Internal\Repository\Approval\RuleSetRepository;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;
use Bitrix\Bizproc\Public\Service\Approval\RuleSetAccessService;

/**
 * The sets that get to decide a task of one employee, in the order they get to decide it: their own set
 * opens the chain, the sets their heads handed them follow it. A personal rule therefore always covers a
 * rule handed from above, and the first rule that holds is the one that acts.
 *
 * Subordination is asked again for every set instead of being taken from the assignment row: a head who
 * no longer leads the employee stops deciding for them the moment the structure says so, while the row
 * itself is left alone for that head to see and remove.
 *
 * The chain is where the feature is switched off in one place: a portal without the flag, an employee
 * who turned the automation off and a set left without a single rule all get nothing to decide with.
 */
class RuleChainProvider
{
	/**
	 * How many executors of a task have their sets and rules read and held at once. The executors are
	 * bounded by nothing, so the memory of a stage is bounded by the portion instead of by the task.
	 */
	public const PERFORMERS_PORTION = 50;

	/** @var array<int, RuleSetAccessService> memoized per head: one task asks about the same head twice */
	private array $accessServices = [];

	/** @var array<int, int> the executors of the task being analysed by their position, {@see self::rememberPerformers()} */
	private array $performers = [];

	/** @var array<int, RuleSet[]> the chains of the executors of the portion read last */
	private array $chains = [];

	/** The number of the portion {@see self::$chains} holds, null before the first read. */
	private ?int $portion = null;

	public function __construct(
		private readonly RuleSetRepository $repository = new RuleSetRepository(),
		private readonly AvailabilityService $availability = new AvailabilityService(),
	)
	{
	}

	/**
	 * The executors of the task about to be analysed, in the order the stage walks them. Their chains are
	 * read by portions of {@see self::PERFORMERS_PORTION}: the first executor of a portion
	 * {@see self::getChain()} is asked about reads the chains of the whole portion by one batch, the rest
	 * of it is answered out of that batch, and the portion before it is let go. One set handed to a
	 * department is otherwise read as many times as the department has people, and the chains of all of
	 * them at once would hold as much memory as the department is large.
	 *
	 * The memory belongs to one task and to one stage of its run: the next task remembers its own
	 * executors, and an employee nobody remembered has their chain read for them alone, as before.
	 *
	 * @param int[] $userIds
	 */
	public function rememberPerformers(array $userIds): void
	{
		$this->performers = array_flip($this->normalizeIds($userIds));
		$this->chains = [];
		$this->portion = null;
	}

	/**
	 * @return RuleSet[]
	 */
	public function getChain(int $userId): array
	{
		if (!isset($this->performers[$userId]))
		{
			return $this->chainsOf([$userId])[$userId] ?? [];
		}

		$portion = intdiv($this->performers[$userId], self::PERFORMERS_PORTION);
		if ($portion !== $this->portion)
		{
			// the portion before is let go ahead of the read, so two of them are never held at once
			$this->chains = [];
			$this->chains = $this->chainsOf(array_slice(
				array_keys($this->performers),
				$portion * self::PERFORMERS_PORTION,
				self::PERFORMERS_PORTION,
			));
			$this->portion = $portion;
		}

		return $this->chains[$userId] ?? [];
	}

	/**
	 * The chain of each of the given employees, by the employee and without the ones left with nothing to
	 * decide by. The sets of all of them are read by a fixed couple of statements; what costs something
	 * per person - the switch of the employee and the subordination of the head who handed them a set -
	 * is asked the way {@see self::getChain()} asks it, in the same order.
	 *
	 * @param int[] $userIds
	 * @return array<int, RuleSet[]>
	 */
	private function chainsOf(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		$this->availability->rememberUserSwitches($userIds);

		$userIds = array_values(array_filter(
			$userIds,
			fn(int $userId) => $this->availability->isEnabledForUser($userId),
		));

		if (!$userIds)
		{
			return [];
		}

		$ownSets = $this->repository->ownSetsOf($userIds);
		$assignedSets = $this->repository->assignedSetsOf($userIds);

		$chains = [];
		foreach ($userIds as $userId)
		{
			$chain = [];

			$ownSet = $ownSets[$userId] ?? null;
			if ($ownSet !== null && $this->decides($ownSet))
			{
				$chain[] = $ownSet;
			}

			foreach ($assignedSets[$userId] ?? [] as $set)
			{
				if ($this->isApplicable($set, $userId))
				{
					$chain[] = $set;
				}
			}

			if ($chain)
			{
				$chains[$userId] = $chain;
			}
		}

		return $chains;
	}

	/**
	 * Whether anything would decide the tasks of the employee at all - the question of a caller that
	 * needs the answer and not the rules behind it, such as the mark of the automation in the list of
	 * processes. Asked of the same sets the chain is built of, so a set the chain leaves out answers
	 * nothing here either, and the rules of those sets are not read for it.
	 */
	public function hasChain(int $userId): bool
	{
		return $this->usersWithChain([$userId]) !== [];
	}

	/**
	 * The employees among the given ones the automation has something to decide a task of with, in the
	 * order they were given.
	 *
	 * The question of a caller holding the executors of one task, and their number is bounded by nothing:
	 * a task of a department reaches everybody in it. So the sets of all of them are selected by a fixed
	 * couple of reads instead of a chain of sets per person, and what does cost something per person -
	 * the switch of the employee and the subordination of the head who handed them a set - is asked only
	 * about the ones a set was found for.
	 *
	 * The answer is the one {@see self::getChain()} would give for each of them, one by one: an active
	 * own set, or an active set of a head who still leads them.
	 *
	 * @param int[] $userIds
	 * @return list<int>
	 */
	public function usersWithChain(array $userIds): array
	{
		$userIds = $this->normalizeIds($userIds);
		if (!$userIds || !$this->availability->isEnabledForPortal())
		{
			return [];
		}

		$withOwnSet = array_flip($this->repository->withActiveOwnSet($userIds));

		$withoutOwnSet = array_values(
			array_filter($userIds, static fn(int $userId) => !isset($withOwnSet[$userId])),
		);
		$heads = $withoutOwnSet ? $this->repository->headsOfActiveAssignedSets($withoutOwnSet) : [];

		// the switch is asked about only where a set was found, so only those are read at once
		$this->availability->rememberUserSwitches(array_values(array_filter(
			$userIds,
			static fn(int $userId) => isset($withOwnSet[$userId]) || isset($heads[$userId]),
		)));

		$selected = [];
		foreach ($userIds as $userId)
		{
			$hasOwnSet = isset($withOwnSet[$userId]);
			if (!$hasOwnSet && !isset($heads[$userId]))
			{
				continue;
			}

			if (!$this->availability->isEnabledForUser($userId))
			{
				continue;
			}

			if ($hasOwnSet || $this->isHandedByAnyCurrentHead($heads[$userId] ?? [], $userId))
			{
				$selected[] = $userId;
			}
		}

		return $selected;
	}

	private function isApplicable(RuleSet $set, int $userId): bool
	{
		return $this->decides($set) && $this->isHandedByCurrentHead($set, $userId);
	}

	/**
	 * Whether the set has anything to decide a task by at all. A set the employee emptied is switched on
	 * and named, and the editor keeps it that way on purpose - emptying it is how they stop the
	 * automation without losing the name - but it holds no rule, so it decides nothing. In the chain it
	 * would send every approval task of theirs into the queue, where the document is read whole for a
	 * walk that cannot end in an outcome.
	 */
	private function decides(RuleSet $set): bool
	{
		return $set->isActive && $set->rules !== [];
	}

	private function isHandedByCurrentHead(RuleSet $set, int $userId): bool
	{
		if ($set->assignedBy === null || $set->assignedBy <= 0)
		{
			return false;
		}

		return $this->accessServiceOf($set->assignedBy)->canAssignTo($userId);
	}

	/**
	 * @param int[] $headIds
	 */
	private function isHandedByAnyCurrentHead(array $headIds, int $userId): bool
	{
		foreach ($headIds as $headId)
		{
			if ($this->accessServiceOf($headId)->canAssignTo($userId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param int[] $userIds
	 * @return list<int>
	 */
	private function normalizeIds(array $userIds): array
	{
		// the list is the executors of one task and its length is bounded by nothing, so the employees
		// already seen are kept as keys: a scan of what is normalized would cost the square of the list
		$seen = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$seen[$userId] = true;
			}
		}

		return array_keys($seen);
	}

	private function accessServiceOf(int $headId): RuleSetAccessService
	{
		return $this->accessServices[$headId] ??= $this->createAccessService($headId);
	}

	protected function createAccessService(int $headId): RuleSetAccessService
	{
		return new RuleSetAccessService($headId);
	}
}
