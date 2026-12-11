<?php

namespace Bitrix\BIConnector\Access\Rls;

use Bitrix\BIConnector\Internal\Services\RowRule\TokenDictionary;

/**
 * Expands the department tokens and constants of row rules for the viewer into departments and their employees.
 *
 * Answers of the reader are remembered for the life of the instance, so one instance serves every rule of a
 * single resolution and asks the structure once per distinct question. Failures are not remembered.
 */
final class TokenExpander
{
	/** @var array<string, int[]> */
	private array $answers = [];

	public function __construct(
		private readonly int $userId,
		private readonly HrOrgStructureReader $reader,
	)
	{
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	/**
	 * @param string[] $storedTokenKeys Stored keys of department tokens.
	 * @param int[] $constantNodeIds Departments named by the rule itself.
	 *
	 * @return array{nodeIds: int[], userIds: int[]} Sorted unique ids.
	 *
	 * @throws RlsException
	 */
	public function expandDepartment(array $storedTokenKeys, array $constantNodeIds): array
	{
		$nodeIds = $this->collectNodeIds($constantNodeIds, [], $storedTokenKeys);

		return [
			'nodeIds' => $nodeIds,
			'userIds' => $this->getMemberUserIds($nodeIds),
		];
	}

	/**
	 * Employees of the departments an employee rule names: members of the active nodes, of the active subtrees
	 * and of the departments of the tokens.
	 *
	 * @param int[] $nodeIds Departments taken without their children.
	 * @param int[] $treeNodeIds Departments taken with their subtrees.
	 * @param string[] $storedTokenKeys Stored keys of department tokens.
	 *
	 * @return int[] Sorted unique user ids.
	 *
	 * @throws RlsException
	 */
	public function expandDepartments(array $nodeIds, array $treeNodeIds, array $storedTokenKeys = []): array
	{
		return $this->getMemberUserIds($this->collectNodeIds($nodeIds, $treeNodeIds, $storedTokenKeys));
	}

	/**
	 * @return int[]
	 *
	 * @throws RlsException
	 */
	private function collectNodeIds(array $nodeIds, array $treeNodeIds, array $storedTokenKeys): array
	{
		$result = [
			...$this->filterActiveDepartmentIds($nodeIds),
			...$this->getSubtreeNodeIds($treeNodeIds),
		];
		foreach (array_unique($storedTokenKeys) as $tokenKey)
		{
			array_push($result, ...$this->expandToken((string)$tokenKey));
		}

		return self::normalize($result);
	}

	/**
	 * @return int[]
	 *
	 * @throws RlsException
	 */
	private function expandToken(string $tokenKey): array
	{
		return match (TokenDictionary::fromStored($tokenKey))
		{
			TokenDictionary::MY_DEPT => $this->getMemberNodeIds(),
			TokenDictionary::MY_DEPT_TREE => $this->getSubtreeNodeIds($this->getMemberNodeIds()),
			TokenDictionary::MY_LED_DEPTS_TREE => $this->getSubtreeNodeIds($this->getHeadNodeIds()),
			default => throw new RlsException(RlsAccess::ERROR_TOKEN_UNKNOWN),
		};
	}

	private function getMemberNodeIds(): array
	{
		return $this->remember('member', fn(): array => $this->reader->getMemberNodeIds($this->userId));
	}

	private function getHeadNodeIds(): array
	{
		return $this->remember('head', fn(): array => $this->reader->getHeadNodeIds($this->userId));
	}

	private function getSubtreeNodeIds(array $nodeIds): array
	{
		return $this->rememberForNodes(
			'subtree',
			$nodeIds,
			fn(array $ids): array => $this->reader->getSubtreeNodeIds($ids),
		);
	}

	private function filterActiveDepartmentIds(array $nodeIds): array
	{
		return $this->rememberForNodes(
			'active',
			$nodeIds,
			fn(array $ids): array => $this->reader->filterActiveDepartmentIds($ids),
		);
	}

	private function getMemberUserIds(array $nodeIds): array
	{
		return $this->rememberForNodes(
			'users',
			$nodeIds,
			fn(array $ids): array => $this->reader->getMemberUserIds($ids),
		);
	}

	/**
	 * @param \Closure(int[]): int[] $ask
	 *
	 * @return int[]
	 */
	private function rememberForNodes(string $question, array $nodeIds, \Closure $ask): array
	{
		$nodeIds = self::normalize($nodeIds);
		if ($nodeIds === [])
		{
			return [];
		}

		return $this->remember($question . ':' . implode(',', $nodeIds), static fn(): array => $ask($nodeIds));
	}

	/**
	 * @param \Closure(): int[] $ask
	 *
	 * @return int[]
	 */
	private function remember(string $key, \Closure $ask): array
	{
		if (!array_key_exists($key, $this->answers))
		{
			$this->answers[$key] = self::normalize($ask());
		}

		return $this->answers[$key];
	}

	/**
	 * @return int[]
	 */
	private static function normalize(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids, SORT_NUMERIC);

		return $ids;
	}
}
