<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\Worktime;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Timeman\Helper\TimeHelper;
use Bitrix\Timeman\Model\Schedule\ScheduleTable;
use Bitrix\Timeman\Service\Worktime\Result\WorktimeServiceResult;
use Bitrix\Timeman\V2\Internal\Entity\Record\RecordForm;
use Bitrix\Timeman\V2\Internal\Service\RecordService;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\AutoStartLock;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\AutoStartTargetResolver;
use Bitrix\Timeman\V2\Internal\Service\WorkdayStart\ResolvedAutoStartTarget;

class AutoStartCommandHandler
{
	public function __construct(
		private readonly AutoStartTargetResolver $targetResolver,
		private readonly AutoStartLock $lock,
		private readonly RecordService $recordService,
	)
	{
	}

	public function __invoke(AutoStartCommand $command): Result
	{
		$result = new Result();

		if (!$this->lock->acquire($command->userId))
		{
			return $result->addError(
				new Error('The auto start of the user is running', AutoStartCommand::ERROR_BUSY),
			);
		}

		// The target is resolved under the lock and read from the master: a run after another one sees the day it
		// started, even where a replica is behind.
		$this->useMasterOnly(true);

		try
		{
			$now = $command->now ?? TimeHelper::getInstance()->getUtcNowTimestamp();
			$target = $this->targetResolver->resolve($command->userId, $now);

			$refusal = $this->findRefusal($target, $now);
			if ($refusal !== null)
			{
				return $result->addError($refusal);
			}

			return $this->start($command->userId, $target);
		}
		finally
		{
			// released on the master: a release sent to a replica frees nothing
			try
			{
				$this->lock->release($command->userId);
			}
			finally
			{
				$this->useMasterOnly(false);
			}
		}
	}

	/**
	 * Switches the pool of the hit to the master and back. A method of its own: a test has no replica to tell.
	 */
	protected function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}

	private function findRefusal(ResolvedAutoStartTarget $target, int $now): ?Error
	{
		if (!$target->isInWindow($now))
		{
			return new Error('The moment is out of the auto start window', AutoStartCommand::ERROR_OUT_OF_WINDOW);
		}

		if (!$target->isWorkingDay)
		{
			return new Error('The day is not a working one', AutoStartCommand::ERROR_NOT_WORKING_DAY);
		}

		if (!$target->isBrowserStartAllowed)
		{
			return new Error('The schedule does not allow a browser start', AutoStartCommand::ERROR_DEVICE_NOT_ALLOWED);
		}

		if ($target->dayState !== ResolvedAutoStartTarget::DAY_STATE_NONE || $target->isAutoStartedInPeriod)
		{
			return new Error(
				'The day of the period is ' . $target->dayState
					. ($target->isAutoStartedInPeriod ? ', already auto started' : ''),
				AutoStartCommand::ERROR_DAY_STATE,
			);
		}

		return null;
	}

	/**
	 * The start of a shift period names the schedule and the shift of the period: the day starts by that shift only.
	 */
	private function start(int $userId, ResolvedAutoStartTarget $target): Result
	{
		$result = new Result();

		$form = $this->recordService->createLegacyRecordForm(
			new RecordForm(
				userId: $userId,
				scheduleId: $target->scheduleId,
				shiftId: $target->shiftId,
				device: ScheduleTable::ALLOWED_DEVICES_BROWSER,
			),
		);
		$form->autoStartPeriodKey = $target->periodKey;

		$startResult = $this->recordService->startWorktime($form);
		$record = $startResult instanceof WorktimeServiceResult ? $startResult->getWorktimeRecord() : null;
		if (!$startResult->isSuccess() || $record === null)
		{
			$messages = $startResult->getErrorMessages();

			return $result->addError(new Error(
				$messages === [] ? 'The day is not started' : implode('; ', $messages),
				AutoStartCommand::ERROR_FAILED,
			));
		}

		return $result->setData([
			'recordId' => (int)$record->getId(),
			'startedAt' => (int)$record->get('RECORDED_START_TIMESTAMP'),
			'periodKey' => $target->periodKey,
		]);
	}
}
