<?php

namespace Bitrix\Crm\Integration\ImOpenLines;

use Bitrix\ImConnector\Connector;
use Bitrix\ImConnector\Model\StatusConnectorsTable;
use Bitrix\ImOpenLines\Config;
use Bitrix\ImOpenLines\Model\QueueTable;
use Bitrix\ImOpenLines\Security\Helper;
use Bitrix\ImOpenLines\Security\Permissions;
use Bitrix\Main\Loader;

class RobotLineCatalog
{
	/**
	 * Returns selectable lines of the connector for the current user.
	 *
	 * @param string $connectorCode
	 * @return list<array{id: int, name: string}>
	 */
	public static function getAvailableForConnector(string $connectorCode): array
	{
		if (!Loader::includeModule('imopenlines') || !Loader::includeModule('imconnector'))
		{
			return [];
		}

		$permissions = Permissions::createWithCurrentUser();
		$allowedUserIds = Helper::getAllowedUserIds(
			Helper::getCurrentUserId(),
			$permissions->getPermission(Permissions::ENTITY_CONNECTORS, Permissions::ACTION_MODIFY),
		);
		if ($allowedUserIds === [])
		{
			return [];
		}

		$configManager = new Config();
		$filter = [
			'=ACTIVE' => 'Y',
			'=TEMPORARY' => 'N',
		];
		if ($allowedUserIds !== null)
		{
			$allowedUserIds = array_map('intval', $allowedUserIds);
			$lineIds = [];
			$queue = QueueTable::query()
				->setSelect(['CONFIG_ID'])
				->whereIn('USER_ID', $allowedUserIds)
				->exec()
			;
			while ($row = $queue->fetch())
			{
				$lineIds[(int)$row['CONFIG_ID']] = (int)$row['CONFIG_ID'];
			}

			$ownedConfigurations = $configManager->getList([
				'select' => ['ID'],
				'filter' => $filter + ['@MODIFY_USER_ID' => $allowedUserIds],
			]);
			foreach ($ownedConfigurations as $configuration)
			{
				$lineIds[(int)$configuration['ID']] = (int)$configuration['ID'];
			}
			if ($lineIds === [])
			{
				return [];
			}

			$filter['@ID'] = array_values($lineIds);
		}

		$configurations = $configManager->getList([
			'select' => ['ID', 'LINE_NAME'],
			'filter' => $filter,
			'order' => ['LINE_NAME' => 'ASC'],
		]);
		if ($configurations === [])
		{
			return [];
		}

		$statusRows = StatusConnectorsTable::query()
			->setSelect(['LINE', 'ACTIVE', 'CONNECTION', 'REGISTER', 'ERROR'])
			->where('CONNECTOR', Connector::getConnectorRealId($connectorCode))
			->whereIn('LINE', array_column($configurations, 'ID'))
			->setOrder(['ID' => 'ASC'])
			->exec()
		;
		$configuredLineIds = [];
		while ($status = $statusRows->fetch())
		{
			$id = (int)$status['LINE'];
			if (isset($configuredLineIds[$id]))
			{
				continue;
			}

			$configuredLineIds[$id] = $status['ACTIVE'] === 'Y'
				&& $status['CONNECTION'] === 'Y'
				&& $status['REGISTER'] === 'Y'
				&& $status['ERROR'] !== 'Y';
		}

		$lines = [];
		foreach ($configurations as $configuration)
		{
			$id = (int)$configuration['ID'];
			if ($configuredLineIds[$id] ?? false)
			{
				$lines[] = [
					'id' => $id,
					'name' => (string)$configuration['LINE_NAME'],
				];
			}
		}

		return $lines;
	}
}
