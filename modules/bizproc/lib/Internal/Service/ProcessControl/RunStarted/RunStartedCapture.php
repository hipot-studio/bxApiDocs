<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl\RunStarted;

use Bitrix\Bizproc\Internal\Service\WorkflowRun\RunStartTypeResolver;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Feature\Node\ProcessControlNodesFlag;
use Bitrix\Bizproc\Public\Service\ProcessControl\ProcessControlEventService;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

/**
 * Takes the event «создан запуск» of a run the runtime has just created, from memory only: with the subscribers
 * of the foundation in its cache no query is sent, whatever the number of the subscribers.
 *
 * The run is dropped silently, by the cheapest check first: a root outside the new designer, a debug or a test run,
 * the rollout flag off, a template no node «Процесс запущен» watches, a run under the marker against loops.
 * Whatever goes wrong is logged and never reaches the start of the run.
 */
class RunStartedCapture
{
	public const QUEUE = 'process_control_run_started_queue';

	private static ?LoggerInterface $logger = null;
	private static mixed $loggerConfiguration = null;

	/**
	 * @param ?ProcessControlEventService $eventService null - the service of the foundation, built only for a run
	 *     that passed the checks in memory
	 */
	public function __construct(
		private ?ProcessControlEventService $eventService = null,
		private readonly RunStartTypeResolver $startTypeResolver = new RunStartTypeResolver(),
	)
	{
	}

	/**
	 * @param \CBPWorkflow $workflow initialized and added, not started yet: the raw properties of the root are read
	 * @param array $workflowParameters the parameters the run was created with
	 * @param ?array $parentWorkflow the parent of the run as {@see \CBPRuntime::createWorkflow()} takes it
	 * @param DateTime $startedAt the moment the state of the run is written with
	 * @return ?RunStartedMessage null - nobody hears the start of this run
	 */
	public function capture(
		\CBPWorkflow $workflow,
		array $workflowParameters,
		?array $parentWorkflow,
		DateTime $startedAt,
	): ?RunStartedMessage
	{
		try
		{
			return $this->tryCapture($workflow, $workflowParameters, $parentWorkflow, $startedAt);
		}
		catch (\Throwable $exception)
		{
			self::logFailure('capture', (string)$workflow->getInstanceId(), $exception);
		}

		return null;
	}

	/**
	 * Writes a failure of the event «создан запуск» to the channel of the process control nodes; the log itself
	 * never throws. Only the class and the message of the exception are written: its trace may carry the arguments
	 * of the calls.
	 *
	 * @param string $stage capture, send or dispatch
	 */
	public static function logFailure(string $stage, ?string $workflowId, \Throwable $exception): void
	{
		try
		{
			self::getLogger()?->error(
				'Process control event {kind} of run {sourceWorkflowId} failed at {stage}: {exceptionClass}: {message}',
				[
					'kind' => ProcessControlEventKind::RunStarted->value,
					'stage' => $stage,
					'sourceWorkflowId' => $workflowId,
					'exceptionClass' => $exception::class,
					'message' => $exception->getMessage(),
				],
			);
		}
		catch (\Throwable)
		{
			// the log is best effort: the run goes on whatever happens to it
		}
	}

	private function tryCapture(
		\CBPWorkflow $workflow,
		array $workflowParameters,
		?array $parentWorkflow,
		DateTime $startedAt,
	): ?RunStartedMessage
	{
		$root = $workflow->getRootActivity();
		if ($root->getType() !== NodesToTemplate::ROOT_NODE_TYPE)
		{
			return null;
		}

		if (
			$root->getDocumentEventType() === \CBPDocumentEventType::Debug
			|| $root->getTestRunContext() !== null
		)
		{
			return null;
		}

		if (!Feature::isEnabled(ProcessControlNodesFlag::class))
		{
			return null;
		}

		$templateId = $workflow->getTemplateId();
		$eventService = $this->getEventService();
		$subscribedTemplateIds = $eventService->getSubscribedSourceTemplateIds(ProcessControlEventKind::RunStarted);
		if ($subscribedTemplateIds !== null && !in_array($templateId, $subscribedTemplateIds, true))
		{
			return null;
		}

		if ($eventService->isRootLoopGuarded($root))
		{
			return null;
		}

		return new RunStartedMessage(
			workflowId: (string)$workflow->getInstanceId(),
			templateId: $templateId,
			status: \CBPWorkflowStatus::Created,
			documentId: (array)$workflow->getDocumentId(),
			documentType: (array)$workflow->getDocumentType(),
			startedBy: $workflow->getStartedBy(),
			startedAt: $startedAt->getTimestamp(),
			runStartType: $this->startTypeResolver->resolve($workflowParameters, $parentWorkflow)->value,
			parentWorkflowId: $this->startTypeResolver->resolveParentWorkflowId($parentWorkflow),
		);
	}

	private function getEventService(): ProcessControlEventService
	{
		return $this->eventService ??= new ProcessControlEventService();
	}

	private static function getLogger(): ?LoggerInterface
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
