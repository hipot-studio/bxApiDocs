<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Operation\HandOut\IssueForRecipient;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\DateTime;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\FailureReason;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\HandOut\HandOutStatus;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Queue of the hand-out operations: it takes the positions waiting in them to their snapshots, a batch
 * per call. A batch is served per call and not a position, because a hand-out is as often a whole group
 * of employees as one person, and one position per call would fit into no reasonable waiting term.
 *
 * The waiting term of an operation belongs here as well: it is bound to the throughput of this queue, so
 * the budget of a pass, the interval of the agent and the term are changed together (Q-3 of the SDD).
 */
class HandOutQueueService
{
	/**
	 * Copies built per pass and the interval the agent of the queue is registered with. Both belong to
	 * the waiting term: getWaitingTermSeconds() is derived from them.
	 *
	 * The budget counts copies and not recipients on purpose: the pass spends its time on the builds of
	 * the PDF, which are synchronous and go one per pair of a recipient and a template, so a batch of
	 * recipients would cost ten times more on an operation of ten documents than on an operation of one.
	 */
	public const QUEUE_DOCUMENT_BUDGET = 20;
	public const QUEUE_INTERVAL_SECONDS = 60;

	private const WAITING_TERM_RESERVE = 3;

	/**
	 * How long a pass may spend before it stops taking positions. The budget of copies bounds a pass only
	 * while a copy costs what the term was counted with, and nothing on the side of the signing service
	 * is held to that: the clock is the bound that holds whatever the service does.
	 *
	 * It bounds the pass between two positions, inside the step of one position between two templates,
	 * and inside one template between two batches of the filling of its fields - a position of a
	 * twenty-template operation would otherwise build its whole kit without ever reading the clock, and
	 * the filling of a document of a thousand recipients is thirty-four requests to the service on its
	 * own. What is left uninterruptible is one batch and one build, so the pass overruns this budget by
	 * at most the cost of one of those (see IssueForRecipient::isPassOutOfTime()).
	 */
	public const QUEUE_PASS_TIME_BUDGET_SECONDS = self::QUEUE_INTERVAL_SECONDS * self::WAITING_TERM_RESERVE;

	/**
	 * What one copy has to fit into for the waiting term to hold: the time budget of a pass shared
	 * between the copies of that pass. The whole term of every operation is counted on this number, and
	 * the number itself has never been measured (Q-3), so a copy that outlives it is logged.
	 */
	public const COPY_TIME_ENVELOPE_SECONDS = self::QUEUE_PASS_TIME_BUDGET_SECONDS / self::QUEUE_DOCUMENT_BUDGET;

	/**
	 * The floor covers a portal whose agents are called rarely: an operation of one recipient must not
	 * be declared failed before the queue has been touched at all.
	 */
	private const MIN_WAITING_TERM_SECONDS = 900;

	private const EXPIRED_OPERATION_BATCH_SIZE = 20;

	/**
	 * What one pass spends on the cards it owes: operations it looks through for them, and cards it sends
	 * again. Kept apart from the budget of copies, which counts the builds of the PDF - a repeated card is
	 * one call of the messenger and no build at all.
	 */
	private const QUEUED_OPERATION_BATCH_SIZE = 20;
	private const DELIVERY_RETRY_BUDGET = 20;

	/**
	 * What one pass spends on the summaries it owes. Smaller than the budget of the cards and for the
	 * same reason it is kept apart from it: an operation owes at most one summary, so a batch of ten is
	 * ten operations whose initiator is still without the result of their hand-out.
	 */
	private const SUMMARY_RETRY_BATCH_SIZE = 10;
	private const ARCHIVE_BUILD_BUDGET = self::QUEUE_DOCUMENT_BUDGET;
	private const ARCHIVE_PASS_TIME_BUDGET_SECONDS = self::QUEUE_PASS_TIME_BUDGET_SECONDS;
	private const ARCHIVE_BUILD_STALE_SECONDS = self::QUEUE_PASS_TIME_BUDGET_SECONDS * 2;
	private const ARCHIVE_BUILD_ATTEMPT_LIMIT = 3;

	/**
	 * The part of the clock of a pass the sweep of the owed cards may spend. The repeats go before the
	 * builds, but not at any price: the cards pile up undelivered exactly when the messenger is unwell,
	 * and an unwell messenger is more often slow than quick to refuse. Without a bound of its own such a
	 * sweep takes the whole pass, no copy of that pass is built at all, and the operations standing in the
	 * queue reach their term unserved - a failure of the delivery turned into documents nobody assembled.
	 */
	private const DELIVERY_RETRY_TIME_SHARE = 0.25;

	/**
	 * The part of the clock of a pass the sweep of the owed summaries may spend on top of the share of
	 * the cards. A share of its own and not a piece of theirs: the summaries are swept after the cards,
	 * and a messenger slow enough to spend the whole share of the cards would otherwise leave every
	 * closed operation without its summary for as long as it stayed slow - until the windows of them all
	 * had run out.
	 */
	private const SUMMARY_RETRY_TIME_SHARE = 0.1;

	/**
	 * How long after the issue of a position its card may still be offered again. The repeats end here and
	 * not with the term of the operation: the summary reaches the initiator only when the operation closes
	 * (AC-066), so one recipient whose chat never takes the card would hold that summary for the whole
	 * term - a quarter of an hour of silence on a hand-out that took a minute.
	 *
	 * Counted in passes of the agent, because a pass is what one repeat costs: five of them outlive a
	 * messenger that is briefly down, and a card that never went out within them is named undelivered in
	 * the summary instead of being waited for.
	 *
	 * The repeats of the summary of an operation are bounded by the same window, counted from the moment
	 * the operation closed: one refusal of the messenger costs the same there and lasts as long.
	 */
	private const DELIVERY_RETRY_WINDOW_SECONDS = self::QUEUE_INTERVAL_SECONDS * 5;

	private const FAILURE_DETAILS_LIMIT = 255;

	private const DETAILS_TERM_RAN_OUT = 'The waiting term of the hand-out operation ran out';
	private const DETAILS_OPERATION_CLOSED = 'The hand-out operation was closed before the position was served';

	private readonly HandOutRepository $handOutRepository;
	private readonly LoggerInterface $logger;
	private readonly ChatMessageService $chatMessageService;
	private readonly SourceRepository $sourceRepository;
	private readonly ?QueueWakeupService $queueWakeupService;
	/** @var array<int, list<\Bitrix\Sign\Item\HandOut\Source>> */
	private array $sourcesByHandOutId = [];
	private readonly OperationArchiveService $operationArchiveService;
	private readonly FileRepository $fileRepository;

	public function __construct(
		?HandOutRepository $handOutRepository = null,
		?LoggerInterface $logger = null,
		?ChatMessageService $chatMessageService = null,
		?SourceRepository $sourceRepository = null,
		?QueueWakeupService $queueWakeupService = null,
		?OperationArchiveService $operationArchiveService = null,
		?FileRepository $fileRepository = null,
	)
	{
		$this->handOutRepository = $handOutRepository ?? Container::instance()->getHandOutRepository();
		$this->logger = $logger ?? Container::instance()->getLogger('HandOut');
		$this->chatMessageService = $chatMessageService ?? Container::instance()->getHandOutChatMessageService();
		$this->sourceRepository = $sourceRepository ?? new SourceRepository();
		$this->queueWakeupService = $queueWakeupService;
		$this->operationArchiveService = $operationArchiveService
			?? Container::instance()->getHandOutOperationArchiveService()
		;
		$this->fileRepository = $fileRepository ?? Container::instance()->getFileRepository();
	}

	/**
	 * How long an operation may wait for its positions to be served. The term grows with the number of
	 * copies the operation asks for: a constant would be excessive on five recipients and too short on
	 * four hundred (Q-3).
	 */
	public function getWaitingTermSeconds(int $documentCount): int
	{
		$passes = (int)ceil(max($documentCount, 1) / self::QUEUE_DOCUMENT_BUDGET);
		$term = $passes * self::QUEUE_INTERVAL_SECONDS * self::WAITING_TERM_RESERVE;

		return max($term, self::MIN_WAITING_TERM_SECONDS);
	}

	/**
	 * Serves the positions waiting in the queue, oldest first, until the budget of copies or the budget of
	 * time is spent. The unit of the budget is a pair of a position and a template and not a position:
	 * an operation may carry a hundred templates, and a position taken as a whole would build a hundred
	 * copies inside a pass allowed twenty. A position whose kit did not fit into the pass keeps waiting
	 * with the copies it did get, and the next pass continues it without building any of them again
	 * (AC-039).
	 *
	 * @param int|null $documentBudget copies to build in this pass instead of the default budget
	 * @param int|null $timeBudgetSeconds seconds to spend in this pass instead of the default budget
	 *
	 * @return int positions taken from the queue in this pass
	 */
	public function drainQueue(?int $documentBudget = null, ?int $timeBudgetSeconds = null): int
	{
		$budget = $documentBudget ?? self::QUEUE_DOCUMENT_BUDGET;
		if ($budget < 1)
		{
			return 0;
		}

		$timeBudget = $timeBudgetSeconds ?? self::QUEUE_PASS_TIME_BUDGET_SECONDS;
		$startedAt = $this->passClock();
		$this->sourcesByHandOutId = [];

		/** @var array<int, HandOut|null> $handOuts */
		$handOuts = [];

		// the cards the queue still owes go before anything new is built: a recipient whose card never
		// went out holds their documents without knowing it, and the chat is their only way to them
		$resent = $this->retryDeliveries($handOuts, $startedAt, $timeBudget);

		// the summaries of the operations that closed without their initiator having been told come
		// next: such an operation has left the queue, so nothing else will ever offer its summary again
		$summaries = $this->retrySummaries($startedAt, $timeBudget);

		// one position of an operation of one template costs one copy, so the budget is also the largest
		// number of positions a pass can take
		$items = $this->handOutRepository->listUnprocessedItems($budget);

		$served = 0;
		$spent = 0;
		$buildSeconds = 0.0;
		$outOfTime = false;

		foreach ($items as $item)
		{
			if ($spent >= $budget)
			{
				break;
			}

			if ($this->passClock() - $startedAt >= $timeBudget)
			{
				// the rest of the budget is served by the next call of the agent: a pass that outlives
				// its own budget makes the term of every operation standing behind it wrong
				$outOfTime = true;

				break;
			}

			// an operation that is gone is remembered as gone: `??=` counts a stored null as a miss and
			// would read it again on every position of it left in the queue
			if (!array_key_exists($item->handOutId, $handOuts))
			{
				$handOuts[$item->handOutId] = $this->handOutRepository->getById($item->handOutId);
			}

			$handOut = $handOuts[$item->handOutId];
			$served++;

			// a position whose operation is closed or gone can never be served, and leaving it waiting
			// would keep it in every pass from now on
			if ($handOut === null)
			{
				$this->failItem($item, self::DETAILS_OPERATION_CLOSED);

				continue;
			}

			if ($handOut->status !== HandOutStatus::Queued)
			{
				$this->failItem($item, self::DETAILS_TERM_RAN_OUT);

				continue;
			}

			$step = $this->issueItem(
				$handOut,
				$item,
				$budget - $spent,
				fn(): bool => $this->passClock() - $startedAt >= $timeBudget,
			);
			$spent += $step['copies'];
			$buildSeconds += $step['seconds'];
		}

		foreach ($handOuts as $handOut)
		{
			if ($handOut !== null)
			{
				$this->closeWhenDrained($handOut);
			}
		}

		$this->logPass(
			$served,
			$spent,
			$buildSeconds,
			$this->passClock() - $startedAt,
			$outOfTime,
			$resent,
			$summaries,
		);

		return $served;
	}

	/**
	 * Builds archives outside the issuing pass. An archive may contain every copy of an operation and is
	 * deliberately not charged to the small document budget: a separate agent and lock keep a large ZIP
	 * from holding the queue of all document issues. The count keeps pace with the maximum number of
	 * one-document operations an issuing pass can finish, and the clock stops admitting more archives when
	 * this worker spends its own pass budget. One archive already started stays uninterruptible because
	 * ZipArchive is not resumable.
	 *
	 * @return int archive builds attempted
	 */
	public function buildArchives(?int $buildBudget = null, ?int $timeBudgetSeconds = null): int
	{
		$budget = $buildBudget ?? self::ARCHIVE_BUILD_BUDGET;
		if ($budget < 1)
		{
			return 0;
		}

		$timeBudget = $timeBudgetSeconds ?? self::ARCHIVE_PASS_TIME_BUDGET_SECONDS;
		$startedAt = $this->passClock();
		$moment = new DateTime();
		$staleBefore = $moment->withAddSeconds(-self::ARCHIVE_BUILD_STALE_SECONDS);
		$candidates = $this->handOutRepository->listArchivesToBuild(
			$budget,
			$moment,
			$staleBefore,
		);
		$attempted = 0;
		foreach ($candidates as $handOut)
		{
			if ($this->passClock() - $startedAt >= $timeBudget)
			{
				break;
			}

			if ($this->handOutRepository->hasUnprocessedItems($handOut->getId()))
			{
				continue;
			}

			$this->prepareArchive($handOut);
			$this->closeWhenDrained($handOut);
			$attempted++;
			if ($attempted >= $budget)
			{
				break;
			}
		}

		return $attempted;
	}

	/**
	 * The cards the queue still owes: positions that hold their snapshots while their recipient has not
	 * been told about them.
	 *
	 * A delivery is a best effort and its failure rolls nothing back, but in this delivery the card is the
	 * only way an employee learns of their documents at all, so one refusal of the messenger must not be
	 * final. The repeats are bounded twice over: a card is offered only while the issue behind it is
	 * inside DELIVERY_RETRY_WINDOW_SECONDS, and the sweep as a whole gets a share of the clock of the pass
	 * and not all of it. What went out by the end of the window is what the summary of the operation
	 * counts as delivered, and the rest it names undelivered (AC-066).
	 *
	 * The budget of the cards is shared out between the operations of the sweep instead of going to
	 * whoever comes first. The window of a card runs from its issue, so an operation holding more owed
	 * cards than the whole budget would take every pass of that window, and the cards of the operations
	 * behind it would reach the end of theirs without ever having been offered a repeat - which is the
	 * case the window was made for, since cards pile up everywhere at once when the messenger is unwell.
	 * The share is recounted over what is left and over the operations not yet reached, so an operation
	 * with few owed cards hands the rest of its share on rather than wasting it.
	 *
	 * @param array<int, HandOut|null> $handOuts operations of this pass, filled in by the sweep
	 *
	 * @return int cards that went out on a repeat
	 */
	private function retryDeliveries(array &$handOuts, float $startedAt, float $timeBudget): int
	{
		$resent = 0;
		$left = self::DELIVERY_RETRY_BUDGET;
		$sweepBudget = $timeBudget * self::DELIVERY_RETRY_TIME_SHARE;
		$window = $this->retryWindowStart();

		$queued = $this->handOutRepository->listQueued(self::QUEUED_OPERATION_BATCH_SIZE)->toArray();
		$unreached = count($queued);

		foreach ($queued as $handOut)
		{
			$unreached--;
			if ($left < 1)
			{
				break;
			}

			// the operations of the sweep are the open ones, so the pass that follows reads none of them
			// again - and closes the ones its own deliveries have just drained
			$handOuts[$handOut->getId()] = $handOut;
			if (!$this->deliversToChat($handOut))
			{
				continue;
			}

			$allowance = max(1, intdiv($left, $unreached + 1));
			foreach ($this->handOutRepository->listUndeliveredItems($handOut->getId(), $allowance, $window) as $item)
			{
				// the clock is read per card and not per operation: a sweep that finds nothing to send
				// costs the pass no time of its own
				if ($this->passClock() - $startedAt >= $sweepBudget)
				{
					break 2;
				}

				$left--;
				$this->deliverToRecipient($handOut, $item);
				if ($item->delivered)
				{
					$resent++;
				}
			}
		}

		return $resent;
	}

	/**
	 * The summaries the queue still owes: operations that closed without their initiator having been
	 * told what came of the hand-out, their own summary among the things the report names - the
	 * documents nobody received are in it and nowhere else.
	 *
	 * An operation leaves the queue when it closes, so no other part of a pass ever looks at it again:
	 * one refusal of the messenger here is final unless it is swept. The repeats are bounded the way the
	 * ones of a card are - by the window, counted from the closing, and by a share of the clock of the
	 * pass - and the sweep goes after the cards, whose recipients are still waiting to learn that they
	 * have documents at all.
	 *
	 * @return int summaries that went out on a repeat
	 */
	private function retrySummaries(float $startedAt, float $timeBudget): int
	{
		$sent = 0;
		$sweepBudget = $timeBudget * (self::DELIVERY_RETRY_TIME_SHARE + self::SUMMARY_RETRY_TIME_SHARE);

		$owed = $this->handOutRepository->listUndeliveredSummaries(
			self::SUMMARY_RETRY_BATCH_SIZE,
			$this->retryWindowStart(),
		);

		foreach ($owed as $handOut)
		{
			// the clock is read per summary: a sweep that finds nothing costs the pass no time of its own
			if ($this->passClock() - $startedAt >= $sweepBudget)
			{
				break;
			}

			if ($this->sendSummary($handOut))
			{
				$sent++;
			}
		}

		return $sent;
	}

	/**
	 * The earliest issue whose card is still worth another attempt. Read from the clock of the wall and
	 * not from the clock of the pass: the window belongs to the position, which was issued in some earlier
	 * pass, while passClock() only measures the one running now.
	 */
	private function retryWindowStart(): DateTime
	{
		return (new DateTime())->withAddSeconds(-self::DELIVERY_RETRY_WINDOW_SECONDS);
	}

	/**
	 * Operations that did not reach the end of their queue within their term. The positions still waiting
	 * in such an operation are closed together with it: the step of a position must not start an issue
	 * behind the back of the initiator, who has already been told the operation failed.
	 *
	 * @return int positions closed together with their operations
	 */
	public function expireOutdated(?DateTime $moment = null, ?int $limit = null): int
	{
		$moment ??= new DateTime();
		$expired = 0;

		$outdated = $this->handOutRepository->listExpired(
			$moment,
			$limit ?? self::EXPIRED_OPERATION_BATCH_SIZE,
		);
		foreach ($outdated as $handOut)
		{
			if ($this->deferOperationWaitingItsTurn($handOut, $moment))
			{
				continue;
			}

			$closed = $this->handOutRepository->expireWaitingItems($handOut->getId(), self::DETAILS_TERM_RAN_OUT);
			if ($handOut->archiveStatus === ArchiveStatus::Pending || $handOut->archiveStatus === ArchiveStatus::Building)
			{
				$this->handOutRepository->markArchiveFailed($handOut->getId());
				$handOut->archiveStatus = ArchiveStatus::Failed;
			}

			// the term running out over an operation whose positions have all been worked on takes
			// nothing away from the recipients: such an operation is finished, not failed
			$this->closeOperation($handOut, $closed > 0 ? HandOutStatus::Failed : HandOutStatus::Done);
			$expired += $closed;
		}

		return $expired;
	}

	/**
	 * An operation whose turn in the queue has not come yet is given its term anew instead of being
	 * declared failed. The term is counted from the volume of one operation while the queue is one for
	 * the whole portal, so a hand-out standing behind a large neighbour would otherwise be refused
	 * without ever having been taken into a pass - and the repeat of it would stand in the same queue
	 * behind the same neighbour.
	 *
	 * The term still bounds the operation itself. It is moved only while the queue owes positions older
	 * than the oldest of this one, and those leave the queue before it: every one of them is either
	 * served or closed together with its own operation.
	 *
	 * @return bool whether the operation was left in the queue instead of being closed
	 */
	private function deferOperationWaitingItsTurn(HandOut $handOut, DateTime $moment): bool
	{
		if (!$this->handOutRepository->hasWaitingItemsBefore($handOut->getId()))
		{
			return false;
		}

		// the whole volume of the operation and not what is left of it: the copies already built cost the
		// queue nothing on a repeat, and a term counted short here would expire the operation next time
		$expiresAt = $moment->withAddSeconds($this->getWaitingTermSeconds($handOut->documentCount));
		$this->handOutRepository->updateExpiresAt($handOut->getId(), $expiresAt);
		$handOut->expiresAt = $expiresAt;

		$this->logger->info(
			'sign hand-out queue: the term of an operation still waiting for its turn is moved,'
			. ' handOutId={handOutId}, expiresAt={expiresAt}',
			[
				'handOutId' => $handOut->getId(),
				'expiresAt' => $expiresAt->format('Y-m-d H:i:s'),
			],
		);

		return true;
	}

	/**
	 * The step of one position, which writes the reached state into the position itself.
	 *
	 * @param int|null $copyBudget copies the step may build before it leaves the rest of the kit of the
	 *                             recipient to the next pass
	 * @param \Closure(): bool|null $outOfTime whether the pass has spent its time budget by now
	 */
	protected function issue(
		HandOut $handOut,
		HandOutItem $item,
		?int $copyBudget = null,
		?\Closure $outOfTime = null,
	): Main\Result
	{
		$sources = $handOut->documentIds === [] ? null : ($this->sourcesByHandOutId[$handOut->getId()] ?? []);

		return (new IssueForRecipient(
			$handOut,
			$item,
			$copyBudget,
			$outOfTime,
			sources: $sources,
		))->launch();
	}

	/**
	 * A failure of one recipient is written into their position and logged, and the pass goes on to the
	 * next one: a hand-out is not cancelled because one employee could not get their copy (AC-073).
	 *
	 * @return array{copies: int, seconds: float} what the step spent of the budget of the pass
	 */
	private function issueItem(
		HandOut $handOut,
		HandOutItem $item,
		int $copyBudget,
		\Closure $outOfTime,
	): array
	{
		try
		{
			$this->prepareCurrentDocumentSources($handOut);
			$result = $this->issue($handOut, $item, $copyBudget, $outOfTime);
		}
		catch (Throwable $exception)
		{
			$this->logger->error(
				'sign hand-out queue: the step of a position threw, handOutId={handOutId},'
				. ' handOutItemId={itemId}, message={message}',
				[
					'handOutId' => $handOut->getId(),
					'itemId' => $item->getId(),
					'message' => $exception->getMessage(),
				],
			);

			// what the step had built before it threw is not known, so the position is charged the most
			// it was allowed to build
			return [
				'copies' => min(max(count($handOut->templateIds ?: $handOut->documentIds), 1), $copyBudget),
				'seconds' => 0.0,
			];
		}

		$spent = $this->spentByStep($result);

		if (!$result->isSuccess())
		{
			// the position stays in the queue: what the step could not finish this time is repeated by
			// the next pass, and the term of the operation bounds the repeats
			$this->logger->warning(
				'sign hand-out queue: a position keeps waiting, handOutId={handOutId},'
				. ' handOutItemId={itemId}, errors={errors}',
				[
					'handOutId' => $handOut->getId(),
					'itemId' => $item->getId(),
					'errors' => $this->joinErrors($result),
				],
			);

			return $spent;
		}

		// a step stopped by a budget between two templates is a success without an issue: the position
		// keeps waiting with the part of the kit it has, and a card is owed for a whole kit only
		if (($result->getData()[IssueForRecipient::RESULT_KIT_INCOMPLETE] ?? false) === true)
		{
			return $spent;
		}

		$this->deliverToRecipient($handOut, $item);

		return $spent;
	}

	private function prepareCurrentDocumentSources(HandOut $handOut): void
	{
		if ($handOut->documentIds === [] || array_key_exists($handOut->getId(), $this->sourcesByHandOutId))
		{
			return;
		}

		$this->sourcesByHandOutId[$handOut->getId()] = array_values(array_filter(
			$this->sourceRepository->listByHandOutId($handOut->getId()),
			static fn(\Bitrix\Sign\Item\HandOut\Source $source): bool => $source->isDocumentSnapshot(),
		));
	}

	/**
	 * A position always costs the pass at least one copy. A kit already built in full costs no build at
	 * all (AC-039), but the step still walks the templates of the operation, and a pass charged nothing
	 * for such a position would walk the whole queue in one call.
	 *
	 * @return array{copies: int, seconds: float}
	 */
	private function spentByStep(Main\Result $result): array
	{
		$data = $result->getData();

		return [
			'copies' => max((int)($data[IssueForRecipient::RESULT_COPIES_BUILT] ?? 0), 1),
			'seconds' => (float)($data[IssueForRecipient::RESULT_BUILD_SECONDS] ?? 0),
		];
	}

	/**
	 * What the pass cost. Nothing else measures it: the copies are built by the signing service, the term
	 * of every operation of the queue is counted on the time one of them takes, and that time is visible
	 * from here alone.
	 */
	private function logPass(
		int $served,
		int $copies,
		float $buildSeconds,
		float $seconds,
		bool $outOfTime,
		int $resent,
		int $summaries,
	): void
	{
		if ($served === 0 && $resent === 0 && $summaries === 0)
		{
			return;
		}

		$this->logger->info(
			'sign hand-out queue: pass served positions={positions}, copies={copies}, resent={resent},'
			. ' summaries={summaries}, seconds={seconds}, buildSeconds={buildSeconds}, outOfTime={outOfTime}',
			[
				'positions' => $served,
				'copies' => $copies,
				'resent' => $resent,
				'summaries' => $summaries,
				'seconds' => round($seconds, 3),
				'buildSeconds' => round($buildSeconds, 3),
				'outOfTime' => $outOfTime ? 'Y' : 'N',
			],
		);
	}

	/**
	 * The clock the time budget of a pass is measured by, apart so that a test can move it by hand.
	 */
	protected function passClock(): float
	{
		return microtime(true);
	}

	/**
	 * The card of the recipient follows the step that built their whole kit, and only when the chat was
	 * chosen as the way of delivery at the press of the button. A position that was skipped or failed
	 * has nothing to hand over, so nothing is sent for it.
	 *
	 * The mark of the delivery is written after the card was really sent (AC-061) and is the only thing
	 * the delivery changes in the position: a card that could not be sent leaves the snapshot and the
	 * outcome of the position exactly as the step left them - and is offered again by the sweep of the
	 * next pass, while the issue behind it is inside the window of the repeats.
	 */
	private function deliverToRecipient(HandOut $handOut, HandOutItem $item): void
	{
		if (!$this->canDeliver($item) || $item->delivered || !$this->deliversToChat($handOut))
		{
			return;
		}

		$result = $this->sendCard(fn(): Main\Result => $this->chatMessageService->sendToRecipient($handOut, $item));
		if (!$result->isSuccess())
		{
			$this->logger->warning(
				'sign hand-out queue: the card of a recipient was not sent, handOutId={handOutId},'
				. ' handOutItemId={itemId}, errors={errors}',
				[
					'handOutId' => $handOut->getId(),
					'itemId' => $item->getId(),
					'errors' => $this->joinErrors($result),
				],
			);

			return;
		}

		$item->delivered = true;
		$written = $this->handOutRepository->updateItem($item);
		if ($written->isSuccess())
		{
			return;
		}

		// the mark is what takes the position out of the sweep, so a card that went out without it is
		// offered again on the next pass - the message matters more than a duplicate of it. What the
		// position must not do is pass for a repeat that worked: the state stays what was stored, so the
		// record of the pass counts no card here and the reason for the duplicates is in the journal.
		$item->delivered = false;
		$this->logger->error(
			'sign hand-out queue: the card of a recipient went out but its mark was not written,'
			. ' handOutId={handOutId}, handOutItemId={itemId}, errors={errors}',
			[
				'handOutId' => $handOut->getId(),
				'itemId' => $item->getId(),
				'errors' => $this->joinErrors($written),
			],
		);
	}

	private function canDeliver(HandOutItem $item): bool
	{
		return $item->status === HandOutItemStatus::Issued
			|| ($item->status === HandOutItemStatus::Failed && $item->hasSuccessfulDocumentResult());
	}

	/**
	 * Whether the operation hands its documents over through the chat at all. One that does not owes no
	 * card, so nothing in it is ever undelivered and nothing in it waits for a delivery to be over.
	 */
	private function deliversToChat(HandOut $handOut): bool
	{
		return in_array(DeliveryMethod::Chat, $handOut->deliveryMethods, true);
	}

	/**
	 * An operation is over once nothing waits in it any more and every card it owes has gone out. Whatever
	 * the positions themselves reached does not hold it open: a skipped recipient and a copy that failed to
	 * build are outcomes of the hand-out and not reasons to keep it running.
	 *
	 * A card still owed is a reason, and the only one: while the operation stands in the queue the sweep of
	 * every pass offers that card again, and closing the operation would take the last of those repeats
	 * away. It holds the operation exactly as long as the repeats last - once the window of a position has
	 * run out the card is not offered any more, so waiting for it would only keep the initiator without
	 * their summary.
	 */
	private function closeWhenDrained(HandOut $handOut): void
	{
		if (
			$handOut->status !== HandOutStatus::Queued
			|| $this->handOutRepository->hasUnprocessedItems($handOut->getId())
		)
		{
			return;
		}

		if (
			$this->deliversToChat($handOut)
			&& $this->handOutRepository->hasUndeliveredItems($handOut->getId(), $this->retryWindowStart())
		)
		{
			return;
		}

		if (
			$handOut->archiveStatus !== null
			&& $handOut->archiveStatus !== ArchiveStatus::Ready
			&& $handOut->archiveStatus !== ArchiveStatus::Failed
		)
		{
			return;
		}

		$this->closeOperation($handOut, HandOutStatus::Done);
	}

	/**
	 * Builds the selected archive before the operation is closed. The repository claim is the lock: a
	 * second queue handler either sees a fresh build in progress and leaves, or takes over a stale one.
	 */
	private function prepareArchive(HandOut $handOut): bool
	{
		if ($handOut->archiveStatus === null)
		{
			return true;
		}

		if ($handOut->archiveStatus === ArchiveStatus::Ready || $handOut->archiveStatus === ArchiveStatus::Failed)
		{
			return true;
		}
		if ($handOut->archiveAttemptCount >= self::ARCHIVE_BUILD_ATTEMPT_LIMIT)
		{
			$this->handOutRepository->markArchiveFailed($handOut->getId());
			$handOut->archiveStatus = ArchiveStatus::Failed;

			return true;
		}

		$startedAt = new DateTime();
		$staleBefore = $startedAt->withAddSeconds(-self::ARCHIVE_BUILD_STALE_SECONDS);
		$attemptCount = $handOut->archiveAttemptCount + 1;
		if (!$this->handOutRepository->claimArchiveBuild(
			$handOut->getId(),
			$startedAt,
			$staleBefore,
			$attemptCount,
		))
		{
			return false;
		}

		$handOut->archiveStatus = ArchiveStatus::Building;
		$handOut->archiveStartedAt = $startedAt;
		$handOut->archiveAttemptCount = $attemptCount;
		try
		{
			$result = $this->buildArchive($handOut);
		}
		catch (Throwable $exception)
		{
			$result = (new Main\Result())->addError(new Main\Error($exception->getMessage()));
		}

		if (!$result->isSuccess())
		{
			$this->finishFailedArchiveAttempt($handOut, $result);

			return $handOut->archiveStatus === ArchiveStatus::Failed;
		}

		$fileId = (int)($result->getData()['fileId'] ?? 0);
		try
		{
			$ready = $this->handOutRepository->markArchiveReady($handOut->getId(), $fileId);
		}
		catch (Throwable $exception)
		{
			$ready = (new Main\Result())->addError(new Main\Error($exception->getMessage()));
		}
		if ($fileId < 1 || !$ready->isSuccess())
		{
			if ($fileId > 0)
			{
				$ready->addErrors($this->fileRepository->deleteById($fileId)->getErrors());
			}
			$this->finishFailedArchiveAttempt($handOut, $ready);

			return $handOut->archiveStatus === ArchiveStatus::Failed;
		}

		$handOut->archiveStatus = ArchiveStatus::Ready;
		$handOut->archiveFileId = $fileId;

		return true;
	}

	protected function buildArchive(HandOut $handOut): Main\Result
	{
		return $this->operationArchiveService->build($handOut);
	}

	private function finishFailedArchiveAttempt(HandOut $handOut, Main\Result $result): void
	{
		$expired = $handOut->expiresAt->getTimestamp() <= (new DateTime())->getTimestamp();
		$permanent = $this->isPermanentArchiveFailure($result);
		$attemptsExhausted = $handOut->archiveAttemptCount >= self::ARCHIVE_BUILD_ATTEMPT_LIMIT;
		$failed = $expired || $permanent || $attemptsExhausted;
		$transition = $failed
			? $this->handOutRepository->markArchiveFailed($handOut->getId())
			: $this->handOutRepository->releaseArchiveBuild($handOut->getId())
		;
		$handOut->archiveStatus = $failed ? ArchiveStatus::Failed : ArchiveStatus::Pending;
		$handOut->archiveStartedAt = null;

		$this->logger->warning(
			'sign hand-out queue: the operation archive was not built, handOutId={handOutId}, errors={errors}',
			[
				'handOutId' => $handOut->getId(),
				'errors' => $this->joinErrors($result),
				'transitionErrors' => $this->joinErrors($transition),
			],
		);
		// errors may carry the raw text of any Throwable, so the error record goes without them
		if ($failed)
		{
			$this->logger->error(
				'sign hand-out queue: the operation archive failed finally, handOutId={handOutId}',
				['handOutId' => $handOut->getId()],
			);
		}
	}

	private function isPermanentArchiveFailure(Main\Result $result): bool
	{
		$permanentCodes = [
			OperationArchiveService::ERROR_CODE_NO_SNAPSHOTS,
			OperationArchiveService::ERROR_CODE_FILE_NOT_FOUND,
			OperationArchiveService::ERROR_CODE_FILE_LIMIT_EXCEEDED,
			OperationArchiveService::ERROR_CODE_SIZE_LIMIT_EXCEEDED,
			OperationArchiveService::ERROR_CODE_ZIP_NOT_AVAILABLE,
		];
		foreach ($result->getErrors() as $error)
		{
			if (in_array($error->getCode(), $permanentCodes, true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The end of an operation, wherever it came from: the queue reaching the last position or the term
	 * running out. An operation leaves the state it waits in exactly once and the summary follows that,
	 * which is what keeps it a single card per operation (AC-066); a summary the messenger refused is
	 * offered again by the sweep of a later pass and not by a second closing.
	 *
	 * The moment of the closing is written together with the state: it is the only thing that bounds
	 * those repeats, and an operation closed without one would owe a summary nobody offers again.
	 */
	private function closeOperation(HandOut $handOut, HandOutStatus $status): void
	{
		$closedAt = new DateTime();
		$closed = $this->handOutRepository->close($handOut->getId(), $status, $closedAt);
		if (!$closed->isSuccess())
		{
			$this->logger->error(
				'sign hand-out queue: the closing of an operation was not written,'
				. ' handOutId={handOutId}, errors={errors}',
				['handOutId' => $handOut->getId(), 'errors' => $this->joinErrors($closed)],
			);

			return;
		}
		$handOut->status = $status;
		$handOut->closedAt = $closedAt;

		$this->sendSummary($handOut);
		if ((int)$handOut->wizardOperationId > 0)
		{
			// Only the finished branch is resumed under the queue lock, never signing or the queue itself.
			try
			{
				$continued = ($this->queueWakeupService ?? new QueueWakeupService())
					->continueAfterHandOutCompleted($handOut)
				;
			}
			catch (Throwable $exception)
			{
				$continued = (new Main\Result())->addError(new Main\Error($exception->getMessage()));
			}
			if (!$continued->isSuccess())
			{
				$this->logger->warning(
					'sign hand-out queue: the wizard was not continued after closing,'
					. ' handOutId={handOutId}, errors={errors}',
					['handOutId' => $handOut->getId(), 'errors' => $this->joinErrors($continued)],
				);
				// errors may carry the raw text of any Throwable, so the error record goes without them
				$this->logger->error(
					'sign hand-out queue: the wizard was not continued after closing, handOutId={handOutId}',
					['handOutId' => $handOut->getId()],
				);
			}
		}
	}

	/**
	 * What the initiator is owed for the whole operation, and the mark that stops it from being offered
	 * again. The mark is written after the card really went out, the way the mark of a position follows
	 * theirs: a summary the messenger did not take leaves the operation owing one, and the sweep offers
	 * it again while the closing is inside the window of the repeats.
	 *
	 * A mark the storage refused leaves the operation in the sweep, and the initiator may get their
	 * summary twice - the report of a hand-out matters more than a duplicate of it, and the record of
	 * the pass counts no summary here so the reason for the duplicate is in the journal.
	 *
	 * @return bool whether the summary went out and was marked as such
	 */
	private function sendSummary(HandOut $handOut): bool
	{
		$result = $this->sendCard(fn(): Main\Result => $this->chatMessageService->sendToInitiator($handOut));
		if (!$result->isSuccess())
		{
			$this->logger->warning(
				'sign hand-out queue: the summary of an operation was not sent,'
				. ' handOutId={handOutId}, errors={errors}',
				[
					'handOutId' => $handOut->getId(),
					'errors' => $this->joinErrors($result),
				],
			);

			return false;
		}

		$written = $this->handOutRepository->markSummaryDelivered($handOut->getId());
		if (!$written->isSuccess())
		{
			$this->logger->error(
				'sign hand-out queue: the summary of an operation went out but its mark was not written,'
				. ' handOutId={handOutId}, errors={errors}',
				[
					'handOutId' => $handOut->getId(),
					'errors' => $this->joinErrors($written),
				],
			);

			return false;
		}

		$handOut->summaryDelivered = true;

		return true;
	}

	/**
	 * A hand-out is not rolled back because a chat could not take a card, so a throw of the messenger is
	 * turned into an unsuccessful result here and goes no further.
	 *
	 * @param callable(): Main\Result $send
	 */
	private function sendCard(callable $send): Main\Result
	{
		try
		{
			return $send();
		}
		catch (Throwable $exception)
		{
			return (new Main\Result())->addError(new Main\Error($exception->getMessage()));
		}
	}

	private function joinErrors(Main\Result $result): string
	{
		return implode(
			'; ',
			array_map(static fn(Main\Error $error): string => $error->getMessage(), $result->getErrors()),
		);
	}

	/**
	 * A position closed by the queue itself and not by the step of the recipient: the reason is the one
	 * of the operation, and the details tell which of the two ends of the operation the position met.
	 */
	private function failItem(HandOutItem $item, string $details): void
	{
		$item->status = HandOutItemStatus::Failed;
		$item->failureReason = FailureReason::Expired;
		$item->failureDetails = mb_substr($details, 0, self::FAILURE_DETAILS_LIMIT);
		$this->handOutRepository->updateItem($item);
	}
}
