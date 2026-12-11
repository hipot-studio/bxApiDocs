<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Intranet;

use Bitrix\Intranet\Integration\HumanResources\HrUserService;
use Bitrix\Main\Loader;

class IntranetUserFilter
{
	private const ADMIN_GROUP_ID = 1;

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	public function filter(array $userIds): array
	{
		$userIds = array_values(array_filter($userIds, static fn(int $userId): bool => $userId > 0));
		if ($userIds === [] || !Loader::includeModule('intranet'))
		{
			return $userIds;
		}

		$intranetUserIds = array_fill_keys(
			[
				...$this->getAdministratorIds(),
				...$this->getEmployeeIds($userIds),
			],
			true,
		);

		return array_values(array_filter(
			$userIds,
			static fn(int $userId): bool => isset($intranetUserIds[$userId]),
		));
	}

	protected function isHumanResourcesAvailable(): bool
	{
		return Loader::includeModule('humanresources');
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function getEmployeeIds(array $userIds): array
	{
		if (!$this->isHumanResourcesAvailable())
		{
			return [];
		}

		return array_map('intval', (new HrUserService())->filterEmployeesByUserIds($userIds));
	}

	/**
	 * @return int[]
	 */
	private function getAdministratorIds(): array
	{
		$administratorIds = [];
		$administrators = \CGroup::GetGroupUserEx(self::ADMIN_GROUP_ID);
		while ($administrator = $administrators->fetch())
		{
			$administratorIds[] = (int)$administrator['USER_ID'];
		}

		return $administratorIds;
	}
}
