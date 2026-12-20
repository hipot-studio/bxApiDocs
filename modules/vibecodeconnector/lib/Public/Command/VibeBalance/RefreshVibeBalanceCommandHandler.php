<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Command\VibeBalance;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Entity\Balance\BalanceSyncState;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\BalanceAlertResolver;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\BalanceRefreshService;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\VibecodeUrlProvider;
use Bitrix\Vibecodeconnector\Public\Provider\VibeBalanceProvider;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

class RefreshVibeBalanceCommandHandler
{
	public function __invoke(RefreshVibeBalanceCommand $command): Result
	{
		$result = new Result();
		try
		{
			if (!$this->canViewBalance() || !$this->isAvailable())
			{
				throw new AccessDeniedException();
			}

			$state = $this->fetchBalance($this->getEndpointUrl());

			return $result->setData([
				'balance' => $state->balance,
				'balanceAlert' => (new BalanceAlertResolver())->resolve($state->balance)->value,
				'lastFetchedAt' => $state->lastFetchedAt,
			]);
		}
		catch (AccessDeniedException)
		{
			return $result->addError(new Error('Access denied', 'ACCESS_DENIED'));
		}
		catch (\Throwable)
		{
			return $result->addError(new Error('Unable to refresh balance', 'BALANCE_REFRESH_FAILED'));
		}
	}

	protected function canViewBalance(): bool
	{
		return (new VibeBalanceProvider())->canViewBalance();
	}

	protected function isAvailable(): bool
	{
		$availability = new AvailabilityService();

		return $availability->isVibeBalanceEnabled() && $availability->isAvailableForUser((int)CurrentUser::get()->getId());
	}

	protected function getEndpointUrl(): string
	{
		return (new VibecodeUrlProvider())->getEndpointUrl();
	}

	protected function fetchBalance(string $endpointUrl): BalanceSyncState
	{
		return (new BalanceRefreshService())->fetchAndApply($endpointUrl);
	}
}
