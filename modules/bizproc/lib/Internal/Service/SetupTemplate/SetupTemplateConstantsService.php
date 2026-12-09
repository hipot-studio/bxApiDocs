<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\SetupTemplate;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Api\Request\WorkflowTemplateService\SetConstantsRequest;
use Bitrix\Bizproc\Api\Response\WorkflowTemplateService\SetConstantsResponse;
use Bitrix\Bizproc\Api\Service\WorkflowTemplateService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\AudienceSyncService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipService;
use Bitrix\Bizproc\Internal\AiAgent\Access\Service\MembershipMutationLock;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\CopyLaunchAccessService;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplateConstantsAccessPolicyInterface;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\TemplatePersistAccessService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;

/**
 * The write of the setup constants of a launched copy: the first start, the restart from the grid and the
 * re-launch after an upgrade all end here.
 *
 * The write takes the named lock of the template, the one the translation of the composition into the
 * audience takes as well, because the constants are read and written by two paths and the write path of the
 * kernel has no atomicity of its own. The snapshot the wizard writes is collected earlier, in
 * CBPSetupTemplateActivity, so the lock covers the write and not the window before it - closing that window
 * would mean changing an activity shared by every template of the module.
 *
 * The composition is carried into the audience again right after the write, outside the lock and outside any
 * transaction: the values of the owner have just thrown the members out of the constants, and this is the one
 * point all three paths of that write go through. The translation is best effort - the constants are written
 * and are not taken back by its failure - and its reason goes to the journal of membership.
 */
final class SetupTemplateConstantsService
{
	private readonly WorkflowTemplateService $workflowTemplateService;
	private readonly AudienceSyncService $audienceSync;
	private readonly MembershipService $membership;

	public function __construct(
		?TemplateConstantsAccessPolicyInterface $accessPolicy = null,
		?AudienceSyncService $audienceSync = null,
		?MembershipService $membership = null,
	)
	{
		$this->workflowTemplateService = new WorkflowTemplateService(
			templateConstantsAccessPolicy: $accessPolicy ?? new AgentSetupTemplateConstantsAccessPolicy(
				ServiceLocator::getInstance()->get(CopyLaunchAccessService::class),
				new TemplatePersistAccessService(),
			),
		);
		$this->audienceSync = $audienceSync ?? new AudienceSyncService();
		$this->membership = $membership ?? new MembershipService(audienceSync: $this->audienceSync);
	}

	public function setConstants(SetConstantsRequest $request): SetConstantsResponse
	{
		$result = MembershipMutationLock::run(
			$request->templateId,
			fn (): SetConstantsResponse => $this->setConstantsUnderLock($request),
		);

		return $result instanceof SetConstantsResponse
			? $result
			: (new SetConstantsResponse())->addErrors($result->getErrors())
		;
	}

	private function setConstantsUnderLock(SetConstantsRequest $request): SetConstantsResponse
	{
		$templateId = $request->templateId;
		$locked = $templateId > 0 && $this->audienceSync->lockTemplate($templateId);

		if ($templateId > 0 && !$locked)
		{
			return (new SetConstantsResponse())->addError(
				ErrorMessage::AI_AGENT_ACCESS_AUDIENCE_SYNC_FAILED->getCodedError(),
			);
		}

		try
		{
			$response = $this->workflowTemplateService->setConstants($request);
		}
		finally
		{
			if ($locked)
			{
				$this->audienceSync->unlockTemplate($templateId);
			}
		}

		if ($response->isSuccess())
		{
			$this->syncAudience($templateId);
		}

		return $response;
	}

	/**
	 * The reason of a failed translation goes to the journal whichever way it arrives: an exception and a
	 * refusal of the result are both failures of the same best-effort step. A refusal is how the lock of
	 * the composition reports that it could not be taken, and it must not be lost in silence just because
	 * nothing was thrown.
	 */
	private function syncAudience(int $templateId): void
	{
		try
		{
			$result = $this->membership->syncAudience($templateId);
			if (!$result->isSuccess())
			{
				$this->logSyncFailure($templateId, ['errors' => $result->getErrorMessages()]);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logSyncFailure($templateId, ['exception' => $exception]);
		}
	}

	private function logSyncFailure(int $templateId, array $context): void
	{
		(new LoggerFactory(alwaysReturnLogger: false))
			->createById(MembershipService::LOGGER_ID)
			?->error('bizproc ai agent membership: {operation}', [
				'operation' => 'audienceSyncAfterConstantsWrite',
				'templateId' => $templateId,
			] + $context)
		;
	}
}
