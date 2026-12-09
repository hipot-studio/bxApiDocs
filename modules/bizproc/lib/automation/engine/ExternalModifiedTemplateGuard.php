<?php

namespace Bitrix\Bizproc\Automation\Engine;

use Bitrix\Bizproc\Automation\Target\BaseTarget;
use Bitrix\Bizproc\Internal\Service\Tariff\FreeTariffChecker;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;

final class ExternalModifiedTemplateGuard
{
	public const ERROR_CODE = 'EXTERNAL_MODIFIED_TEMPLATE';

	private const TRACKING_ACTION_NAME = 'Template';

	/** @var array<int, bool> */
	private static array $externalModifiedAutomationTemplates = [];

	public function isStartForbidden(BaseTarget $target, Template $template): bool
	{
		return $template->isExternalModified() && !$this->canRun($target);
	}

	public function isTemplateStartForbidden(BaseTarget $target, int $templateId): bool
	{
		if ($this->canRun($target))
		{
			return false;
		}

		self::$externalModifiedAutomationTemplates[$templateId] ??= $this->isExternalModifiedAutomationTemplate(
			$templateId,
		);

		return self::$externalModifiedAutomationTemplates[$templateId];
	}

	public function shouldStopOnResume(\CBPWorkflow $workflow): bool
	{
		// the event type is not a filter of automation starts: a template parameter of the same name overrides it
		if ($workflow->getRootActivity()->getDocumentEventType() === \CBPDocumentEventType::Debug)
		{
			return false;
		}

		$templateId = $workflow->getTemplateId();
		if ($templateId <= 0)
		{
			return false;
		}

		$target = $workflow->getDocumentService()->createAutomationTarget($workflow->getDocumentType());
		if (!$target instanceof BaseTarget)
		{
			return false;
		}

		return $this->isTemplateStartForbidden($target, $templateId);
	}

	public function recordNotStarted(int $templateId, array $documentId, string $workflowId, int $userId): void
	{
		$runtime = \CBPRuntime::getRuntime();
		$reason = $this->getNotStartedReason();

		try
		{
			$stateService = $runtime->getStateService();
			$stateService->addWorkflow($workflowId, $templateId, $documentId, $userId);
			$stateService->setState(
				$workflowId,
				[
					'STATE' => 'Terminated',
					'TITLE' => $reason,
					'PARAMETERS' => [],
				],
				false,
			);

			$this->writeReason($runtime->getTrackingService(), $workflowId, $reason);
		}
		catch (\Exception $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}

	public function writeStopReason(\CBPWorkflow $workflow): void
	{
		$this->writeReason($workflow->getTrackingService(), $workflow->getInstanceId(), $this->getStoppedReason());
	}

	public function getNotStartedReason(): string
	{
		return (string)Loc::getMessage('BIZPROC_AUTOMATION_EXTERNAL_MODIFIED_NOT_STARTED');
	}

	public function getStoppedReason(): string
	{
		return (string)Loc::getMessage('BIZPROC_AUTOMATION_EXTERNAL_MODIFIED_STOPPED');
	}

	private function canRun(BaseTarget $target): bool
	{
		return $target->canRunExternalModifiedTemplates() || !$this->isFreeLicense();
	}

	// only the free tariff blocks templates modified in the designer,
	// paid tariffs without the designer keep running them (e.g. after a downgrade)
	private function isFreeLicense(): bool
	{
		return ServiceLocator::getInstance()->get(FreeTariffChecker::SERVICE_ID)->isFree();
	}

	private function isExternalModifiedAutomationTemplate(int $templateId): bool
	{
		$tpl = WorkflowTemplateTable::getById($templateId)->fetchObject();
		if (!$tpl || (int)$tpl->getAutoExecute() !== \CBPDocumentEventType::Automation)
		{
			return false;
		}

		return Template::createByTpl($tpl)->isExternalModified();
	}

	private function writeReason(\CBPTrackingService $trackingService, string $workflowId, string $reason): void
	{
		$trackingService->writeForced(
			$workflowId,
			\CBPTrackingType::Error,
			self::TRACKING_ACTION_NAME,
			\CBPActivityExecutionStatus::Closed,
			\CBPActivityExecutionResult::Faulted,
			'',
			$reason,
		);
	}
}
