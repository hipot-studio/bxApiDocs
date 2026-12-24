<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugTraceCollection;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Exception\Debugger\DebuggerException;
use Bitrix\Bizproc\Internal\Exception\ErrorBuilder;
use Bitrix\Bizproc\Internal\Service\Debugger\DebugSessionService;
use Bitrix\Bizproc\Public\Feature\Debugger\ProcessDebuggerFlag;
use Bitrix\Bizproc\Public\Provider\DebugSessionProvider;
use Bitrix\Bizproc\Public\Provider\DebugTraceProvider;
use Bitrix\Bizproc\Public\Provider\TestRunNodeSnapshotProvider;
use Bitrix\Bizproc\Public\Service\Debugger\DebugSessionAccessService;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Provider\Params\Pager;
use CBPWorkflowTemplateUser;
use Throwable;

class DebugTrace extends Controller
{
	private const MAX_SHOWN_PARAM_LENGTH = 16;

	protected function processBeforeAction(Action $action)
	{
		if (!Feature::isEnabled(ProcessDebuggerFlag::class))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError());

			return false;
		}

		return true;
	}

	public function getBySessionIdAction(
		int $debugSessionId,
		int $page = 1,
		?int $afterId = null,
	): ?DebugTraceCollection
	{
		try
		{
			$session = (new DebugSessionProvider())->getById($debugSessionId, false);

			if ($session === null)
			{
				$this->addError(new Error(
					Loc::getMessage('BIZPROC_INFRASTRUCTURE_CONTROLLER_DEBUG_SESSION_NOT_FOUND') ?? '',
				));

				return null;
			}

			$access = new DebugSessionAccessService();
			$checkedDocuments = [];
			if (!$this->canAccess($session, false)
				|| !$this->canReadSources($session, $access, $checkedDocuments))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getError());

				return null;
			}

			$pager = new Pager(50);
			if ($afterId === null)
			{
				$pager->setPage($page > 0 ? $page : 1);
			}

			$traces = (new DebugTraceProvider())->getSessionPage($session, $pager, $afterId);
			$session = (new DebugSessionProvider())->getById($debugSessionId, false);
			if ($session === null || !$this->canAccess($session, false)
				|| !$this->canReadSources($session, $access, $checkedDocuments))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getError());

				return null;
			}

			return $session->isTestRun() && !$session->usesTestRunSideEffectsPolicy()
				? DebugSessionService::stripNodeDataOfTestRunTraces($traces)
				: DebugSessionService::sanitizeOutcomePorts($traces);
		}
		catch (DebuggerException $exception)
		{
			$this->addError(ErrorBuilder::build($exception->getMessage(), $exception->getCode()));
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}
		catch (Throwable $exception)
		{
			$this->addReadFailure($exception);

			return null;
		}
	}

	/**
	 * The private snapshot of the version a protected test run was started on, under the very rights its trace
	 * is read with: the alias of every node, its label and, for a block of the canvas, the id of the block. The
	 * answer is the same for the whole life of the session, whatever happens to the draft or to the instance.
	 * With $currentVersion = 'Y' it also tells the fingerprint of the draft as it is now, when it is still the
	 * draft and the revision of the run, so the editor can prove the scheme it shows is the launched one.
	 */
	public function getNodeSnapshotAction(int $debugSessionId, string $currentVersion = 'N'): ?array
	{
		if ($currentVersion !== 'Y' && $currentVersion !== 'N')
		{
			$this->addError(ErrorMessage::INVALID_PARAM_ARG->getError([
				'#PARAM#' => 'currentVersion',
				// the value comes from the request: it is shown, but never at any length
				'#VALUE#' => mb_substr($currentVersion, 0, self::MAX_SHOWN_PARAM_LENGTH),
			]));

			return null;
		}

		try
		{
			$session = (new DebugSessionProvider())->getById($debugSessionId, false);
			if ($session === null || !$this->canAccess($session))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getError());

				return null;
			}

			return (new TestRunNodeSnapshotProvider())->getProjection($session, $currentVersion === 'Y');
		}
		catch (Throwable $exception)
		{
			$this->addReadFailure($exception);

			return null;
		}
	}

	/**
	 * The exception goes to the log, the client gets a common error and never the text of the exception. Its code
	 * tells the editor a failure to read, worth asking again, from a refusal.
	 */
	private function addReadFailure(Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		$this->addError(ErrorMessage::GET_DATA_ERROR->getCodedError());
	}

	private function getUser(): CBPWorkflowTemplateUser
	{
		return new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
	}

	/**
	 * The same rule in {@see \Bitrix\Bizproc\Internal\Service\RunDiagnostics\SessionRunResolver::resolve()}:
	 * change both.
	 */
	private function canReadSources(
		DebugSession $session,
		DebugSessionAccessService $access,
		array &$checkedDocuments,
	): bool
	{
		$user = $this->getUser();

		return $user->isAdmin() || $session->isTestRun()
			|| $access->canReadSession($session, $user->getId(), $checkedDocuments);
	}

	/**
	 * A session without a template has no publish right to check, so it stays with the administrator.
	 * The same rule in {@see \Bitrix\Bizproc\Internal\Service\RunDiagnostics\SessionRunResolver::resolve()}:
	 * change both.
	 */
	private function canAccess(DebugSession $debugSession, bool $checkSources = true): bool
	{
		$user = $this->getUser();
		if ($debugSession->getUserId() !== $user->getId())
		{
			return false;
		}

		if ($user->isAdmin())
		{
			return true;
		}

		$templateId = $debugSession->getTemplateId();
		if ($templateId === null || !(new TemplateAccessService())->canPublish($templateId, $user->getId()))
		{
			return false;
		}

		return !$checkSources
			|| $debugSession->isTestRun()
			|| (new DebugSessionAccessService())->canReadSession($debugSession, $user->getId());
	}
}
