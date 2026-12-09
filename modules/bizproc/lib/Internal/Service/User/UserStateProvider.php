<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\User;

/**
 * Portal facts the availability filters of {@see UserSelectionService} are computed from. The portal
 * implementation reads the user table, intranet absences and the timeman work day; a test replaces it.
 */
interface UserStateProvider
{
	/**
	 * @param int[] $userIds
	 * @return int[] subset of $userIds that are active real users (ACTIVE=Y, IS_REAL_USER=Y), original order
	 */
	public function filterActive(array $userIds): array;

	public function isAbsent(int $userId): bool;

	/**
	 * Asked only when the work day can be checked at all ({@see self::canCheckWorkDay()}).
	 *
	 * @param int[] $userIds
	 * @return int[] subset of $userIds whose work day is OPENED or PAUSED, exactly as
	 *   getuseractivity::isUserWorking judges it, original order
	 */
	public function filterWorking(array $userIds): array;

	public function canCheckAbsence(): bool;

	public function canCheckWorkDay(): bool;
}
