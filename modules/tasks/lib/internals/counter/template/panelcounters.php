<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Internals\Counter\Template;

use Bitrix\Tasks\Internals\Counter;
use Bitrix\Tasks\Internals\Counter\CounterDictionary;
use Bitrix\Tasks\Internals\Counter\Role;

final class PanelCounters
{
	private const ROLE_COUNTERS = [
		CounterDictionary::COUNTER_EXPIRED => [
			Role::RESPONSIBLE => CounterDictionary::COUNTER_MY_EXPIRED,
			Role::ACCOMPLICE => CounterDictionary::COUNTER_ACCOMPLICES_EXPIRED,
			Role::ORIGINATOR => CounterDictionary::COUNTER_ORIGINATOR_EXPIRED,
			Role::AUDITOR => CounterDictionary::COUNTER_AUDITOR_EXPIRED,
		],
		CounterDictionary::COUNTER_NEW_COMMENTS => [
			Role::RESPONSIBLE => CounterDictionary::COUNTER_MY_NEW_COMMENTS,
			Role::ACCOMPLICE => CounterDictionary::COUNTER_ACCOMPLICES_NEW_COMMENTS,
			Role::ORIGINATOR => CounterDictionary::COUNTER_ORIGINATOR_NEW_COMMENTS,
			Role::AUDITOR => CounterDictionary::COUNTER_AUDITOR_NEW_COMMENTS,
		],
		CounterDictionary::COUNTER_MUTED_NEW_COMMENTS => [
			Role::RESPONSIBLE => CounterDictionary::COUNTER_MY_MUTED_NEW_COMMENTS,
			Role::ACCOMPLICE => CounterDictionary::COUNTER_ACCOMPLICES_MUTED_NEW_COMMENTS,
			Role::ORIGINATOR => CounterDictionary::COUNTER_ORIGINATOR_MUTED_NEW_COMMENTS,
			Role::AUDITOR => CounterDictionary::COUNTER_AUDITOR_MUTED_NEW_COMMENTS,
		],
	];

	private const PROJECT_COUNTERS = [
		CounterDictionary::COUNTER_GROUP_EXPIRED,
		CounterDictionary::COUNTER_GROUP_COMMENTS,
	];

	private const AGGREGATE_PREFIXES = [
		'sonet_',
		'scrum_',
		'projects_',
		'groups_',
		'flow_total_',
	];

	public function getValue(Counter $counter, string $code, string $role, int $groupId): int
	{
		if ($code === CounterDictionary::COUNTER_NEW_COMMENTS_TOTAL)
		{
			return (int)$counter->get(CounterDictionary::COUNTER_NEW_COMMENTS);
		}

		$storedCode = $this->getStoredCode($code, $role);
		if ($storedCode === null)
		{
			return 0;
		}

		return (int)$counter->get($storedCode, $groupId);
	}

	/**
	 * @return array{GROUP: int, ROLE: string, KEY: string}|null null when the value is always zero
	 */
	public function getPullSource(string $code, string $role, int $groupId): ?array
	{
		if ($code === CounterDictionary::COUNTER_NEW_COMMENTS_TOTAL)
		{
			return $this->makePullSource(0, Role::ALL, CounterDictionary::COUNTER_NEW_COMMENTS);
		}

		if ($this->isProjectCounter($code))
		{
			return
				$role === Role::ALL
					? $this->makePullSource($groupId, Role::ALL, $code)
					: null
			;
		}

		if ($this->isAggregateCounter($code))
		{
			return $this->makePullSource(0, Role::ALL, $code);
		}

		$roleCounter = $this->findRoleCounter($code);
		if ($roleCounter !== null)
		{
			[$counterRole, $key] = $roleCounter;

			return $this->makePullSource($groupId, $counterRole, $key);
		}

		return $this->makePullSource($groupId, $role, $code);
	}

	/**
	 * A role-specific code is stored in the payload under the base key of its role block.
	 *
	 * @return array{0: string, 1: string}|null role and base key
	 */
	private function findRoleCounter(string $code): ?array
	{
		foreach (self::ROLE_COUNTERS as $key => $codesByRole)
		{
			$role = array_search($code, $codesByRole, true);
			if ($role !== false)
			{
				return [$role, $key];
			}
		}

		return null;
	}

	private function getStoredCode(string $code, string $role): ?string
	{
		if ($role === Role::ALL)
		{
			return $code;
		}

		if ($this->isProjectCounter($code))
		{
			return null;
		}

		return self::ROLE_COUNTERS[$code][$role] ?? $code;
	}

	private function isProjectCounter(string $code): bool
	{
		return in_array($code, self::PROJECT_COUNTERS, true);
	}

	private function isAggregateCounter(string $code): bool
	{
		foreach (self::AGGREGATE_PREFIXES as $prefix)
		{
			if (str_starts_with($code, $prefix))
			{
				return true;
			}
		}

		return false;
	}

	private function makePullSource(int $groupId, string $role, string $key): array
	{
		return [
			'GROUP' => $groupId,
			'ROLE' => $role,
			'KEY' => $key,
		];
	}
}
