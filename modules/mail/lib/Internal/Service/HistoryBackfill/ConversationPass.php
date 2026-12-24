<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

use Bitrix\Mail\Internal\Repository\HistoryBackfillScheduleRepository;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationBackfill;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

/**
 * The pass of the conversation projection over the mailboxes of the portal, one bounded step at a time.
 *
 * Every active IMAP mailbox that is not ready is walked whole, by the identifier of its messages up to the upper
 * bound of the pass - the largest identifier when the pass entered the mailbox; messages above it are left to
 * the inline projection. The component of every message is projected whole, only what differs from the stored
 * projection being written, then what the projection must not keep is pruned and the check of the whole
 * mailbox decides on readiness.
 *
 * The whole state of the pass is the cursor `{v, mailboxId, stage, cursor, failed, retries}` with the round
 * position `lastMailboxId` and the mailboxes put off after a failure, `deferred`; a cursor of another format
 * starts the pass over, and an unchanged component writes nothing, so starting over is cheap. The pass never
 * ends for good: once nothing is left it reports itself finished and its agent checks the portal hourly, so a
 * mailbox armed behind the cursor or after the last step is never lost.
 *
 * A mailbox the pass could not make ready is put off with a growing pause - an hour, four hours, a day - so a
 * letter that never projects does not bring the whole mailbox back every hour. Readiness of the mailbox or a
 * bind of the pass, which every event arming it calls, gives the mailbox its next walk at once.
 */
final class ConversationPass
{
	public const VERSION = 3;

	public const STAGE_INDEX = 'index';
	public const STAGE_PRUNE = 'prune';

	/** A transient reconciliation failure gets one retry of the mailbox without an external event. */
	private const COMPLETE_PASS_RETRY_LIMIT = 1;
	/** Pauses before the next walk of a mailbox the pass gave up on, by the number of failed walks in a row. */
	public const RETRY_DELAYS = [3600, 4 * 3600, 24 * 3600];
	/**
	 * Conversations of components above the limit of materialization the cursor remembers for the exact activity;
	 * once there are that many, they are brought to it before the walk goes on, so none is forgotten.
	 */
	public const MERGED_CONVERSATIONS_LIMIT = 1000;

	private const STATE_MODULE = 'main.stepper.mail';
	private const AGENT_NEAR_SECONDS = 600;
	private const AGENT_HURRY_SECONDS = 300;
	/** Serializes the registration of the agent: `b_agent` has no unique key on its name. */
	public const AGENT_LOCK = 'mail_history_backfill_agent';

	public function __construct(
		private readonly ConversationBackfill $backfill = new ConversationBackfill(),
		private readonly ?BackfillSettings $settings = null,
		private readonly int $mergedConversationsLimit = self::MERGED_CONVERSATIONS_LIMIT,
		private readonly ?\Closure $clock = null,
	)
	{
	}

	/**
	 * One step of the pass: at most `$rowLimit` rows of the projection and `$readLimit` messages of one mailbox,
	 * except one indivisible component above them.
	 *
	 * @param array<string, mixed> $state the saved state of the stepper; the step moves its cursor
	 */
	public function step(int $rowLimit, int $readLimit, array &$state): StepReport
	{
		$settings = $this->settings ?? BackfillSettings::read();
		if (($state['v'] ?? null) !== self::VERSION)
		{
			// A cursor of another format is not continued: the pass starts over.
			$state = $this->newRound($state);
		}
		$state += $this->newRound([]);
		$now = $this->now();
		$deferred = $this->deferredMailboxIds($state, $settings, $now);

		if (($state['status'] ?? null) === StepReport::STATUS_FINISHED && (int)$state['mailboxId'] <= 0)
		{
			// The hourly check of a finished pass: a new round only when there is work for it.
			if ($this->backfill->findMailboxNeedingPass(0, $deferred) === null)
			{
				$this->forgetExpiredDeferrals($state, $now);

				return $this->report($state, new StepTally(), $rowLimit, StepReport::STATUS_FINISHED);
			}
			$state = $this->newRound($state);
		}

		$tally = new StepTally();
		$mailboxId = (int)$state['mailboxId'];
		if ($mailboxId > 0)
		{
			try
			{
				$done = !$this->backfill->isMailboxWalkable($mailboxId)
					|| (
						(string)$state['stage'] === self::STAGE_PRUNE
							? $this->prune($state, $tally, $rowLimit, $now)
							: $this->index($state, $tally, $rowLimit, $readLimit, $settings)
					)
				;
			}
			catch (\Throwable $error)
			{
				// The mailbox is put off as one the pass gave up on; the runner pauses the pass after the error.
				$this->defer($state, $mailboxId, $now);
				$this->leaveMailbox($state);

				return $this->report(
					$state,
					$tally,
					$rowLimit,
					StepReport::STATUS_RUNNING,
					StepReport::describeError($error),
				);
			}
			if (!$done)
			{
				return $this->report($state, $tally, $rowLimit);
			}
			$this->leaveMailbox($state);
		}

		return $this->report($state, $tally, $rowLimit, $this->selectNext($state, $settings, $now));
	}

	/**
	 * Arms the agent of the pass after the start of the portal: registers it when it is missing and brings it
	 * within ten minutes when it is due later, or to the end of the pause after the last step when that is later -
	 * only the hourly check is hurried. A bind keeps the mailboxes put off after a failure where they are: it is
	 * called by every letter, also of a mailbox whose failure is the reason it is put off. Only the mailbox named
	 * as recovered gets its next walk at once. Before the start, with the flag off or the stop set it writes nothing
	 * but the reserve anchor of the schedule.
	 *
	 * @param int $recoveredMailboxId a mailbox whose failure may be over, 0 for none
	 */
	public static function bindAgent(string $stepperClass, int $recoveredMailboxId = 0): void
	{
		$stepperClass = ltrim($stepperClass, '\\');
		$settings = BackfillSettings::read();
		if ($settings->isStopped() || !$settings->isFeatureEnabled())
		{
			return;
		}

		$now = time();
		if (!self::hasPortalStarted($settings, $now))
		{
			return;
		}

		if ($recoveredMailboxId > 0)
		{
			self::resetDeferral($stepperClass, $settings, $recoveredMailboxId, $now);
		}
		$name = $stepperClass . '::execAgent();';
		// The pause after the last step is never cut short: only the hourly check is hurried.
		$hurryTo = max($now + self::AGENT_HURRY_SECONDS, StepperRunner::pauseEndsAt($stepperClass));
		$nextExec = ConvertTimeStamp($hurryTo, 'FULL');
		\CTimeZone::Disable();
		try
		{
			$agent = self::findAgent($name, $hurryTo - $now);
			if ($agent === null)
			{
				self::registerAgent($stepperClass, $name, $nextExec, $hurryTo - $now);

				return;
			}

			$fields = [];
			if ($agent['far'])
			{
				$fields['NEXT_EXEC'] = $nextExec;
			}
			if ($agent['periodic'])
			{
				// A periodic agent catches up every missed run without a pause.
				$fields['IS_PERIOD'] = 'N';
			}
			if ($fields !== [])
			{
				\CAgent::Update($agent['id'], $fields);
			}
		}
		finally
		{
			\CTimeZone::Enable();
		}
	}

	/**
	 * Registers the agent under a named lock, so two binds at once register it once. A bind that finds the lock
	 * taken leaves the registration to the one holding it.
	 */
	private static function registerAgent(string $stepperClass, string $name, string $nextExec, int $offset): void
	{
		$connection = Application::getConnection();
		if (!$connection->lock(self::AGENT_LOCK))
		{
			return;
		}

		try
		{
			if (self::findAgent($name, $offset) !== null)
			{
				return;
			}
			\CAgent::AddAgent($name, 'mail', 'N', 1, '', 'Y', $nextExec, 100);
			if ((string)Option::get(self::STATE_MODULE, $stepperClass) === '')
			{
				Option::set(self::STATE_MODULE, $stepperClass, serialize([]));
			}
		}
		finally
		{
			$connection->unlock(self::AGENT_LOCK);
		}
	}

	/**
	 * Gives the mailbox put off after a failure its next walk at once. The state of the pass is not written here -
	 * the agent may be writing it right now; the moment of the reset is, and only when it puts the mailbox off.
	 * The moments of mailboxes no longer put off are dropped with it.
	 */
	private static function resetDeferral(
		string $stepperClass,
		BackfillSettings $settings,
		int $mailboxId,
		int $now,
	): void
	{
		$deferred = (array)(StepperRunner::loadState($stepperClass)['deferred'] ?? []);
		$since = (int)($deferred[$mailboxId]['since'] ?? 0);
		if (!isset($deferred[$mailboxId]) || $since < $settings->retryResetOf($mailboxId) || $since >= $now)
		{
			return;
		}

		$resets = array_intersect_key($settings->mailboxRetryResets, $deferred);
		$resets[$mailboxId] = $now;
		Option::set('mail', BackfillSettings::OPTION_RETRY_RESET, Json::encode((object)$resets));
	}

	/**
	 * Walks the mailbox under the cursor by the identifier of its messages up to the upper bound of the pass and
	 * projects the component of every message, within the limits of the step.
	 *
	 * @return bool whether the mailbox is left and the next one is to be chosen
	 */
	private function index(
		array &$state,
		StepTally $tally,
		int $rowLimit,
		int $readLimit,
		BackfillSettings $settings,
	): bool
	{
		$mailboxId = (int)$state['mailboxId'];
		if (!is_array($state['cursor']))
		{
			if ($this->backfill->findMailboxNeedingPass($mailboxId - 1) !== $mailboxId)
			{
				// Gone, inactive or ready again meanwhile: nothing to walk.
				return true;
			}
			// The upper bound and the mark of the pass are renewed every time the pass enters the mailbox. The mark
			// goes first: a letter saved before the bound is read and left unprojected must replace it, not be
			// overwritten by it.
			$mark = $this->backfill->beginPass($mailboxId);
			$state['cursor'] = [
				'maxId' => $this->backfill->findMaxMessageId($mailboxId),
				'after' => 0,
				'covered' => [],
				'mark' => $mark,
			];
		}

		$exhausted = $this->walk($state, $tally, $rowLimit, $readLimit, $settings);
		$state['failed'] = (int)$state['failed'] + $tally->failed;
		if ($exhausted)
		{
			$state['stage'] = self::STAGE_PRUNE;
		}

		return false;
	}

	/**
	 * Walks the messages of the mailbox after the cursor up to the upper bound of the pass. A message whose
	 * component has already been projected by the walk is passed over, also in the next steps: the cursor keeps
	 * the covered messages ahead of it, so a large conversation is read once and not once for every message.
	 *
	 * @return bool whether the mailbox is walked to its end
	 */
	private function walk(
		array &$state,
		StepTally $tally,
		int $rowLimit,
		int $readLimit,
		BackfillSettings $settings,
	): bool
	{
		$mailboxId = (int)$state['mailboxId'];
		$cursor = &$state['cursor'];
		$pageSize = max(1, $readLimit);
		$covered = array_fill_keys(array_map('intval', (array)($cursor['covered'] ?? [])), true);
		while (true)
		{
			$messageIds = $this->backfill->findMessageIdsAfter($mailboxId, (int)$cursor['after'], $pageSize);
			// Letters already projected as they have to be are read for the whole page at once.
			$settled = array_fill_keys($this->backfill->findSettledMessageIds(
				$mailboxId,
				array_values(array_filter(
					$messageIds,
					static fn(int $id): bool => $id <= (int)$cursor['maxId'] && !isset($covered[$id]),
				)),
			), true);
			foreach ($messageIds as $messageId)
			{
				if ($messageId > (int)$cursor['maxId'])
				{
					return true;
				}
				if (!isset($covered[$messageId]))
				{
					if ($tally->isSpent($rowLimit, $readLimit))
					{
						$this->keepCovered($cursor, $covered, $settings->componentMaxMessages);

						return false;
					}
					if (isset($settled[$messageId]))
					{
						$tally->addSettled();
						$cursor['after'] = $messageId;

						continue;
					}
					if (!$this->settleRememberedMerges($state, $tally, $rowLimit, $readLimit))
					{
						$this->keepCovered($cursor, $covered, $settings->componentMaxMessages);

						return false;
					}
					$projected = $this->project(
						$mailboxId,
						$messageId,
						$tally,
						$rowLimit,
						$readLimit,
						$settings,
						$cursor,
					);
					if ($projected === null)
					{
						$this->keepCovered($cursor, $covered, $settings->componentMaxMessages);

						return false;
					}
					foreach ($projected as $coveredId)
					{
						$covered[$coveredId] = true;
					}
				}
				$cursor['after'] = $messageId;
			}

			if (count($messageIds) < $pageSize)
			{
				return true;
			}
		}
	}

	/**
	 * Keeps in the cursor the covered messages ahead of it, the nearest ones first, at most `$limit`: a message
	 * left out is only projected once more, which writes nothing.
	 *
	 * @param array<int, true> $covered
	 */
	private function keepCovered(array &$cursor, array $covered, int $limit): void
	{
		$after = (int)$cursor['after'];
		$ahead = array_values(array_filter(array_keys($covered), static fn(int $id): bool => $id > $after));
		sort($ahead);
		$cursor['covered'] = array_slice($ahead, 0, max(1, $limit));
	}

	/**
	 * Projects the component of the message within what is left of the limits of the step.
	 *
	 * @return int[]|null the messages the component accounts for; null when the step has to end before the
	 *     message: there is no room for its component, or a huge component has to be merged further
	 */
	private function project(
		int $mailboxId,
		int $messageId,
		StepTally $tally,
		int $rowLimit,
		int $readLimit,
		BackfillSettings $settings,
		array &$cursor,
	): ?array
	{
		while (true)
		{
			$first = $tally->components === 0;
			$result = $this->backfill->projectComponent(
				$mailboxId,
				$messageId,
				$rowLimit,
				$settings->componentMaxMessages,
				$first ? null : $rowLimit - $tally->rows,
				$first ? null : $readLimit - $tally->read,
				array_map('intval', (array)($cursor['large'] ?? [])),
			);
			if ($result['deferred'])
			{
				return null;
			}

			$tally->add($result);
			$this->rememberMerged($cursor, (int)($result['conversationId'] ?? 0));
			$this->rememberLarge($cursor, (int)($result['conversationId'] ?? 0));
			if ($result['complete'])
			{
				return array_map('intval', $result['messageIds']);
			}
			if ($tally->isSpent($rowLimit, $readLimit))
			{
				// A component above the limit of materialization is merged in portions: the same message again.
				return null;
			}
		}
	}

	/**
	 * Remembers the conversation a portion of the incremental merge went into, for its exact activity. The list
	 * may go above its limit by the conversations of one component; the walk settles them before the next one.
	 */
	private function rememberMerged(array &$cursor, int $conversationId): void
	{
		$merged = (array)($cursor['merged'] ?? []);
		if ($conversationId > 0 && !in_array($conversationId, $merged, true))
		{
			$merged[] = $conversationId;
		}
		$cursor['merged'] = $merged;
	}

	/**
	 * Remembers the conversation a portion of the incremental merge went into as one above the limit of
	 * materialization, so the next letters of it are merged without reading the conversation again. At most
	 * {@see self::MERGED_CONVERSATIONS_LIMIT}, the latest ones: a conversation forgotten is only read once more.
	 */
	private function rememberLarge(array &$cursor, int $conversationId): void
	{
		$large = array_map('intval', (array)($cursor['large'] ?? []));
		if ($conversationId > 0 && !in_array($conversationId, $large, true))
		{
			$large[] = $conversationId;
			$large = array_slice($large, -max(1, $this->mergedConversationsLimit));
		}
		$cursor['large'] = $large;
	}

	/**
	 * Brings the remembered conversations to their exact activity in the middle of the walk once the cursor holds
	 * as many as it may, so the memory of the cursor stays bounded and no conversation is dropped.
	 *
	 * @return bool whether the walk may go on within this step
	 */
	private function settleRememberedMerges(array &$state, StepTally $tally, int $rowLimit, int $readLimit): bool
	{
		if (count((array)($state['cursor']['merged'] ?? [])) < max(1, $this->mergedConversationsLimit))
		{
			return true;
		}
		return $this->reconcileMerged($state, $tally, $rowLimit) && !$tally->isSpent($rowLimit, $readLimit);
	}

	/**
	 * Brings the conversations of the incremental merge to their exact activity, within the limit of the step: the
	 * merge only advanced it, and a value that has to go down - the newest letter moved out of a folder - is left
	 * otherwise.
	 *
	 * Failures are counted in the tally only; the caller carries them over to the state.
	 *
	 * @return bool whether every remembered conversation is done
	 */
	private function reconcileMerged(array &$state, StepTally $tally, int $rowLimit): bool
	{
		$mailboxId = (int)$state['mailboxId'];
		$merged = array_map('intval', (array)($state['cursor']['merged'] ?? []));
		while ($merged !== [] && $tally->rows < $rowLimit)
		{
			$result = $this->backfill->reconcileConversationActivity($mailboxId, array_shift($merged));
			$tally->rows += $result['rows'];
			if ($result['failed'])
			{
				$tally->failed++;
			}
		}
		$state['cursor']['merged'] = $merged;

		return $merged === [];
	}

	/**
	 * Removes what the projection of the mailbox must not keep, then lets the check decide on readiness.
	 *
	 * @return bool whether the mailbox is left and the next one is to be chosen
	 */
	private function prune(array &$state, StepTally $tally, int $rowLimit, int $now): bool
	{
		$mailboxId = (int)$state['mailboxId'];
		if (!is_array($state['cursor']))
		{
			$state['cursor'] = [];
		}
		$failedBefore = $tally->failed;
		$reconciled = $this->reconcileMerged($state, $tally, $rowLimit);
		$state['failed'] = (int)$state['failed'] + $tally->failed - $failedBefore;
		if (!$reconciled || $tally->rows >= $rowLimit)
		{
			return false;
		}
		$pruneCursor = is_array($state['cursor']) ? (array)($state['cursor']['prune'] ?? []) : [];
		$portion = $this->backfill->prunePortion($mailboxId, max(1, $rowLimit - $tally->rows), $pruneCursor);
		$state['cursor']['prune'] = (array)($portion['cursor'] ?? []);
		$tally->rows += $portion['removed'];
		$tally->failed += $portion['failed'];
		$state['failed'] = (int)$state['failed'] + $portion['failed'];
		if (!$portion['exhausted'])
		{
			return false;
		}

		$cursor = is_array($state['cursor']) ? $state['cursor'] : [];
		$ready = $this->backfill->completePass(
			$mailboxId,
			(int)$state['failed'],
			isset($cursor['maxId']) ? (int)$cursor['maxId'] : null,
			isset($cursor['mark']) ? (string)$cursor['mark'] : null,
		);
		if (!$ready && (int)$state['retries'] < self::COMPLETE_PASS_RETRY_LIMIT)
		{
			$state['retries'] = (int)$state['retries'] + 1;
			$state['stage'] = self::STAGE_INDEX;
			$state['cursor'] = null;
			$state['failed'] = 0;

			return false;
		}
		if ($ready)
		{
			unset($state['deferred'][$mailboxId]);
		}
		else
		{
			// Walked again only after its pause, not by this round.
			$this->defer($state, $mailboxId, $now);
		}

		return true;
	}

	/**
	 * Puts the cursor on the next mailbox the pass has to walk; only reads. A mailbox armed behind the cursor
	 * starts a new round from the first mailbox (AC-022).
	 *
	 * @return string status of the pass
	 */
	private function selectNext(array &$state, BackfillSettings $settings, int $now): string
	{
		$deferred = $this->deferredMailboxIds($state, $settings, $now);
		$next =
			$this->backfill->findMailboxNeedingPass((int)$state['lastMailboxId'], $deferred)
			?? $this->backfill->findMailboxNeedingPass(0, $deferred)
		;
		if ($next === null)
		{
			$this->forgetExpiredDeferrals($state, $now);
			$state = $this->newRound($state);

			return StepReport::STATUS_FINISHED;
		}

		$state['mailboxId'] = $next;
		$state['lastMailboxId'] = $next;
		$state['stage'] = self::STAGE_INDEX;
		$state['cursor'] = null;
		$state['failed'] = 0;
		$state['retries'] = 0;

		return StepReport::STATUS_RUNNING;
	}

	private function leaveMailbox(array &$state): void
	{
		$state['mailboxId'] = 0;
		$state['stage'] = self::STAGE_INDEX;
		$state['cursor'] = null;
		$state['failed'] = 0;
		$state['retries'] = 0;
	}

	/** Puts the mailbox off for the pause of its failed walks in a row. */
	private function defer(array &$state, int $mailboxId, int $now): void
	{
		$attempts = (int)($state['deferred'][$mailboxId]['attempts'] ?? 0) + 1;
		$state['deferred'][$mailboxId] = [
			'attempts' => $attempts,
			'since' => $now,
			'until' => $now + self::RETRY_DELAYS[min($attempts, count(self::RETRY_DELAYS)) - 1],
		];
	}

	/**
	 * The mailboxes still put off. A bind naming the mailbox as recovered after its deferral takes it back with its
	 * count of failures; one in the same second as the deferral does not, so the deferral just made is never
	 * dropped at once.
	 *
	 * @return int[]
	 */
	private function deferredMailboxIds(array &$state, BackfillSettings $settings, int $now): array
	{
		$ids = [];
		foreach ((array)$state['deferred'] as $mailboxId => $deferral)
		{
			if ((int)($deferral['since'] ?? 0) < $settings->retryResetOf((int)$mailboxId))
			{
				unset($state['deferred'][$mailboxId]);
			}
			elseif ((int)($deferral['until'] ?? 0) > $now)
			{
				$ids[] = (int)$mailboxId;
			}
		}

		return $ids;
	}

	/**
	 * Drops the deferrals whose pause is over once no mailbox needs the pass: their mailboxes are ready, inactive
	 * or gone, or they would have been chosen.
	 */
	private function forgetExpiredDeferrals(array &$state, int $now): void
	{
		foreach ((array)$state['deferred'] as $mailboxId => $deferral)
		{
			if ((int)($deferral['until'] ?? 0) <= $now)
			{
				unset($state['deferred'][$mailboxId]);
			}
		}
	}

	/**
	 * A state at the start of a round from the first mailbox; the counters of the stepper state and the deferred
	 * mailboxes are kept.
	 *
	 * @return array<string, mixed>
	 */
	private function newRound(array $state): array
	{
		return array_merge(
			array_intersect_key($state, array_flip(['steps', 'count', 'status', 'deferred'])),
			[
				'v' => self::VERSION,
				'mailboxId' => 0,
				'stage' => self::STAGE_INDEX,
				'cursor' => null,
				'failed' => 0,
				'retries' => 0,
				'lastMailboxId' => 0,
			],
			['deferred' => (array)($state['deferred'] ?? [])],
		);
	}

	private function report(
		array &$state,
		StepTally $tally,
		int $rowLimit,
		string $status = StepReport::STATUS_RUNNING,
		?string $error = null,
	): StepReport
	{
		$state['steps'] = (int)($state['steps'] ?? 0) + $tally->read;

		return new StepReport(
			rows: $tally->rows,
			read: $tally->read,
			// Whatever went above the limit of the step - an indivisible component, the activity of a merged
			// portion, a cleanup - is compensated by the pause, so the window limit holds.
			oversized: $tally->oversized || $tally->rows > $rowLimit,
			failed: $tally->failed,
			status: $status,
			stage: (string)$state['stage'],
			error: $error,
		);
	}

	private function now(): int
	{
		return $this->clock === null ? time() : ($this->clock)();
	}

	private static function hasPortalStarted(BackfillSettings $settings, int $now): bool
	{
		$repository = new HistoryBackfillScheduleRepository();
		$schedule = $repository->load() ?? $repository->fixAnchorIfAbsent($now, $settings->windowSeconds());
		$service = new ScheduleService();
		// Only the agent of the pass writes the history of the schedule; here it is only read.
		$observed = $service->observe($schedule, $now, true, $settings->windowSeconds());
		if ($observed !== null)
		{
			$schedule = $observed;
		}

		return $schedule->started || $service->startAt($schedule, $service->portalId()) <= $now;
	}

	/**
	 * @param int $offset seconds from now the bind wants the agent at; an agent due later is far
	 * @return array{id: int, far: bool, periodic: bool}|null
	 */
	private static function findAgent(string $name, int $offset): ?array
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$row = $connection->query(
			'SELECT ID, IS_PERIOD,'
			. ' CASE WHEN NEXT_EXEC > ' . $helper->addSecondsToDateTime(max(self::AGENT_NEAR_SECONDS, $offset))
			. ' THEN 1 ELSE 0 END AS IS_FAR'
			. " FROM b_agent WHERE MODULE_ID = 'mail'"
			. " AND NAME IN ('" . $helper->forSql($name) . "', '" . $helper->forSql('\\' . $name) . "')"
			. ' ORDER BY ID ASC',
		)->fetch();
		if ($row === false)
		{
			return null;
		}

		return [
			'id' => (int)$row['ID'],
			'far' => (int)$row['IS_FAR'] === 1,
			'periodic' => (string)$row['IS_PERIOD'] === 'Y',
		];
	}
}
