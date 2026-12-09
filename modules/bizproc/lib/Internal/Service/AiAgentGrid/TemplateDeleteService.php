<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\LaunchedCopyQuery;
use Bitrix\Bizproc\Public\Provider\WorkflowTemplate\AiAgentProvider;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use CBPWorkflowTemplateUser;

class TemplateDeleteService
{
	private readonly AiAgentProvider $aiAgentProvider;
	private ChatbotDeleteService $chatbotDeleteService;
	private AgentChatbotsExtractor $chatbotsExtractor;
	private readonly AiAgentRepository $aiAgentRepository;
	private readonly TemplateAccessService $templateAccessService;

	public function __construct(
		?ChatbotDeleteService $chatbotDeleteService = null,
		?AgentChatbotsExtractor $chatbotsExtractor = null,
		?AiAgentRepository $aiAgentRepository = null,
		?TemplateAccessService $templateAccessService = null,
	)
	{
		$this->aiAgentProvider = ServiceLocator::getInstance()->get(AiAgentProvider::class);
		$this->chatbotDeleteService = $chatbotDeleteService ?? ServiceLocator::getInstance()->get(ChatbotDeleteService::class);
		$this->chatbotsExtractor = $chatbotsExtractor ?? ServiceLocator::getInstance()->get(AgentChatbotsExtractor::class);
		$this->aiAgentRepository = $aiAgentRepository ?? new AiAgentRepository();
		$this->templateAccessService = $templateAccessService ?? new TemplateAccessService();
	}

	/**
	 * @param list<int> $templateIds
	 */
	public function killWorkflow(array $templateIds): array
	{
		$errors = [];

		$workflowInstances = WorkflowInstanceTable::query()
			->setSelect([
				'ID',
				'MODULE_ID',
				'ENTITY',
				'DOCUMENT_ID',
				'WORKFLOW_TEMPLATE_ID',
			])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->exec()
		;

		while ($workflowInstance = $workflowInstances->fetch())
		{
			$documentId = [
				$workflowInstance['MODULE_ID'],
				$workflowInstance['ENTITY'],
				$workflowInstance['DOCUMENT_ID'],
			];

			$errorsAfterKillingWorkflow = \CBPDocument::killWorkflow(
				workflowId: $workflowInstance['ID'],
				documentId: $documentId,
			);

			if (
				!empty($errorsAfterKillingWorkflow)
				&& is_array($errorsAfterKillingWorkflow)
			)
			{
				$errors = [...$errors, ...$errorsAfterKillingWorkflow];
			}
		}

		return $errors;
	}

	/**
	 * @param list<int> $templateIds
	 */
	public function deleteTemplates(
		array $templateIds,
		CBPWorkflowTemplateUser $initiator,
		bool $deleteChatbots = false,
	): Result
	{
		return $this->deleteTemplatesInternal($templateIds, $initiator, $deleteChatbots);
	}

	public function deleteTemplatesByDeleteRight(
		array $templateIds,
		CBPWorkflowTemplateUser $initiator,
		bool $deleteChatbots = false,
	): Result
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));

		$allowedIds = $initiator->isAdmin()
			? $templateIds
			: array_keys(array_filter($this->templateAccessService->canDeleteBatch(
				$templateIds,
				(int)$initiator->getId(),
			)))
		;

		if (!$allowedIds)
		{
			return (new Result())->addError(ErrorMessage::NO_AVAILABLE_AI_AGENTS_TO_DELETE->getError());
		}

		return $this->deleteTemplatesInternal($allowedIds, $initiator, $deleteChatbots, ignoreOwner: true);
	}

	public function rollbackFailedTemplateCopy(
		int $templateId,
		CBPWorkflowTemplateUser $initiator,
	): Result
	{
		return $this->deleteTemplatesInternal([$templateId], $initiator);
	}

	/**
	 * The processes grid calls this only after checking canDelete() for every requested template.
	 * Owner filtering remains mandatory for every AI-agent-specific caller of deleteTemplates().
	 *
	 * @param list<int> $templateIds
	 */
	public function deleteTemplatesFromProcessesGrid(
		array $templateIds,
		CBPWorkflowTemplateUser $initiator,
	): Result
	{
		return $this->deleteTemplatesInternal($templateIds, $initiator, ignoreOwner: true);
	}

	/**
	 * Deletes a copy of an AI agent whose launch was never confirmed, together with its processes and the
	 * chatbots its launch created. The server decides on it alone - on an explicit exit of the wizard or in the
	 * cleanup - so neither the owner nor $USER is asked. The kind of the template is checked instead: only a
	 * copy of an AI agent ({@see LaunchedCopyQuery::applyAiAgentCopy()}) may go, whatever marker a template of
	 * another kind carries.
	 *
	 * A bot is found by the code the template names, and a code proves nothing: the owner of the copy may name
	 * the bot of another agent in an action that has not run yet. So only a bot registered after the copy was
	 * made goes - its id is above the floor remembered then ({@see AiAgentRepository::markLaunchBotFloor()});
	 * without the floor no bot goes at all.
	 */
	public function deleteAbandonedLaunch(int $templateId): Result
	{
		if (!LaunchedCopyQuery::isAiAgentCopy($templateId))
		{
			return (new Result())->addError(ErrorMessage::NO_AVAILABLE_AI_AGENTS_TO_DELETE->getError());
		}

		$botFloor = $this->aiAgentRepository->findLaunchBotFloor($templateId);

		return $this->deleteAgents([$templateId], deleteChatbots: $botFloor !== null, botIdFloor: $botFloor);
	}

	/**
	 * @param list<int> $templateIds
	 */
	private function deleteTemplatesInternal(
		array $templateIds,
		CBPWorkflowTemplateUser $initiator,
		bool $deleteChatbots = false,
		bool $ignoreOwner = false,
	): Result
	{
		$result = new Result();

		$isUserAdmin = $initiator->isAdmin();
		$currentUserId = $initiator->getId();

		$agentIds = $this->aiAgentProvider->getOnlyExistAndAllowedToDeleteTemplateIds(
			$templateIds,
			$currentUserId,
			$isUserAdmin,
			$ignoreOwner,
		);
		if (empty($agentIds))
		{
			$result->addError(ErrorMessage::NO_AVAILABLE_AI_AGENTS_TO_DELETE->getError());

			return $result;
		}

		return $this->deleteAgents($agentIds, $deleteChatbots);
	}

	/**
	 * Stops the processes of the agents, then deletes the agents one by one; the chatbots of an agent are read
	 * before it goes and deleted after the loop. A failed stop keeps every agent in place.
	 *
	 * @param list<int> $agentIds already checked by the caller
	 * @param int|null $botIdFloor only the bots with a greater id go; null keeps no bot of the agents back
	 */
	private function deleteAgents(array $agentIds, bool $deleteChatbots, ?int $botIdFloor = null): Result
	{
		$result = new Result();

		$killWorkflowErrors = $this->killWorkflow($agentIds);
		if (!empty($killWorkflowErrors))
		{
			$result->addErrors($killWorkflowErrors);

			return $result;
		}

		$botIdsToDelete = [
			AgentChatbotsExtractor::KIND_BIZPROC => [],
			AgentChatbotsExtractor::KIND_OPENLINES => [],
		];

		try
		{
			foreach ($agentIds as $agentId)
			{
				$agentBotIds = $deleteChatbots
					? self::keepBotsAbove($this->chatbotsExtractor->getCreatedBotIds([$agentId]), $botIdFloor)
					: null;

				\CBPWorkflowTemplateLoader::delete($agentId);

				if ($agentBotIds !== null)
				{
					$botIdsToDelete[AgentChatbotsExtractor::KIND_BIZPROC] = [
						...$botIdsToDelete[AgentChatbotsExtractor::KIND_BIZPROC],
						...$agentBotIds[AgentChatbotsExtractor::KIND_BIZPROC],
					];
					$botIdsToDelete[AgentChatbotsExtractor::KIND_OPENLINES] = [
						...$botIdsToDelete[AgentChatbotsExtractor::KIND_OPENLINES],
						...$agentBotIds[AgentChatbotsExtractor::KIND_OPENLINES],
					];
				}
			}
		}
		catch (\Exception)
		{
			$result->addError(ErrorMessage::AI_AGENT_DELETE_ERROR->getError());
		}
		finally
		{
			$this->deleteChatbotsSafe($deleteChatbots, $botIdsToDelete);
		}

		return $result;
	}

	/**
	 * @param array{bizproc: list<int>, openlines: list<int>} $botIds
	 * @return array{bizproc: list<int>, openlines: list<int>}
	 */
	private static function keepBotsAbove(array $botIds, ?int $floor): array
	{
		if ($floor === null)
		{
			return $botIds;
		}

		$above = static fn(array $ids): array => array_values(array_filter(
			$ids,
			static fn($id): bool => (int)$id > $floor,
		));

		return [
			AgentChatbotsExtractor::KIND_BIZPROC => $above($botIds[AgentChatbotsExtractor::KIND_BIZPROC] ?? []),
			AgentChatbotsExtractor::KIND_OPENLINES => $above($botIds[AgentChatbotsExtractor::KIND_OPENLINES] ?? []),
		];
	}

	/**
	 * @param array{bizproc: list<int>, openlines: list<int>} $botIds
	 */
	private function deleteChatbotsSafe(bool $deleteChatbots, array $botIds): void
	{
		if (!$deleteChatbots)
		{
			return;
		}

		try
		{
			$this->chatbotDeleteService->deleteBots($botIds);
		}
		catch (\Exception)
		{
			// Bot cleanup is best-effort: agents are already deleted, don't fail the whole operation.
		}
	}
}
