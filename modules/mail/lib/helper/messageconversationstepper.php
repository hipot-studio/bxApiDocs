<?php

namespace Bitrix\Mail\Helper;

use Bitrix\Mail\Internal\Service\HistoryBackfill\BackfillSettings;
use Bitrix\Mail\Internal\Service\HistoryBackfill\ConversationPass;
use Bitrix\Mail\Internal\Service\HistoryBackfill\StepPacer;
use Bitrix\Mail\Internal\Service\HistoryBackfill\StepperRunner;
use Bitrix\Mail\Internal\Service\HistoryBackfill\StepReport;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationBackfill;
use Bitrix\Main;

/**
 * Fills the conversation projection of the mailboxes that already existed, in resumable bounded steps, and
 * lets a mailbox group its list only after its pass and the check that follows.
 *
 * The agent goes through the runner of the history processing: the barrier (flag, stop, moment of start of
 * the portal), one step within the limits, the pause. The pass itself is {@see ConversationPass}: a walk over
 * the whole of every mailbox that is not ready. The agent is never removed: a finished pass checks the portal
 * hourly, so a repeated pass asked for by taking readiness back is never lost.
 *
 * The pass never sets readiness by itself; {@see ConversationBackfill::completePass()} does, and only
 * when its check finds nothing missing and nothing failed.
 */
class MessageConversationStepper extends Main\Update\Stepper
{
	protected static $moduleId = 'mail';

	private ConversationPass $pass;

	public function __construct(?ConversationBackfill $backfill = null)
	{
		$this->pass = new ConversationPass($backfill ?? new ConversationBackfill());
	}

	public static function execAgent()
	{
		return (new StepperRunner())->runAgent(
			static::class,
			static fn(int $rowLimit, int $readLimit, array &$state): StepReport =>
				static::createInstance()->step($rowLimit, $readLimit, $state)
			,
		);
	}

	/**
	 * Arms the pass. After the start of the portal the agent is registered or brought within ten minutes;
	 * before it, with the flag off or the stop set, nothing is written and the agent waits for its check.
	 */
	public static function bind($delay = 300, $withArguments = [])
	{
		ConversationPass::bindAgent(static::class);
	}

	/**
	 * Arms the pass as {@see bind()} does and gives the mailbox, put off after a failure, its next walk at once:
	 * the cause of the failure may be gone.
	 */
	public static function bindRecovered(int $mailboxId): void
	{
		ConversationPass::bindAgent(static::class, $mailboxId);
	}

	public function execute(array &$option)
	{
		$settings = BackfillSettings::read();
		$report = $this->step(
			(new StepPacer($settings))->effectiveLimit($settings->projectionStepRows, $settings->projectionWindowRows),
			$settings->projectionStepMessages,
			$option,
		);

		return $report->status === StepReport::STATUS_RUNNING ? self::CONTINUE_EXECUTION : self::FINISH_EXECUTION;
	}

	/** One step of the pass within the limits; the cursor moves in `$state`. */
	public function step(int $rowLimit, int $readLimit, array &$state): StepReport
	{
		return $this->pass->step($rowLimit, $readLimit, $state);
	}
}
