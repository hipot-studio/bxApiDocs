<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Mail\Helper\MessageConversationStepper;
use Bitrix\Mail\Internal\Repository\HistoryBackfillScheduleRepository;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\Type\DateTime;

/**
 * Brings the agent of the history stepper closer after the pass is allowed again, so they do not sleep out
 * the hourly check. Ways back that send no event (a reset of the flag, a deleted option) are left to that check.
 */
class AgentScheduler
{
	private const MODULE_ID = 'mail';
	private const STEPPERS = [MessageConversationStepper::class];
	/** An agent due sooner than this is left as it is. */
	private const NEAR_SECONDS = 600;

	private readonly HistoryBackfillScheduleRepository $scheduleRepository;

	public function __construct(
		private readonly ?BackfillSettings $settings = null,
		?HistoryBackfillScheduleRepository $scheduleRepository = null,
		private readonly ScheduleService $scheduleService = new ScheduleService(),
	)
	{
		$this->scheduleRepository = $scheduleRepository ?? new HistoryBackfillScheduleRepository();
	}

	/** Handler of `OnAfterSetOption_history_backfill_stopped`. */
	public static function onStopOptionChanged(Event $event): void
	{
		if ((string)$event->getParameter('value') === 'Y')
		{
			return;
		}

		$settings = BackfillSettings::read();
		if (!$settings->isFeatureEnabled())
		{
			return;
		}

		(new self($settings))->hurry();
	}

	/**
	 * Moves the agent of the stepper to `now + $seconds` when they are due later than in ten minutes; while the pause
	 * after the last step lasts longer, to its end instead, so lifting the stop or enabling the flag never cuts it.
	 */
	public function hurry(int $seconds = 300): void
	{
		$settings = $this->settings ?? BackfillSettings::read();
		if ($settings->isStopped() || !$this->hasStarted($settings))
		{
			return;
		}

		\CTimeZone::Disable();
		try
		{
			$now = time();
			foreach (self::STEPPERS as $stepper)
			{
				$offset = max($seconds, StepperRunner::pauseEndsAt($stepper) - $now);
				$nextExec = DateTime::createFromTimestamp($now + $offset)->toString();
				foreach ($this->findFarAgentIds($stepper, max(self::NEAR_SECONDS, $offset)) as $agentId)
				{
					\CAgent::Update($agentId, ['NEXT_EXEC' => $nextExec]);
				}
			}
		}
		finally
		{
			\CTimeZone::Enable();
		}
	}

	/** Before the start of the portal the agents keep their hourly check: there is nothing to hurry to. */
	private function hasStarted(BackfillSettings $settings): bool
	{
		$schedule = $this->scheduleRepository->load();
		if ($schedule === null)
		{
			return false;
		}

		$now = time();
		$observed = $this->scheduleService->observe($schedule, $now, true, $settings->windowSeconds());
		if ($observed !== null)
		{
			return $observed->started;
		}

		return $schedule->started
			|| $this->scheduleService->startAt($schedule, $this->scheduleService->portalId()) <= $now
		;
	}

	/**
	 * @param int $farSeconds an agent due later than in this many seconds is far
	 * @return int[]
	 */
	private function findFarAgentIds(string $stepper, int $farSeconds): array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$names = [
			"'" . $helper->forSql($stepper . '::execAgent();') . "'",
			"'" . $helper->forSql('\\' . $stepper . '::execAgent();') . "'",
		];

		$result = $connection->query(
			'SELECT ID FROM b_agent'
			. " WHERE MODULE_ID = '" . self::MODULE_ID . "'"
			. ' AND NAME IN (' . implode(', ', $names) . ')'
			. ' AND NEXT_EXEC > ' . $helper->addSecondsToDateTime($farSeconds)
		);

		$ids = [];
		while ($row = $result->fetch())
		{
			$ids[] = (int)$row['ID'];
		}

		return $ids;
	}
}
