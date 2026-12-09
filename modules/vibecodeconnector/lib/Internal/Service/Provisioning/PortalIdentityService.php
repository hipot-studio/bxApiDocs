<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Provisioning;

use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Integration\Socialservices\NetworkService;

class PortalIdentityService
{
	public function __construct(
		private readonly NetworkService $networkService,
		private readonly PortalMemberId $portalMemberId,
	)
	{
	}

	public function build(array $networkUserIds): array
	{
		$users = [];
		$bitrixUserIds = empty($networkUserIds) ? [] : $this->networkService->getUserIdsByNetworkIds($networkUserIds);
		foreach ($networkUserIds as $networkUserId)
		{
			$users[] = [
				'networkUserId' => $networkUserId,
				'bitrixUserId' => $bitrixUserIds[$networkUserId] ?? null,
			];
		}

		return [
			'memberId' => $this->portalMemberId->get(),
			'networkId' => $this->getCloudPortalNetworkId(),
			'users' => $users,
		];
	}

	private function getCloudPortalNetworkId(): ?string
	{
		if (!$this->networkService->isCloudPortal())
		{
			return null;
		}

		return $this->networkService->getPortalNetworkId();
	}
}
