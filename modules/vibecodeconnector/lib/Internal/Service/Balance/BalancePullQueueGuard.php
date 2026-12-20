<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Balance;

use Bitrix\Main\Application;
use Bitrix\Vibecodeconnector\Internal\Service\Balance\Storage\BalanceOptionStateStorage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\BalancePullMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\QueueId;

class BalancePullQueueGuard
{
	public function __construct(
		private readonly BalanceOptionStateStorage $storage = new BalanceOptionStateStorage(),
	)
	{
	}

	public function tryEnqueue(BalancePullMessage $message): bool
	{
		try
		{
			if (!$this->acquireLock(BalanceOptionStateStorage::LOCK_NAME))
			{
				$this->sendMessage($message);

				return true;
			}

			try
			{
				return $this->enqueueUnderLock($message);
			}
			finally
			{
				$this->releaseLock(BalanceOptionStateStorage::LOCK_NAME);
			}
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function enqueueUnderLock(BalancePullMessage $message): bool
	{
		$state = $this->storage->markRequested($message->requestedVersion);
		if ($state === null)
		{
			return true;
		}

		$message->requestedVersion = $state->requestedVersion;
		$this->sendMessage($message);
		$this->storage->markEnqueued($message->requestedVersion);

		return true;
	}

	protected function acquireLock(string $lockName): bool
	{
		return Application::getConnection()->lock($lockName, 0);
	}

	protected function releaseLock(string $lockName): void
	{
		Application::getConnection()->unlock($lockName);
	}

	protected function sendMessage(BalancePullMessage $message): void
	{
		$message->send(QueueId::BalancePull->value);
	}
}
