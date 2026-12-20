<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Portal;

use Bitrix\Main\Config\Feature;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\PortalTariffEvents;
use Bitrix\Vibecodeconnector\Internal\Entity\User\UserEventTarget;
use Bitrix\Vibecodeconnector\Internal\Repository\Portal\PortalTariffEventSequenceRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalTariffMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\QueueId;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\UserEventQueueCapacityGuard;
use Bitrix\Vibecodeconnector\Internal\Service\User\UserEventTargetProvider;

class PortalTariffPublisher
{
	public function __construct(
		private readonly UserEventTargetProvider $targetProvider = new UserEventTargetProvider(),
		private readonly UserEventQueueCapacityGuard $capacityGuard = new UserEventQueueCapacityGuard(
			queueId: QueueId::PortalEvent,
			namespace: 'portal-event',
		),
		private readonly PortalTariffEventSequenceRepository $sequenceRepository = new PortalTariffEventSequenceRepository(),
	) {
	}

	public function publish(string $currentCode): void
	{
		if (!$this->isEnabled())
		{
			return;
		}

		$snapshot = PortalTariffSnapshot::fromCode($currentCode);
		$now = $this->getCurrentTime();
		$sequence = $this->sequenceRepository->reserve();
		foreach ($this->listTargets() as $target)
		{
			try
			{
				$message = new PortalTariffMessage($target->iss, $snapshot, $now, $now, $sequence);
				$this->capacityGuard->trySend($message);
			}
			catch (\Throwable)
			{
			}
		}
	}

	protected function isEnabled(): bool
	{
		return Feature::isEnabled(PortalTariffEvents::class);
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
