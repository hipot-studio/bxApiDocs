<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;

class StageService
{
	private const LOCK_NAME = 'stafftrack_offices_onboarding';
	private const LOCK_TIMEOUT = 0;

	private PortalStageStorage $storage;
	private OnboardingAdmission $admission;
	private StageOneAudience $audience;
	private StageNotifier $notifier;
	private OnboardingAgentScheduler $scheduler;

	public function __construct(
		?PortalStageStorage $storage = null,
		?OnboardingAdmission $admission = null,
		?StageOneAudience $audience = null,
		?StageNotifier $notifier = null,
		?OnboardingAgentScheduler $scheduler = null,
	)
	{
		$this->storage = $storage ?? new PortalStageStorage();
		$this->admission = $admission ?? new OnboardingAdmission();
		$this->audience = $audience ?? new StageOneAudience($this->admission);
		$this->notifier = $notifier ?? new StageNotifier();
		$this->scheduler = $scheduler ?? new OnboardingAgentScheduler();
	}

	public function startIfAdmitted(): bool
	{
		if ($this->storage->read()->stage !== PortalStage::NONE)
		{
			return true;
		}

		if (!$this->admission->isPortalAdmitted() || !$this->lock())
		{
			return false;
		}

		$recipientIds = [];

		try
		{
			$state = $this->storage->readFresh();
			if ($state->stage !== PortalStage::NONE)
			{
				return true;
			}

			$now = $this->now();
			if ($this->countOffices() > 0)
			{
				$this->storage->save(new PortalStageState(PortalStage::STAGE2, 0, $now, [], 0, 0));
			}
			else
			{
				$recipientIds = $this->audience->getRecipientIds();
				$this->storage->save(new PortalStageState(PortalStage::STAGE1, $now, 0, $recipientIds, 0, 0));
			}
		}
		finally
		{
			$this->unlock();
		}

		if ($recipientIds !== [])
		{
			$notifier = $this->notifier;
			$this->addBackgroundJob(static fn () => $notifier->notifyStageOne($recipientIds));
		}

		return true;
	}

	public function onOfficeAdded(): void
	{
		if ($this->storage->read()->stage !== PortalStage::STAGE1 || !$this->lock())
		{
			return;
		}

		try
		{
			$state = $this->storage->readFresh();
			if ($state->stage !== PortalStage::STAGE1 || $state->transitionDueAt > 0)
			{
				return;
			}

			$now = $this->now();
			$dueAt = $now + OnboardingAgentScheduler::TRANSITION_DELAY;
			$this->storage->save(new PortalStageState(
				$state->stage,
				$state->stage1At,
				$state->stage2At,
				$state->stage1Recipients,
				$state->firstOfficeAt > 0 ? $state->firstOfficeAt : $now,
				$dueAt,
			));
			$this->scheduler->scheduleTransitionCheck($dueAt);
		}
		finally
		{
			$this->unlock();
		}
	}

	public function checkTransition(): bool
	{
		if (!$this->admission->isPortalAdmitted() || !$this->lock())
		{
			return false;
		}

		try
		{
			$state = $this->storage->readFresh();
			if ($state->stage !== PortalStage::STAGE1)
			{
				return true;
			}

			$hasOffices = $this->countOffices() > 0;
			$this->storage->save(new PortalStageState(
				$hasOffices ? PortalStage::STAGE2 : PortalStage::STAGE1,
				$state->stage1At,
				$hasOffices ? $this->now() : $state->stage2At,
				$state->stage1Recipients,
				$state->firstOfficeAt,
				0,
			));
		}
		finally
		{
			$this->unlock();
		}

		return true;
	}

	protected function lock(): bool
	{
		$connection = Application::getConnection();

		return $connection instanceof Connection && $connection->lock(self::LOCK_NAME, self::LOCK_TIMEOUT);
	}

	protected function unlock(): void
	{
		$connection = Application::getConnection();
		if ($connection instanceof Connection)
		{
			$connection->unlock(self::LOCK_NAME);
		}
	}

	protected function countOffices(): int
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return (new OfficeRepository())->getCount();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	protected function now(): int
	{
		return time();
	}

	protected function addBackgroundJob(callable $job): void
	{
		Application::getInstance()->addBackgroundJob($job);
	}
}
