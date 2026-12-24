<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;

/**
 * Whether a journal record of the node progress of a run is kept regardless of the log settings: the diagnostics
 * of a run on the scheme reads the completion, skip and error records of a run in its own debug session. Every
 * other run, a test run of the designer included, stays under the log settings of the portal
 * ({@see \CBPTrackingService::canWrite()}).
 *
 * Lives on the write path of the engine: the answer is taken from the debug session current in the runtime,
 * which {@see \CBPWorkflow} restores for the run it goes on with, and never from the database.
 */
final class DiagnosticTrackingPolicy
{
	public const OPTION = 'log_nodes_progress';

	/** Kept past `log_skip_types`. */
	public const TYPES_PAST_SKIP = [
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::SkipActivity,
	];

	/** Kept past the switched off journal of the template ({@see \Bitrix\Bizproc\Service\RestrictedTracking}). */
	public const TYPES_PAST_RESTRICTION = [
		\CBPTrackingType::CloseActivity,
		\CBPTrackingType::SkipActivity,
		\CBPTrackingType::FaultActivity,
		\CBPTrackingType::Error,
	];

	private const MODULE_ID = 'bizproc';

	public function allows(int $type, string $workflowId, ?\CBPRuntime $runtime): bool
	{
		return in_array($type, self::TYPES_PAST_SKIP, true) && $this->isRunInOwnDebugSession($workflowId, $runtime);
	}

	public function allowsPastRestriction(int $type, string $workflowId, ?\CBPRuntime $runtime): bool
	{
		return
			in_array($type, self::TYPES_PAST_RESTRICTION, true)
			&& $this->isRunInOwnDebugSession($workflowId, $runtime)
		;
	}

	private function isRunInOwnDebugSession(string $workflowId, ?\CBPRuntime $runtime): bool
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			return false;
		}

		$session = $runtime?->getDebugSessionService()?->findDebugSession();
		if ($session === null || $session->isTestRun() || $session->getWorkflowId() !== $workflowId)
		{
			return false;
		}

		return
			Feature::isEnabled(ProcessDebuggerFlag::class)
			&& Option::get(self::MODULE_ID, self::OPTION, 'Y') !== 'N'
		;
	}
}
