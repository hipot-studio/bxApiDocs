<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\UserTable;

/**
 * Kinds of portal users the way the user selector tells them apart: a collaber by the
 * extranet role, an employee by a department, anyone else of the intranet is extranet.
 * Without the intranet module users have no kind. The kinds, the integrators and the collabers
 * are read once a hit: a page resolves its people from several cells and sources.
 */
final class UserTypeResolver
{
	/** @var array<int, UserType|null> kinds by user id, null for a user with none */
	private static array $types = [];
	/** @var array<int, int>|null */
	private static ?array $integratorIds = null;
	/** @var array<int, int>|null */
	private static ?array $collaberIds = null;

	/**
	 * @param int[] $ids
	 * @return array<int, UserType>
	 */
	public function resolve(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (empty($ids) || !ModuleManager::isModuleInstalled('intranet'))
		{
			return [];
		}

		$this->load(array_values(array_diff($ids, array_keys(self::$types))));

		$result = [];
		foreach ($ids as $id)
		{
			if (isset(self::$types[$id]))
			{
				$result[$id] = self::$types[$id];
			}
		}

		return $result;
	}

	/**
	 * @param int[] $ids
	 */
	private function load(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		self::$integratorIds ??= Loader::includeModule('bitrix24')
			? array_flip(array_map('intval', (array)\Bitrix\Bitrix24\Integrator::getIntegratorsId()))
			: [];
		self::$collaberIds ??= Loader::includeModule('extranet')
			? array_flip(\Bitrix\Extranet\Service\ServiceContainer::getInstance()->getCollaberService()->getCollaberIds())
			: [];

		self::$types += array_fill_keys($ids, null);
		$users = UserTable::getList([
			'select' => ['ID', 'UF_DEPARTMENT'],
			'filter' => ['@ID' => $ids, '=IS_REAL_USER' => true],
		]);
		while ($user = $users->fetch())
		{
			$id = (int)$user['ID'];
			self::$types[$id] = match (true)
			{
				isset(self::$integratorIds[$id]) => UserType::Employee,
				isset(self::$collaberIds[$id]) => UserType::Collaber,
				!empty(array_filter((array)$user['UF_DEPARTMENT'])) => UserType::Employee,
				default => UserType::Extranet,
			};
		}
	}
}
