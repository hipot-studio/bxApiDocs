<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Vibecode;

use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\NetworkService;

trait VibecodeUserFields
{
	private function buildVibecodeUserFields(
		int $userId,
		NetworkService $networkService = new NetworkService(),
		PortalUserProvider $portalUserProvider = new PortalUserProvider(),
	): array
	{
		$fields = ['BITRIX_USER_ID' => (string)$userId];

		if ($networkService->isCloudPortal())
		{
			$networkUserId = $networkService->getUserNetworkId($userId);
			if ($networkUserId !== null)
			{
				$fields['BX_NETWORK_USER_ID'] = $networkUserId;
			}
		}

		$email = $portalUserProvider->getEmail($userId);
		if ($email !== null && !str_contains($email, '|'))
		{
			$fields['BX_USER_EMAIL'] = $email;
		}

		return $fields;
	}
}
