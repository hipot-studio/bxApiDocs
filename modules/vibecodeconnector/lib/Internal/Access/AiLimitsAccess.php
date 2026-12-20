<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Access;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Vibecodeconnector\Internal\Integration\Intranet\IntranetGate;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\PurchasePermissionService;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserAttributesResolver;

class AiLimitsAccess
{
	public function __construct(
		private readonly PortalUserProvider $users = new PortalUserProvider(),
		private readonly IntranetGate $intranet = new IntranetGate(),
		private readonly UserAttributesResolver $attributes = new UserAttributesResolver(),
	)
	{
	}

	public function resolve(int $actorId, string $scope): array
	{
		$denied = [
			'actorId' => $actorId,
			'scope' => $scope,
			'allowed' => false,
			'isAdmin' => false,
			'canPay' => false,
		];

		try
		{
			if (
				!in_array($scope, ['personal', 'company'], true)
				|| $actorId !== $this->getCurrentActorId()
				|| !$this->isEligibleEmployee($actorId)
			)
			{
				return $denied;
			}

			return [
				'actorId' => $actorId,
				'scope' => $scope,
				'allowed' => true,
				'isAdmin' => $this->attributes->isAdminWithoutIntegrator($actorId),
				'canPay' => $this->canPurchase($actorId),
			];
		}
		catch (\Throwable)
		{
			return $denied;
		}
	}

	/** Server-side target eligibility only; this does not authorize a browser or a mutation. */
	public function isEligibleEmployee(int $userId): bool
	{
		try
		{
			return $this->users->isActive($userId) && $this->intranet->isIntranet($userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function getCurrentActorId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function canPurchase(int $actorId): bool
	{
		return (new PurchasePermissionService())->canPurchase($actorId);
	}
}
