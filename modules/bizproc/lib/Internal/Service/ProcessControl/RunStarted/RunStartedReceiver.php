<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted;

use Bitrix\Bizproc\Internal\Model\ProcessControl\ProcessControlRunStartedDoneTable;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessStartedTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchEntry;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlDispatchResult;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Internals\Exception\Receiver\UnprocessableMessageException;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Hands the event «создан запуск» of a source run to the foundation of the process control nodes: one dispatch per
 * message, whatever the number of the subscribers. The message is taken once - a failure of the dispatch is logged
 * and the message is not given back to the queue, so no handler is started twice for one start of a source.
 *
 * The queue may still deliver a message again: when its acknowledgement fails, or when a worker dies holding it.
 * So the run of the source is marked as dispatched before the dispatch, and a message of a marked run is taken
 * without a dispatch. A run is handed to its handlers at most once: a failure in the middle of a dispatch leaves
 * the rest of the handlers not started rather than starts the first ones twice.
 *
 * The marks are cleaned up after a while, and the queue sets no upper bound on a delivery again. So a message of
 * a run started longer ago than the marks are surely kept for is taken without a dispatch: its mark may be gone.
 */
class RunStartedReceiver extends AbstractReceiver
{
	/**
	 * Days after the start of a source run its message is still dispatched. Narrower than the days a mark is kept
	 * for, so a message coming after its mark is cleaned up is always older than this.
	 */
	public const DISPATCH_HORIZON_DAYS = 6;

	private static ?LoggerInterface $logger = null;
	private static mixed $loggerConfiguration = null;

	/**
	 * @param RunStartedMessage $message
	 * @throws UnprocessableMessageException
	 */
	protected function process(MessageInterface $message): void
	{
		if (!($message instanceof RunStartedMessage))
		{
			throw new UnprocessableMessageException($message);
		}

		if (self::isBeyondHorizon($message))
		{
			self::logBeyondHorizon($message);

			return;
		}

		try
		{
			if (!self::markDispatched($message->workflowId))
			{
				return;
			}
		}
		catch (\Throwable $exception)
		{
			RunStartedCapture::logFailure('mark', $message->workflowId, $exception);

			return;
		}

		try
		{
			$result = $this->dispatch($message);
		}
		catch (\Throwable $exception)
		{
			RunStartedCapture::logFailure('dispatch', $message->workflowId, $exception);

			return;
		}

		if ($result->hasFailures() || $result->hasNotStartedWithErrors())
		{
			self::logIncomplete($message, $result);
		}
	}

	private static function isBeyondHorizon(RunStartedMessage $message): bool
	{
		return $message->startedAt < time() - self::DISPATCH_HORIZON_DAYS * 86400;
	}

	private static function logBeyondHorizon(RunStartedMessage $message): void
	{
		try
		{
			self::getChannelLogger()?->warning(
				'Process control event {kind} of run {sourceWorkflowId} is past the dispatch horizon, not dispatched',
				[
					'kind' => ProcessControlEventKind::RunStarted->value,
					'sourceWorkflowId' => $message->workflowId,
					'sourceTemplateId' => $message->templateId,
					'startedAt' => $message->startedAt,
				],
			);
		}
		catch (\Throwable)
		{
			// the log is best effort: the message is consumed whatever happens to it
		}
	}

	/**
	 * @return bool false when the run is already marked: the message was delivered again
	 */
	private static function markDispatched(string $workflowId): bool
	{
		ProcessControlRunStartedDoneTable::addInsertIgnore([
			'WORKFLOW_ID' => $workflowId,
			'CREATED_AT' => new DateTime(),
		]);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	private function dispatch(RunStartedMessage $message): ProcessControlDispatchResult
	{
		$run = $message->toSnapshot();

		return (new ProcessControlEventService())->dispatch(
			new ProcessControlEvent(
				kind: ProcessControlEventKind::RunStarted,
				sourceTemplateId: $message->templateId,
				run: $run,
				payload: [
					ProcessStartedTrigger::PAYLOAD_RUN_START_TYPE => $message->runStartType,
					ProcessStartedTrigger::PAYLOAD_PARENT_WORKFLOW_ID => $message->parentWorkflowId,
				],
				occurredAt: $run->occurredAt,
			),
		);
	}

	private static function logIncomplete(RunStartedMessage $message, ProcessControlDispatchResult $result): void
	{
		$startedWorkflowIds = array_merge(
			...array_map(
				static fn(ProcessControlDispatchEntry $entry): array => $entry->workflowIds,
				$result->getEntries(),
			),
		);

		try
		{
			self::getChannelLogger()?->warning(
				'Process control event {kind} of run {sourceWorkflowId} did not start every handler',
				[
					'kind' => ProcessControlEventKind::RunStarted->value,
					'sourceWorkflowId' => $message->workflowId,
					'sourceTemplateId' => $message->templateId,
					'startedWorkflowIds' => $startedWorkflowIds,
					'hasFailures' => $result->hasFailures(),
					'hasNotStartedWithErrors' => $result->hasNotStartedWithErrors(),
				],
			);
		}
		catch (\Throwable)
		{
			// the log is best effort: the message is consumed whatever happens to it
		}
	}

	private static function getChannelLogger(): ?LoggerInterface
	{
		$configuration = Configuration::getValue('loggers')[ProcessControlTrigger::LOG_CHANNEL] ?? null;
		if (self::$logger === null || $configuration !== self::$loggerConfiguration)
		{
			self::$loggerConfiguration = $configuration;
			self::$logger = (new LoggerFactory())->createById(
				ProcessControlTrigger::LOG_CHANNEL,
				[],
				isCheckEnabledFromRegistry: false,
			);
		}

		return self::$logger;
	}
}
