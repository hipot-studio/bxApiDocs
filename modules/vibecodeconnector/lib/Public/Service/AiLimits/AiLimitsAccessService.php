<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Service\AiLimits;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Vibecodeconnector\Internal\Access\AiLimitsAccess;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsAvailability;

class AiLimitsAccessService
{
	public function __construct(private readonly AiLimitsAccess $access = new AiLimitsAccess())
	{
	}

	public function isCurrentEmployee(): bool
	{
		return $this->access->isEligibleEmployee($this->actorId());
	}

	public function isPersonalEnabled(): bool
	{
		$actor = $this->actorId();

		return $actor > 0 && AiLimitsAvailability::isEnabled('personal', $actor);
	}

	public function isCompanyEnabled(): bool
	{
		$actor = $this->actorId();

		return $actor > 0 && AiLimitsAvailability::isEnabled('company', $actor);
	}

	public function isPersonalEligible(): bool
	{
		return $this->currentAccess('personal') !== null;
	}

	public function isCompanyEligible(): bool
	{
		return $this->currentAccess('company') !== null;
	}

	public function authorizePersonal(): array
	{
		return $this->authorize('personal');
	}

	public function authorizeCompany(): array
	{
		return $this->authorize('company');
	}

	public function getCurrentOnboardingActorId(): int
	{
		$access = $this->authorizeCompany();
		if (($access['isAdmin'] ?? false) !== true)
		{
			throw new AccessDeniedException('AI limits onboarding is unavailable for the current user.');
		}

		return $access['actorId'];
	}

	private function authorize(string $scope): array
	{
		return $this->currentAccess($scope)
			?? throw new AccessDeniedException('AI limits are unavailable for the current user.');
	}

	private function currentAccess(string $scope): ?array
	{
		try
		{
			$actor = $this->actorId();
			if ($actor <= 0 || !AiLimitsAvailability::isEnabled($scope, $actor))
			{
				return null;
			}

			$access = $this->resolve($actor, $scope);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (($access['actorId'] ?? null) !== $actor
			|| ($access['scope'] ?? null) !== $scope
			|| ($access['allowed'] ?? false) !== true)
		{
			return null;
		}

		return $access;
	}

	protected function actorId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function resolve(int $actor, string $scope): array
	{
		return $this->access->resolve($actor, $scope);
	}
}
