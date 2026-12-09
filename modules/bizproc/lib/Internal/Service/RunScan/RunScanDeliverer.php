<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan;

use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkKey;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanMarkRepository;
use Bitrix\Bizproc\Internal\Repository\RunScan\RunScanRefusalRepository;
use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanCandidate;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchEntry;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchResult;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchStatus;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlTarget;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\Type\DateTime;

/**
 * Delivers one firing of a scanner node: the mark of the episode and the start of the handler are committed in
 * one transaction, so a firing is either delivered and marked or neither.
 *
 * The attempt is counted before the transaction ({@see RunScanMarkRepository::startAttempt()}): a failed start
 * or a broken hit rolls the firing back and the next pass repeats it, until the last attempt closes the episode
 * with «ошибка» and one record in the log.
 *
 * The firing is dispatched by the base to the addressed node only, inside the transaction of the deliverer: the base
 * opens none of its own, so the start of the handler and the mark of the episode share it.
 */
final class RunScanDeliverer
{
	/** The code the closing of an episode after its last attempt is logged and answered with. */
	public const DELIVERY_FAILED_CODE = 'delivery_failed';
	/** The code of a delivery the base broke off with a throwable. */
	public const BROKEN_CODE = 'delivery_broken';
	/** The run of a firing is gone: nothing to start, the next pass does not select it again. */
	public const RUN_NOT_FOUND_CODE = 'run_not_found';
	private const EXCLUDED_CODE = 'excluded';

	private readonly RunScanMarkRepository $marks;
	private readonly RunScanRefusalRepository $refusals;
	private readonly RunScanSettings $settings;
	private readonly Connection $connection;

	public function __construct(
		private readonly ProcessControlEventService $service,
		?RunScanMarkRepository $marks = null,
		?RunScanRefusalRepository $refusals = null,
		?RunScanSettings $settings = null,
		?Connection $connection = null,
	)
	{
		$this->settings = $settings ?? new RunScanSettings();
		$this->marks = $marks ?? new RunScanMarkRepository($this->settings);
		$this->refusals = $refusals ?? new RunScanRefusalRepository();
		$this->connection = $connection ?? Application::getConnection();
	}

	/**
	 * Never throws what the base or the commit of the firing throws: a broken delivery is a failed attempt.
	 *
	 * @param array $payload the own fields of the node the handler receives
	 * @return RunScanDeliveryOutcome the outcome of the dispatch, or: CLOSED - the episode is closed or taken by
	 * another pass; FAILED with DELIVERY_FAILED_CODE - the last attempt has just closed the episode with «ошибка»
	 */
	public function deliver(
		RunScanMarkKey $key,
		RunScanCandidate $candidate,
		ProcessControlSubscription $subscription,
		array $payload,
		DateTime $occurredAt,
	): RunScanDeliveryOutcome
	{
		$attempt = $this->marks->startAttempt($key, $candidate->referenceAt, $occurredAt);
		if ($attempt === RunScanMarkRepository::ATTEMPT_CLOSED)
		{
			return RunScanDeliveryOutcome::closed();
		}
		if ($attempt === RunScanMarkRepository::ATTEMPT_EXHAUSTED)
		{
			// the last attempt broke off the hit before it was counted as failed
			return $this->closeAsFailed($subscription, $candidate);
		}

		$outcome = $this->deliverInTransaction($key, $attempt, $candidate, $subscription, $payload, $occurredAt);

		if ($outcome->isStarted() || $outcome->status === RunScanDeliveryOutcome::CLOSED)
		{
			return $outcome;
		}

		if ($outcome->isRetryable())
		{
			if ($attempt >= $this->settings->getDeliveryAttempts() && $this->marks->markFailed($key, $attempt))
			{
				return $this->closeAsFailed($subscription, $candidate);
			}

			return $outcome;
		}

		$this->marks->dropAttempt($key, $attempt);

		if ($outcome->status === RunScanDeliveryOutcome::EXCLUDED)
		{
			$this->marks->markExcluded($candidate->workflowId, $outcome->code ?? self::EXCLUDED_CODE);
		}
		elseif ($outcome->status === RunScanDeliveryOutcome::REFUSED)
		{
			// the base has logged the refusal itself: the pair only opens its period
			$this->refusals->add(
				$key->subscriptionId,
				$this->getRefusedSourceTemplateId($subscription, $candidate, $outcome),
				$outcome->code ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED,
				$occurredAt,
			);
		}

		return $outcome;
	}

	private function deliverInTransaction(
		RunScanMarkKey $key,
		int $attempt,
		RunScanCandidate $candidate,
		ProcessControlSubscription $subscription,
		array $payload,
		DateTime $occurredAt,
	): RunScanDeliveryOutcome
	{
		$this->connection->startTransaction();

		try
		{
			if (!$this->marks->confirmDelivered($key, $attempt))
			{
				$this->rollback();

				return RunScanDeliveryOutcome::closed();
			}

			$outcome = $this->dispatch($candidate, $subscription, $payload, $occurredAt);
		}
		catch (\Throwable $exception)
		{
			$this->rollback();
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return RunScanDeliveryOutcome::failed(self::BROKEN_CODE);
		}

		if (!$outcome->isStarted())
		{
			$this->rollback();

			return $outcome;
		}

		try
		{
			$this->connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			// the commit has closed its level of the transaction before it failed, and the database does not keep
			// a transaction whose COMMIT failed: nothing is left to roll back, the attempt stays counted
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return RunScanDeliveryOutcome::failed(self::BROKEN_CODE);
		}

		return $outcome;
	}

	private function dispatch(
		RunScanCandidate $candidate,
		ProcessControlSubscription $subscription,
		array $payload,
		DateTime $occurredAt,
	): RunScanDeliveryOutcome
	{
		$run = $this->readRun($candidate, $occurredAt);
		if ($run === null)
		{
			return RunScanDeliveryOutcome::notStarted(self::RUN_NOT_FOUND_CODE);
		}

		$result = $this->service->dispatch(new ProcessControlEvent(
			$subscription->kind,
			$candidate->sourceTemplateId,
			$run,
			payload: $payload,
			occurredAt: $occurredAt,
			target: new ProcessControlTarget($subscription->handlerTemplateId, $subscription->triggerName),
		));

		return $this->toOutcome($result, $subscription);
	}

	/**
	 * The run as the scanner has already checked it: a run guarded against loops never reaches a delivery, its
	 * pass has excluded it by the marker of the base.
	 */
	private function readRun(RunScanCandidate $candidate, DateTime $occurredAt): ?WorkflowRunSnapshot
	{
		$row = WorkflowInstanceTable::query()
			->setSelect([
				'ID',
				'MODULE_ID',
				'ENTITY',
				'DOCUMENT_ID',
				'WORKFLOW_TEMPLATE_ID',
				'STARTED_BY',
				'STARTED_EVENT_TYPE',
				'STATUS',
				'TEMPLATE_DOCUMENT_TYPE' => 'TEMPLATE.DOCUMENT_TYPE',
			])
			->where('ID', $candidate->workflowId)
			->setLimit(1)
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		$moduleId = (string)$row['MODULE_ID'];
		$entity = (string)$row['ENTITY'];
		$startedBy = (int)$row['STARTED_BY'];
		$templateId = (int)$row['WORKFLOW_TEMPLATE_ID'];

		return new WorkflowRunSnapshot(
			(string)$row['ID'],
			$templateId > 0 ? $templateId : $candidate->sourceTemplateId,
			(int)$row['STATUS'],
			[$moduleId, $entity, (string)$row['DOCUMENT_ID']],
			[$moduleId, $entity, (string)($row['TEMPLATE_DOCUMENT_TYPE'] ?? '')],
			$startedBy > 0 ? $startedBy : null,
			$occurredAt,
			(int)$row['STARTED_EVENT_TYPE'] === \CBPDocumentEventType::Debug,
			false,
			null,
		);
	}

	private function toOutcome(
		ProcessControlDispatchResult $result,
		ProcessControlSubscription $subscription,
	): RunScanDeliveryOutcome
	{
		$skipReason = $result->getSkipReason();
		if ($skipReason === ProcessControlDispatchResult::SKIP_FLAG_OFF)
		{
			return RunScanDeliveryOutcome::skipFlagOff();
		}
		if ($skipReason !== null)
		{
			return RunScanDeliveryOutcome::skipNoSubscribers();
		}

		$entry = $this->findEntry($result, $subscription);
		if ($entry === null)
		{
			return RunScanDeliveryOutcome::notStarted();
		}

		return match ($entry->status)
		{
			ProcessControlDispatchStatus::Started => RunScanDeliveryOutcome::started(),
			ProcessControlDispatchStatus::NotStarted => RunScanDeliveryOutcome::notStarted(),
			ProcessControlDispatchStatus::Excluded => RunScanDeliveryOutcome::excluded(
				ProcessControlTrigger::EXCLUSION_DEBUG,
			),
			ProcessControlDispatchStatus::Refused => RunScanDeliveryOutcome::refused(
				$entry->refusal ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED,
			),
			ProcessControlDispatchStatus::Failed => RunScanDeliveryOutcome::failed(),
		};
	}

	/**
	 * An addressed event has one entry, of the addressed node.
	 */
	private function findEntry(
		ProcessControlDispatchResult $result,
		ProcessControlSubscription $subscription,
	): ?ProcessControlDispatchEntry
	{
		foreach ($result->getEntries() as $entry)
		{
			$isAddressed =
				$entry->handlerTemplateId === $subscription->handlerTemplateId
				&& ($entry->triggerName === null || $entry->triggerName === $subscription->triggerName)
			;
			if ($isAddressed)
			{
				return $entry;
			}
		}

		return null;
	}

	private function closeAsFailed(
		ProcessControlSubscription $subscription,
		RunScanCandidate $candidate,
	): RunScanDeliveryOutcome
	{
		$this->service->logRefusal(self::DELIVERY_FAILED_CODE, [
			'handlerTemplateId' => $subscription->handlerTemplateId,
			'triggerName' => $subscription->triggerName,
			'sourceWorkflowId' => $candidate->workflowId,
			'sourceTemplateId' => $candidate->sourceTemplateId > 0 ? $candidate->sourceTemplateId : null,
			'kind' => $subscription->kind->value,
		]);

		return RunScanDeliveryOutcome::failed(self::DELIVERY_FAILED_CODE);
	}

	/**
	 * A denied source is a refusal of the pair; any other code, and a denial in the scope "any template", refuse
	 * the whole subscription - the way the access check of the base answers them.
	 */
	private function getRefusedSourceTemplateId(
		ProcessControlSubscription $subscription,
		RunScanCandidate $candidate,
		RunScanDeliveryOutcome $outcome,
	): int
	{
		$code = $outcome->code ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED;
		$isSourceDenied = $code === ProcessControlTrigger::REFUSAL_ACCESS_DENIED && !$subscription->isAnyScope;

		return $isSourceDenied ? $candidate->sourceTemplateId : RunScanRefusalRepository::WHOLE_SUBSCRIPTION;
	}

	private function rollback(): void
	{
		// a rollback of a nested transaction takes the rows back to its savepoint and throws afterwards
		try
		{
			$this->connection->rollbackTransaction();
		}
		catch (TransactionException)
		{
		}
	}
}
