<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowRun;

use Bitrix\Bizproc\Internal\Service\ProcessControl\ProcessControlDispatcher;
use Bitrix\Bizproc\Internal\Service\ProcessControl\ProcessControlTriggerCatalog;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunFault;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunOutcome;
use Bitrix\Bizproc\Public\Entity\WorkflowRun\WorkflowRunSnapshot;
use Bitrix\Bizproc\Public\Event\Workflow\WorkflowRunFaultedEvent;
use Bitrix\Bizproc\Public\Event\Workflow\WorkflowRunFinishedEvent;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Event;

/**
 * Tells the subscribers of the core and the process control nodes about the first error and the end of a run,
 * synchronously. Whatever a subscriber or the foundation throws is logged and never reaches the run.
 */
class RunLifecycleNotifier
{
	/**
	 * @param array<string, ProcessControlEventKind> $triggers the catalog of the nodes, the module one by default
	 */
	public function __construct(
		private readonly array $triggers = ProcessControlTriggerCatalog::TRIGGERS,
	)
	{
	}

	/**
	 * @param WorkflowRunSnapshot $run taken before the save of the run pulled the raw properties of its root
	 */
	public function notifyFaulted(WorkflowRunFault $fault, WorkflowRunSnapshot $run): void
	{
		$this->send(new WorkflowRunFaultedEvent($run, $fault));
		$this->dispatch(
			ProcessControlEventKind::RunFaulted,
			$run,
			[ProcessControlTrigger::PAYLOAD_FAULT => $fault->toArray()],
		);
	}

	public function notifyFinished(WorkflowRunOutcome $outcome): void
	{
		$this->send(new WorkflowRunFinishedEvent($outcome));
		$this->dispatch(
			ProcessControlEventKind::RunFinished,
			$outcome->run,
			[ProcessControlTrigger::PAYLOAD_OUTCOME => $outcome->toArray()],
		);
	}

	private function send(Event $event): void
	{
		try
		{
			$event->send();
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}
	}

	private function dispatch(ProcessControlEventKind $kind, WorkflowRunSnapshot $run, array $payload): void
	{
		if (!in_array($kind, $this->triggers, true))
		{
			return;
		}

		try
		{
			ServiceLocator::getInstance()->get(ProcessControlDispatcher::class)->dispatch(
				new ProcessControlEvent(
					kind: $kind,
					sourceTemplateId: $run->templateId,
					run: $run,
					payload: $payload,
					occurredAt: $run->occurredAt,
				),
			);
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}
	}

	private static function log(\Throwable $exception): void
	{
		try
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(
				$exception,
				ExceptionHandlerLog::CAUGHT_EXCEPTION,
			);
		}
		catch (\Throwable)
		{
			// the log is best effort: the run goes on whatever happens to it
		}
	}
}
