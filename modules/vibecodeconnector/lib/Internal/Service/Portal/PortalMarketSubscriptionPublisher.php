<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Portal;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PortalMarketSubscriptionEvents;
use Bitrix\Vibecodeconnector\Internal\Entity\User\UserEventTarget;
use Bitrix\Vibecodeconnector\Internal\Repository\Portal\PortalMarketSubscriptionEventSequenceRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalMarketSubscriptionMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\QueueId;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\UserEventQueueCapacityGuard;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserEventTargetProvider;

class PortalMarketSubscriptionPublisher
{
	public function __construct(
		private readonly UserEventTargetProvider $targetProvider = new UserEventTargetProvider(),
		private readonly UserEventQueueCapacityGuard $capacityGuard = new UserEventQueueCapacityGuard(
			queueId: QueueId::PortalEvent,
			namespace: 'portal-event',
		),
		private readonly PortalMarketSubscriptionEventSequenceRepository $sequenceRepository
			= new PortalMarketSubscriptionEventSequenceRepository(),
	) {
	}

	public function publish(string $value): void
	{
		if (!$this->isCloud() || !$this->isEnabled())
		{
			return;
		}

		$snapshot = PortalMarketSubscriptionSnapshot::fromOption($value);
		if ($snapshot === null)
		{
			throw new \InvalidArgumentException('Invalid market subscription format.');
		}
		$now = $this->getCurrentTime();
		$sequence = $this->sequenceRepository->reserve();
		foreach ($this->listTargets() as $target)
		{
			try
			{
				$message = new PortalMarketSubscriptionMessage($target->iss, $snapshot, $now, $now, $sequence);
				$this->capacityGuard->trySend($message);
			}
			catch (\Throwable)
			{
			}
		}
	}

	protected function isCloud(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function isEnabled(): bool
	{
		return Feature::isEnabled(PortalMarketSubscriptionEvents::class);
	}

	protected function getCurrentTime(): int
	{
		return time();
	}

	/**
	 * @return list<UserEventTarget>
	 */
	protected function listTargets(): array
	{
		return $this->targetProvider->listAll();
	}
}
