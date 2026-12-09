<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Entity\Workflow\TestRunContext;

/**
 * The handlers of an event of a task ({@see SafetyPolicy::TASK_EVENTS}). The task of a test run reaches the
 * allowed ones alone: a handler registered after the run has started was never checked by its plan.
 */
final class TaskEventHandlers
{
	/** @param string|\Closure(): string $workflowId a closure is called only when there is something to drop */
	public static function ofWorkflow(string $event, string|\Closure $workflowId): array
	{
		return self::filter(
			$event,
			static fn(): bool => self::isTestRunWorkflow(is_string($workflowId) ? $workflowId : $workflowId()),
		);
	}

	public static function ofActivity(string $event, \CBPActivity $activity): array
	{
		return self::filter($event, static fn(): bool => self::followsPlan($activity->getTestRunContext()));
	}

	/** @param \Closure(): bool $isTestRun */
	private static function filter(string $event, \Closure $isTestRun): array
	{
		$handlers = GetModuleEvents('bizproc', $event, true);
		$policy = new SafetyPolicy();
		$allowed = array_values(array_filter(
			$handlers,
			static fn(mixed $handler): bool => $policy->isAllowedTaskHandler($event, $handler),
		));

		return count($allowed) === count($handlers) || !$isTestRun() ? $handlers : $allowed;
	}

	private static function isTestRunWorkflow(string $workflowId): bool
	{
		$runtime = \CBPRuntime::getRuntime();
		if ($runtime->hasWorkflow($workflowId))
		{
			return self::followsPlan($runtime->getWorkflow($workflowId)->getRootActivity()->getTestRunContext());
		}

		$sessions = $workflowId === '' ? [] : Container::getDebugSessionRepository()?->getByWorkflowId($workflowId);
		foreach ($sessions ?? [] as $session)
		{
			if ($session->usesTestRunSideEffectsPolicy())
			{
				return true;
			}
		}

		return false;
	}

	private static function followsPlan(?TestRunContext $context): bool
	{
		return $context !== null && !$context->isLegacy();
	}
}
