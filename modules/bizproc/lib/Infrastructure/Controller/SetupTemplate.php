<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\WorkflowTemplateRepository;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\LaunchConfirmationService;
use Bitrix\Bizproc\Internal\Service\Feature\AiAgentsFeature;
use Bitrix\Bizproc\Internal\Service\SetupTemplate\SetupTemplateService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use CBPWorkflowTemplateUser;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Public\Service\Analytics\Agents\AgentAnalyticsReporter;

class SetupTemplate extends Controller
{
	private readonly AiAgentsFeature $aiAgentsFeature;
	private readonly CopyLaunchAccessService $copyLaunchAccessService;
	private readonly WorkflowTemplateRepository $workflowTemplateRepository;

	public function __construct(?Request $request = null)
	{
		parent::__construct($request);

		$this->aiAgentsFeature = ServiceLocator::getInstance()->get(AiAgentsFeature::class);
		$this->copyLaunchAccessService = ServiceLocator::getInstance()->get(CopyLaunchAccessService::class);
		$this->workflowTemplateRepository = ServiceLocator::getInstance()->get(WorkflowTemplateRepository::class);
	}

	/**
	 * The final step of the setup wizard. The setup activity confirms the launch of a copy made by copyAndStart
	 * as it accepts the input; a successful fill of a copy marked before the fill is reported only when the claim
	 * of the setup (or of the check after it) took the marker, not the abandonment or the user limit
	 * ({@see LaunchConfirmationService::ensureConfirmedAfterFill()}). A user who may not manage the template gets
	 * the ACCESS_DENIED every wizard has always shown, except for a copy whose launch is unconfirmed: it reads
	 * as a missing template, BP_NOT_FOUND, so the answer tells nothing about such copies of others
	 * ({@see self::makeDeniedFillError()}); a copy deleted meanwhile - by abandonLaunch or by the cleanup - reads
	 * the same way.
	 *
	 * The services are bound by the engine out of the service locator, not out of the request; the launch
	 * confirmation is the same instance the setup activity claims the marker with in this request.
	 *
	 * @param string $instanceId Identifier of workflow instance
	 * @param int $templateId Identifier of workflow template
	 * @param SetupTemplateService $setupTemplateService bound by the engine
	 * @param LaunchConfirmationService $launchConfirmationService bound by the engine
	 * @param array<string, string> $constantValues [constantId => constantValue, ...]
	 *
	 * @return void
	 */
	public function fillAction(
		int $templateId,
		string $instanceId,
		SetupTemplateService $setupTemplateService,
		LaunchConfirmationService $launchConfirmationService,
		array $constantValues = [],
	): void
	{
		if (!$this->isFillAvailable($templateId))
		{
			return;
		}

		$userId = (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError());

			return;
		}

		$currentUser = new CBPWorkflowTemplateUser(CBPWorkflowTemplateUser::CurrentUser);
		if (!$this->copyLaunchAccessService->canUseSetupWizard($templateId, $userId, $currentUser->isAdmin()))
		{
			$this->addError($this->makeDeniedFillError($templateId, $launchConfirmationService));

			return;
		}

		$pendingBeforeFill = $launchConfirmationService->isLaunchPending($templateId);
		$result = $setupTemplateService->fill($userId, $templateId, $instanceId, $constantValues);
		if ($result->isSuccess())
		{
			$result = $launchConfirmationService->ensureConfirmedAfterFill($templateId, $pendingBeforeFill);
		}
		$this->addErrors($result->getErrors());
		if ($result->isSuccess())
		{
			try
			{
				$repository = ServiceLocator::getInstance()->get(AiAgentRepository::class);
				$managedActivation = $repository->claimLegacyActivationOnFill($templateId, $instanceId, 'managed');
				$confirmedNow = $managedActivation || (
					$pendingBeforeFill
						? (bool)($result->getData()['confirmedNow'] ?? false)
						: $repository->claimLegacyActivationOnFill($templateId, $instanceId)
				);
				if ($confirmedNow)
				{
					$originCode = (string)$repository->getOriginSystemCode($templateId);
					AgentAnalyticsReporter::get()->agentActivated(
						$originCode === '' ? 'user' : 'system',
						$originCode,
						$userId,
						$templateId,
						$originCode === '' ? 'copy' : 'system-agent',
						$managedActivation ? 'managed' : 'agents',
					);
				}
			}
			catch (\Throwable $error)
			{
				try
				{
					\CEventLog::Log('WARNING', 'bizproc_ai_agent_activation_analytics', 'bizproc', (string)$templateId,
						$error->getMessage());
				}
				catch (\Throwable)
				{
				}
			}
		}
	}

	/**
	 * The marker is read before the template: a copy deleted together with its marker between the two reads is
	 * found missing rather than denied.
	 */
	private function makeDeniedFillError(int $templateId, LaunchConfirmationService $launchConfirmationService): Error
	{
		if (
			$launchConfirmationService->isLaunchPending($templateId)
			|| $templateId <= 0
			|| !$this->workflowTemplateRepository->exists($templateId)
		)
		{
			return ErrorMessage::BP_NOT_FOUND->getCodedError();
		}

		return ErrorMessage::ACCESS_DENIED->getError();
	}

	private function isFillAvailable(int $templateId): bool
	{
		$isAiAgentFeatureAvailable = $this->aiAgentsFeature->isRestartAvailable($templateId);

		if ($isAiAgentFeatureAvailable)
		{
			return true;
		}

		$error = $this->aiAgentsFeature->makeUnavailableByTariffError();
		$this->addError($error);

		return false;
	}
}
