<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User\Iterator;

use Bitrix\Bizproc\BaseType\Value\UserIteratorStep;
use Bitrix\Bizproc\Integration\HumanResources\Structure\HumanResourcesStructureGateway;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureAuthorityResolver;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureBranch;
use Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ChainPlan;
use Bitrix\Bizproc\Internal\Service\User\UserSelectionService;
use Bitrix\Main\Application;

/**
 * The chain of the structure read lazily, with the rules of {@see StructureAuthorityResolver::resolveChain()}:
 * step k is the k-th authorized level, the branches follow one another in the order of the author, an
 * employee answers once. A branch is climbed only when a step of it is asked for, and the availability of a
 * step is read when the step is computed: a step left without anybody is skipped. The reserve is one step
 * given only to a chain that has given nothing at all. A branch the portal does not give in the hit of the read is
 * skipped, and a failure of the structure ends the chain: no step and no reserve follow it. A step names its
 * level, and the chain goes on after the level of the last step given out: whoever of a level passed is back
 * gets no step. A reading of the whole chain reads the availability of the levels of a branch in one batch.
 *
 * Rules: userId, branches, maxSteps, reserve, skipAbsent, skipTimeman, skipAbsentReserve, skipTimemanReserve.
 */
final class StructureUserIteratorStepSource implements PositionedUserIteratorStepSource
{
	public const BRANCH_TEAM = StructureBranch::Team->value;
	public const BRANCH_DEPARTMENT = StructureBranch::Department->value;

	/** @var array<string, list<array{users: int[], nodes: array<int, list<string>>}>|null> */
	private array $climbs = [];

	public function __construct(
		private readonly StructureAuthorityResolver $resolver,
		private readonly UserSelectionService $selection,
	)
	{
	}

	/**
	 * The branches the rules climb, in the order of the author: {@see self::BRANCH_TEAM} or
	 * {@see self::BRANCH_DEPARTMENT}. A print names them without reading the structure.
	 *
	 * @return list<string>
	 */
	public static function branches(array $rules): array
	{
		return array_map(
			static fn(StructureBranch $branch): string => $branch->value,
			StructureBranch::tryListFromProperty($rules['branches'] ?? []),
		);
	}

	public static function createDefault(): self
	{
		return new self(
			new StructureAuthorityResolver(new HumanResourcesStructureGateway()),
			UserSelectionService::createDefault(),
		);
	}

	public function steps(array $rules, array $issued): \Generator
	{
		yield from $this->stepsAfter($rules, $issued, null);
	}

	public function stepsAfter(array $rules, array $issued, ?array $position): \Generator
	{
		$limit = self::limit($rules);
		$given = count($issued);
		if ($given >= $limit)
		{
			return;
		}

		[$skipAbsent, $skipTimeman] = self::skipFlags($rules);
		$taken = self::takenBy($issued);

		// The chain is read in any hit its consumer runs in, outside of the catch of the selection node: a
		// failure of the structure ends the chain here and is not an error of the hit, which the engine would
		// not turn into a fault of the node and which would leave the process hanging.
		try
		{
			foreach ($this->levels($rules, $position) as $level)
			{
				$newcomers = self::takeNewcomers($level['users'], $taken);
				if ($newcomers === [])
				{
					continue;
				}

				$available = $this->selection->filterAvailable($newcomers, $skipAbsent, $skipTimeman);
				if ($available === [])
				{
					continue;
				}

				yield new UserIteratorStep(
					$available,
					filteredOut: count($newcomers) - count($available),
					position: $level['position'],
				);

				$given++;
				if ($given >= $limit)
				{
					return;
				}
			}

			$reserve = $issued === [] && $given === 0 ? $this->reserve($rules) : null;
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return;
		}

		if ($reserve !== null)
		{
			yield $reserve;
		}
	}

	/**
	 * The steps of {@see self::stepsAfter()} for a reading of the whole chain: the newcomers of the levels of a
	 * branch are collected first and their availability is read in one batch per branch, a level left with
	 * nobody costs no query. The next branch is climbed only when the reading goes on to it.
	 */
	public function readAfter(array $rules, array $issued, ?array $position): \Generator
	{
		$limit = self::limit($rules);
		$given = count($issued);
		if ($given >= $limit)
		{
			return;
		}

		[$skipAbsent, $skipTimeman] = self::skipFlags($rules);
		$taken = self::takenBy($issued);

		$climbs = $this->climbsAfter($rules, $position);
		$first = true;
		while (true)
		{
			try
			{
				// the next branch is climbed only after the steps of this one are read
				if ($first)
				{
					$climbs->rewind();
					$first = false;
				}
				else
				{
					$climbs->next();
				}

				if (!$climbs->valid())
				{
					break;
				}

				$levels = [];
				$candidates = [];
				foreach ($climbs->current() as $level)
				{
					$newcomers = self::takeNewcomers($level['users'], $taken);
					if ($newcomers !== [])
					{
						$levels[] = ['users' => $newcomers, 'position' => $level['position']];
						array_push($candidates, ...$newcomers);
					}
				}

				$available = $candidates === []
					? []
					: array_fill_keys($this->selection->filterAvailable($candidates, $skipAbsent, $skipTimeman), true)
				;
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);

				return;
			}

			foreach ($levels as $level)
			{
				$step = array_values(array_filter(
					$level['users'],
					static fn(int $userId): bool => isset($available[$userId]),
				));
				if ($step === [])
				{
					continue;
				}

				yield new UserIteratorStep(
					$step,
					filteredOut: count($level['users']) - count($step),
					position: $level['position'],
				);

				$given++;
				if ($given >= $limit)
				{
					return;
				}
			}
		}

		if ($issued !== [] || $given > 0)
		{
			return;
		}

		try
		{
			$reserve = $this->reserve($rules);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return;
		}

		if ($reserve !== null)
		{
			yield $reserve;
		}
	}

	/**
	 * The reserve reads the availability as a level does and fails the same way: the caller ends the chain.
	 */
	private function reserve(array $rules): ?UserIteratorStep
	{
		[$skipAbsent, $skipTimeman] = self::skipFlags($rules);
		$reserve = $this->selection->selectWithReserve(
			[],
			self::userIds($rules['reserve'] ?? []),
			$skipAbsent,
			$skipTimeman,
			(bool)($rules['skipAbsentReserve'] ?? false),
			(bool)($rules['skipTimemanReserve'] ?? false),
		);

		return $reserve['users'] === []
			? null
			: new UserIteratorStep($reserve['users'], true, $reserve['filteredOut'])
		;
	}

	/**
	 * @return \Generator<int, array{users: int[], nodes: array, position: array{branch: string, nodes: list<int>}}>
	 */
	private function levels(array $rules, ?array $position): \Generator
	{
		foreach ($this->climbsAfter($rules, $position) as $levels)
		{
			yield from $levels;
		}
	}

	/**
	 * The levels of the walk after $position, a list per branch: the branches before its branch are not
	 * climbed, in its branch the levels up to the first one holding a node of the position are passed. A level
	 * is named by its nodes and not by its index: the climb is read anew, and a node that lost its authority
	 * shifts the levels above it. When no level holds a node of the position any more, the branch is walked
	 * from its start and only the employees given out are skipped. A position the rules do not know is no
	 * position. A branch is climbed when the generator comes to it.
	 *
	 * @return \Generator<int, list<array{users: int[], nodes: array, position: array}>>
	 */
	private function climbsAfter(array $rules, ?array $position): \Generator
	{
		$userId = (int)($rules['userId'] ?? 0);
		if ($userId <= 0)
		{
			return;
		}

		$branches = StructureBranch::tryListFromProperty($rules['branches'] ?? []);
		$after = self::knownPosition($position, $branches);

		foreach ($branches as $branch)
		{
			if ($after !== null && $branch->value !== $after['branch'])
			{
				continue;
			}

			$key = $userId . ':' . $branch->value;
			if (!array_key_exists($key, $this->climbs))
			{
				// a branch the portal no longer gives is skipped, as the selection node skips it
				$this->climbs[$key] = $this->resolver->isAvailable($branch)
					? $this->resolver->climbLevels($userId, $branch)
					: null
				;
			}

			$levels = [];
			foreach ($this->climbs[$key] ?? [] as $level)
			{
				$level['position'] = ['branch' => $branch->value, 'nodes' => array_keys($level['nodes'] ?? [])];
				$levels[] = $level;
			}

			if ($after !== null)
			{
				$passed = self::levelOfNodes($levels, $after['nodes']);
				if ($passed !== null)
				{
					$levels = array_slice($levels, $passed + 1);
				}
				$after = null;
			}

			yield $levels;
		}
	}

	/**
	 * A position of a value saved with the index of its level, before the level was named by its nodes, is a
	 * position in its branch without a level: the branch is walked from its start.
	 *
	 * @param list<StructureBranch> $branches
	 * @return array{branch: string, nodes: list<int>}|null
	 */
	private static function knownPosition(?array $position, array $branches): ?array
	{
		$branch = $position['branch'] ?? null;
		if (!is_string($branch))
		{
			return null;
		}

		$nodes = is_array($position['nodes'] ?? null) ? $position['nodes'] : [];
		$nodes = array_values(array_filter(
			array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $nodes),
			static fn(int $id): bool => $id > 0,
		));

		foreach ($branches as $known)
		{
			if ($known->value === $branch)
			{
				return ['branch' => $branch, 'nodes' => $nodes];
			}
		}

		return null;
	}

	/**
	 * The level of the position: the one with exactly its nodes, or else - a node of it lost its authority or
	 * was moved - the first one holding any of them. A node may stand on several levels when the employee is in
	 * several departments, so a level holding one of the nodes is not the level of the position by itself.
	 *
	 * @param list<array{nodes: array}> $levels
	 * @param list<int> $nodeIds
	 * @return int|null the index of the level
	 */
	private static function levelOfNodes(array $levels, array $nodeIds): ?int
	{
		if ($nodeIds === [])
		{
			return null;
		}

		$wanted = array_fill_keys($nodeIds, true);
		foreach ($levels as $index => $level)
		{
			$levelNodes = array_fill_keys(array_map('intval', array_keys($level['nodes'] ?? [])), true);
			if ($levelNodes == $wanted)
			{
				return $index;
			}
		}

		foreach ($levels as $index => $level)
		{
			foreach (array_keys($level['nodes'] ?? []) as $nodeId)
			{
				if (isset($wanted[(int)$nodeId]))
				{
					return $index;
				}
			}
		}

		return null;
	}

	private static function limit(array $rules): int
	{
		return min(max(0, (int)($rules['maxSteps'] ?? 0)), ChainPlan::MAX_STEPS);
	}

	/**
	 * @return array{0: bool, 1: bool} skip the absent, skip the not working
	 */
	private static function skipFlags(array $rules): array
	{
		return [(bool)($rules['skipAbsent'] ?? false), (bool)($rules['skipTimeman'] ?? false)];
	}

	/**
	 * @param list<list<int>> $issued
	 * @return array<int, true>
	 */
	private static function takenBy(array $issued): array
	{
		$taken = [];
		foreach ($issued as $step)
		{
			foreach ($step as $userId)
			{
				$taken[(int)$userId] = true;
			}
		}

		return $taken;
	}

	/**
	 * @param int[] $levelUserIds
	 * @param array<int, true> $taken grown by the call
	 * @return list<int>
	 */
	private static function takeNewcomers(array $levelUserIds, array &$taken): array
	{
		$newcomers = [];
		foreach ($levelUserIds as $userId)
		{
			if (!isset($taken[$userId]))
			{
				$taken[$userId] = true;
				$newcomers[] = $userId;
			}
		}

		return $newcomers;
	}

	/**
	 * @return list<int>
	 */
	private static function userIds(mixed $value): array
	{
		if (!is_array($value))
		{
			return [];
		}

		return array_values(array_filter(
			array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $value),
			static fn(int $id): bool => $id > 0,
		));
	}
}
