<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Socialservices;

use Bitrix\Main\Loader;
use Bitrix\Main\Service\MicroService\Client;
use CSocServBitrix24Net;

class NetworkService
{
	public function __construct(
		private readonly PortalNetworkId $portalNetworkId = new PortalNetworkId(),
	) {
	}

	public function getUserNetworkId(int $userId): ?string
	{
		if (!Loader::includeModule('socialservices'))
		{
			return null;
		}

		$networkProfile = \Bitrix\Socialservices\UserTable::getRow([
			'filter' => [
				'=USER_ID' => $userId,
				'=EXTERNAL_AUTH_ID' => CSocServBitrix24Net::ID,
			],
			'select' => [
				'XML_ID',
			],
		]);

		return !empty($networkProfile['XML_ID']) ? (string)$networkProfile['XML_ID'] : null;
	}

	public function getUserIdByNetworkId(string $networkUserId): ?int
	{
		if (!Loader::includeModule('socialservices'))
		{
			return null;
		}

		$networkProfile = \Bitrix\Socialservices\UserTable::getRow([
			'filter' => [
				'=XML_ID' => $networkUserId,
				'=EXTERNAL_AUTH_ID' => CSocServBitrix24Net::ID,
			],
			'select' => [
				'USER_ID',
			],
		]);

		return !empty($networkProfile['USER_ID']) ? (int)$networkProfile['USER_ID'] : null;
	}

	/**
	 * @param list<string> $networkUserIds
	 * @return array<array-key, int>
	 */
	public function getUserIdsByNetworkIds(array $networkUserIds): array
	{
		if (empty($networkUserIds) || !Loader::includeModule('socialservices'))
		{
			return [];
		}

		$requestedIds = array_fill_keys($networkUserIds, true);
		$networkProfiles = \Bitrix\Socialservices\UserTable::getList([
			'filter' => [
				'=EXTERNAL_AUTH_ID' => CSocServBitrix24Net::ID,
				'@XML_ID' => array_values($networkUserIds),
			],
			'select' => [
				'XML_ID',
				'USER_ID',
			],
		]);

		$userIds = [];
		while ($networkProfile = $networkProfiles->fetch())
		{
			$networkUserId = (string)$networkProfile['XML_ID'];
			if (isset($requestedIds[$networkUserId]) && !empty($networkProfile['USER_ID']))
			{
				$userIds[$networkUserId] = (int)$networkProfile['USER_ID'];
			}
		}

		return $userIds;
	}

	public function getPortalNetworkId(): ?string
	{
		return $this->portalNetworkId->get();
	}

	public function isCloudPortal(): bool
	{
		return Client::getPortalType() === Client::TYPE_BITRIX24;
	}
}
