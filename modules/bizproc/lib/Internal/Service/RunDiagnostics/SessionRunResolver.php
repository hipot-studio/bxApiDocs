<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Public\Provider\DebugSessionProvider;
use Bitrix\Bizproc\Public\Service\Debugger\DebugSessionAccessService;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;

/**
 * The run of a debug session of the user, when both the session and the run may be read: the session by the rule
 * the panel «Отладка» reads its trace with, the run by the rule of the journal of a run ({@see RunStateReader}).
 * A test run of the designer draws the states of its nodes by itself and is not resolved.
 */
final class SessionRunResolver
{
	public function __construct(
		private readonly DebugSessionProvider $sessionProvider = new DebugSessionProvider(),
		private readonly RunStateReader $runStateReader = new RunStateReader(),
		private readonly TemplateAccessService $templateAccessService = new TemplateAccessService(),
		private readonly DebugSessionAccessService $sessionAccessService = new DebugSessionAccessService(),
	)
	{
	}

	/**
	 * Repeats the rule of {@see \Bitrix\Bizproc\Infrastructure\Controller\DebugTrace::canAccess()} and
	 * {@see \Bitrix\Bizproc\Infrastructure\Controller\DebugTrace::canReadSources()}: change them together.
	 *
	 * @return array{sessionId: int, workflowId: string, isEnded: bool, run: array}|null null - no such session, it
	 *     is not of the user or of the template, it is a test run, it has no run, or the user may not read it
	 */
	public function resolve(int $templateId, int $debugSessionId, int $userId): ?array
	{
		if ($templateId <= 0 || $debugSessionId <= 0 || $userId <= 0)
		{
			return null;
		}

		$session = $this->sessionProvider->getById($debugSessionId, false);
		if (
			$session === null
			|| $session->getUserId() !== $userId
			|| $session->isTestRun()
			|| $session->getTemplateId() !== $templateId
		)
		{
			return null;
		}

		$workflowId = (string)$session->getWorkflowId();
		if ($workflowId === '' || !$this->canRead($session, $templateId, $userId))
		{
			return null;
		}

		$run = $this->runStateReader->readRun($templateId, $workflowId, $userId);
		if ($run === null)
		{
			return null;
		}

		return [
			'sessionId' => (int)$session->getId(),
			'workflowId' => $workflowId,
			'isEnded' => $session->isEnded(),
			'run' => $run,
		];
	}

	private function canRead(DebugSession $session, int $templateId, int $userId): bool
	{
		if ((new \CBPWorkflowTemplateUser($userId))->isAdmin())
		{
			return true;
		}

		return
			$this->templateAccessService->canPublish($templateId, $userId)
			&& $this->sessionAccessService->canReadSession($session, $userId)
		;
	}
}
