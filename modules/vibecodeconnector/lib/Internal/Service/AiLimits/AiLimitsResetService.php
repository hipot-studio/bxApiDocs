<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Access\AiLimitsAccess;
use Bitrix\Vibecodeconnector\Internal\Dto\AiLimits\ResetRequest;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Integration\Intranet\IntranetGate;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\PortalUserProvider;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

final class AiLimitsResetService
{
	public const ERROR_UNAVAILABLE = 'AI_LIMITS_UNAVAILABLE';
	public const ERROR_RESULT_UNAVAILABLE = 'AI_LIMITS_RESULT_UNAVAILABLE';

	public function __construct(
		private ?AiLimitsClient $client = null,
		private readonly PortalMemberId $memberId = new PortalMemberId(),
		private readonly PortalUserProvider $users = new PortalUserProvider(),
		private readonly IntranetGate $intranetGate = new IntranetGate(),
		private readonly AiLimitsAccess $access = new AiLimitsAccess(),
	) {}

	public function resetPersonal(ResetRequest $request): Result
	{
		$context = $this->resolveContext();
		if ($context === null || !$context['personal'])
		{
			return $this->unavailable();
		}

		$result = $this->getClient()->resetUser($request, $this->wireContext($context, false));

		return $this->validateResult($result, $context, 'personal');
	}

	public function resetCompany(ResetRequest $request): Result
	{
		$context = $this->resolveContext();
		if ($context === null || !$context['company'])
		{
			return $this->unavailable();
		}

		$result = $this->getClient()->resetPortal($request, $this->wireContext($context, true));

		return $this->validateResult($result, $context, 'company');
	}

	public function getOperation(array $selector): Result
	{
		$context = $this->resolveContext();
		if ($context === null || (!$context['personal'] && !$context['company']))
		{
			return $this->unavailable();
		}

		$result = $this->getClient()->fetchResetOperation($selector, $this->wireContext($context, $context['company']));

		return $this->validateResult($result, $context);
	}

	private function wireContext(array $context, bool $admin): array
	{
		return ['memberId' => $context['memberId'], 'b24UserId' => $context['b24UserId']]
			+ ($admin ? ['isAdmin' => true] : []);
	}

	private function validateResult(Result $result, array $context, ?string $requestedScope = null): Result
	{
		if (!$result->isSuccess())
		{
			return $result;
		}

		$kind = $result->getData()['operation']['kind'] ?? null;
		$scope = match ($kind)
		{
			'PERSONAL' => 'personal',
			'COMPANY' => 'company',
			default => null,
		}
		;
		if ($scope === null || ($requestedScope !== null && $scope !== $requestedScope))
		{
			return (new Result())->addError(new Error('Invalid operation kind', 'PROTOCOL_ERROR'));
		}

		$current = $this->resolveContext();
		if ($current === null || !$context[$scope] || !$current[$scope]
			|| $context['memberId'] !== $current['memberId'] || $context['b24UserId'] !== $current['b24UserId'])
		{
			return (new Result())->addError(new Error(
				'AI limits operation result is unavailable after context change',
				self::ERROR_RESULT_UNAVAILABLE,
			));
		}

		return $result;
	}

	private function resolveContext(): ?array
	{
		try
		{
			$actorId = (int)CurrentUser::get()->getId();
			if (
				$actorId <= 0
				|| !AiLimitsAvailability::isAnyEnabled($actorId)
				|| !$this->users->isActive($actorId)
				|| !$this->intranetGate->isIntranet($actorId)
			)
			{
				return null;
			}

			$memberId = $this->memberId->get();
			if ($memberId === null || trim($memberId) === '')
			{
				return null;
			}

			return [
				'memberId' => $memberId,
				'b24UserId' => $actorId,
				'personal' => $this->scopeAllowed($actorId, 'personal'),
				'company' => $this->scopeAllowed($actorId, 'company'),
			];
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function scopeAllowed(int $actorId, string $scope): bool
	{
		if (!AiLimitsAvailability::isEnabled($scope, $actorId))
		{
			return false;
		}

		try
		{
			$access = $this->access->resolve($actorId, $scope);

			return ($access['actorId'] ?? null) === $actorId && ($access['scope'] ?? null) === $scope
				&& ($access['allowed'] ?? false) === true
				&& ($scope !== 'company' || ($access['isAdmin'] ?? false) === true);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function getClient(): AiLimitsClient
	{
		return $this->client ??= new AiLimitsClient((new BaseEndpointProvider())->getBaseUrl());
	}

	private function unavailable(): Result
	{
		return (new Result())->addError(new Error('AI limits operation is unavailable', self::ERROR_UNAVAILABLE));
	}
}
