<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Balance;

use Bitrix\Main\Application;
use Bitrix\Vibecodeconnector\Internal\Entity\Balance\BalanceSyncState;
use Bitrix\Vibecodeconnector\Internal\Entity\Balance\BalanceValue;
use Bitrix\Vibecodeconnector\Internal\Exception\BalanceStateBusyException;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\Storage\BalanceOptionStateStorage;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\Vibecode\BalanceClient;

class BalanceRefreshService
{
	private const WRITE_LOCK_TIMEOUT = 3;

	public function __construct(
		private readonly BalanceOptionStateStorage $storage = new BalanceOptionStateStorage(),
		private readonly TopUpRequestService $topUpRequestService = new TopUpRequestService(),
	)
	{
	}

	public function fetchAndApply(string $endpointUrl): BalanceSyncState
	{
		$result = $this->createClient($endpointUrl)->fetch();
		if (!$result->isSuccess())
		{
			throw new \RuntimeException('Balance request failed');
		}

		return $this->apply($result->getData());
	}

	public function apply(array $data, int $requestedVersion = 0): BalanceSyncState
	{
		$version = $data['version'] ?? null;
		$balance = $data['balance'] ?? null;
		if (!is_int($version) || $version < 0 || !is_string($balance) || !(new BalanceValidator())->isValid($balance))
		{
			throw new \UnexpectedValueException('Invalid balance.get payload');
		}

		if (!$this->acquireLock())
		{
			throw new BalanceStateBusyException('Balance state is being updated');
		}

		try
		{
			$state = $this->storage->get();
			if ($state->version !== null && $version < $state->version)
			{
				if ($state->balance === null)
				{
					throw new \UnexpectedValueException('Missing saved balance for newer version');
				}
				if ($requestedVersion > $state->requestedVersion)
				{
					$state = $state->withRequestedVersion($requestedVersion);
					$this->storage->save($state);
				}

				return $state;
			}

			if (
				$version === $state->version
				&& ($state->balance === null || !(new BalanceValue($balance))->isEqualTo(new BalanceValue($state->balance)))
			)
			{
				throw new \UnexpectedValueException('Conflicting balance.get version');
			}

			$this->topUpRequestService->closeActiveOnBalanceGrowth($state->balance, $balance);
			$state = $state->withRequestedVersion($requestedVersion)->withBalance($balance, $version, time());
			$this->storage->save($state);

			return $state;
		}
		finally
		{
			$this->releaseLock();
		}
	}

	protected function createClient(string $endpointUrl): BalanceClient
	{
		return new BalanceClient($endpointUrl);
	}

	protected function acquireLock(): bool
	{
		return Application::getConnection()->lock(BalanceOptionStateStorage::LOCK_NAME, self::WRITE_LOCK_TIMEOUT);
	}

	protected function releaseLock(): void
	{
		Application::getConnection()->unlock(BalanceOptionStateStorage::LOCK_NAME);
	}
}
