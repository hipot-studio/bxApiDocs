<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User;

/**
 * Availability filters and the fall back to a reserve list with the semantics of the getuseractivity
 * node: inactive users are always dropped, the absence and work day flags are honoured only while the
 * module behind them is available, the reserve is filtered by the same flags only when asked to and is
 * returned whole.
 */
final class UserSelectionService
{
	public function __construct(private readonly UserStateProvider $states)
	{
	}

	public static function createDefault(): self
	{
		return new self(new PortalUserStateProvider());
	}

	/**
	 * @param int[] $userIds
	 * @return int[] active users, then without the absent and the not working ones when the module allows
	 *   the check; the order of $userIds is kept
	 */
	public function filterAvailable(array $userIds, bool $skipAbsent, bool $skipTimeman): array
	{
		$userIds = $this->states->filterActive(array_map(intval(...), $userIds));
		if ($userIds === [])
		{
			return [];
		}

		$skipAbsent = $skipAbsent && $this->states->canCheckAbsence();
		$skipTimeman = $skipTimeman && $this->states->canCheckWorkDay();
		if (!$skipAbsent && !$skipTimeman)
		{
			return $userIds;
		}

		$working = $skipTimeman ? array_flip($this->states->filterWorking($userIds)) : null;

		return array_values(array_filter(
			$userIds,
			fn (int $userId): bool => !($skipAbsent && $this->states->isAbsent($userId))
				&& ($working === null || isset($working[$userId])),
		));
	}

	/**
	 * @param int[] $primaryUserIds
	 * @param int[] $reserveUserIds
	 * @return array{users: int[], fromReserve: bool, filteredOut: int} filteredOut counts the users
	 *   dropped by the filters from every list that was consulted
	 */
	public function selectWithReserve(
		array $primaryUserIds,
		array $reserveUserIds,
		bool $skipAbsent,
		bool $skipTimeman,
		bool $applySkipAbsentToReserve,
		bool $applySkipTimemanToReserve,
	): array
	{
		$users = $this->filterAvailable($primaryUserIds, $skipAbsent, $skipTimeman);
		$filteredOut = count($primaryUserIds) - count($users);
		if ($users !== [])
		{
			return ['users' => $users, 'fromReserve' => false, 'filteredOut' => $filteredOut];
		}

		$reserveUsers = $this->filterAvailable(
			$reserveUserIds,
			$skipAbsent && $applySkipAbsentToReserve,
			$skipTimeman && $applySkipTimemanToReserve,
		);
		$filteredOut += count($reserveUserIds) - count($reserveUsers);

		return ['users' => $reserveUsers, 'fromReserve' => $reserveUsers !== [], 'filteredOut' => $filteredOut];
	}
}
