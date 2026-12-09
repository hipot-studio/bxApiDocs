<?php

namespace Bitrix\Lists\Security;

use Bitrix\Main\GroupTable;
use CUser;

class FullAccessUserProvider
{
	private const ADMIN_GROUP_ID = 1;

	/**
	 * Returns active non-admin users that have the full access task in the iblock rights.
	 *
	 * @param array $rights Iblock rights as returned by CIBlockRights::getRights().
	 * @param int $fullAccessTaskId Id of the iblock_full task.
	 * @param string $nameTemplate User name template.
	 * @return array Entries ['id' => 'U<ID>', 'name' => string] keyed by the ordinal number of the right.
	 */
	public function getUsers(array $rights, int $fullAccessTaskId, string $nameTemplate): array
	{
		$users = $this->loadUsers($this->collectUserIds($rights, $fullAccessTaskId));

		$result = [];
		$count = 0;
		foreach ($rights as $right)
		{
			$userId = $this->getRightUserId($right, $fullAccessTaskId);
			if ($userId !== null && isset($users[$userId]))
			{
				$result[$count] = [
					'id' => $right['GROUP_CODE'],
					'name' => CUser::formatName($nameTemplate, $users[$userId], false),
				];
			}
			$count++;
		}

		return $result;
	}

	private function collectUserIds(array $rights, int $fullAccessTaskId): array
	{
		$userIds = [];
		foreach ($rights as $right)
		{
			$userId = $this->getRightUserId($right, $fullAccessTaskId);
			if ($userId > 0)
			{
				$userIds[$userId] = $userId;
			}
		}

		return $userIds;
	}

	private function getRightUserId(array $right, int $fullAccessTaskId): ?int
	{
		if ((int)$right['TASK_ID'] !== $fullAccessTaskId || mb_strpos($right['GROUP_CODE'], 'U') !== 0)
		{
			return null;
		}

		return (int)mb_substr($right['GROUP_CODE'], 1);
	}

	private function loadUsers(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		$userFilter = implode('|', $userIds);

		$adminIds = $this->isAdminGroupActive() ? $this->loadAdminIds($userFilter) : [];

		$users = [];
		$userQuery = CUser::getList(
			'ID',
			'ASC',
			[
				'ID' => $userFilter,
				'ACTIVE' => 'Y',
			],
			[
				'FIELDS' => ['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'TITLE', 'EMAIL'],
			]
		);
		while ($user = $userQuery->fetch())
		{
			$userId = (int)$user['ID'];
			if (!isset($adminIds[$userId]))
			{
				$users[$userId] = $user;
			}
		}

		return $users;
	}

	private function isAdminGroupActive(): bool
	{
		// The GROUPS_ID filter of CUser::getList() ignores the group activity, unlike CUser::getUserGroup().
		$group = GroupTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=ID' => self::ADMIN_GROUP_ID,
				'=ACTIVE' => 'Y',
			],
		]);

		return $group !== null;
	}

	private function loadAdminIds(string $userFilter): array
	{
		$adminIds = [];
		$adminQuery = CUser::getList(
			'ID',
			'ASC',
			[
				'ID' => $userFilter,
				'GROUPS_ID' => [self::ADMIN_GROUP_ID],
			],
			[
				'FIELDS' => ['ID'],
			]
		);
		while ($admin = $adminQuery->fetch())
		{
			$adminIds[(int)$admin['ID']] = true;
		}

		return $adminIds;
	}
}
