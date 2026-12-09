<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Update\Stepper;
use Bitrix\Tasks\Update\AgentInterface;
use Bitrix\Tasks\Update\AgentTrait;

/**
 * Keeps the execution stepper on the portal: a stepper bound as an agent of its own unbinds itself the
 * first minute the schedule holds nothing due, and the schedule has to be watched for as long as the
 * portal lives.
 *
 * The portion is a limit on the size of a step, not on the pace: while the stepper reports a remainder,
 * the agent asks to be woken sooner than the minute it is registered for.
 */
final class TaskExpiredSoonTriggerAgent implements AgentInterface
{
	use AgentTrait;

	private const DELAY_COEFFICIENT = 0.5;
	private const MIN_RETRY_DELAY = 5;

	public static function execute(): string
	{
		global $pPERIOD;

		// Not through Stepper::execAgent(): its finishing branch drops the progress option on every run
		// that finds nothing, and finding nothing is the usual minute of a portal with no such node.
		$progress = [];
		$startedAt = microtime(true);
		$hasWorkLeft = (new TaskExpiredSoonTriggerStepper())->execute($progress);

		if ($hasWorkLeft === Stepper::CONTINUE_EXECUTION)
		{
			// The platform builds NEXT_EXEC out of $pPERIOD once the call returns, so the remainder
			// waits the length of a run instead of a whole minute. Where agents are driven by a
			// once-a-minute cron the wake-up still lands on the next tick: the portions stop idling,
			// they do not start running faster than the cron.
			$pPERIOD = self::getRetryDelay(microtime(true) - $startedAt);
		}

		return self::getAgentName(false);
	}

	/** Proportional to the run just made, the way Stepper::execAgent() delays its own next step. */
	private static function getRetryDelay(float $executionTime): int
	{
		$delay = (int)round($executionTime + $executionTime * self::DELAY_COEFFICIENT);

		return max(self::MIN_RETRY_DELAY, $delay);
	}
}
