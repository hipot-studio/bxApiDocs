<?php

namespace Bitrix\BizprocMobile\Controller\Action\Workflow;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\UI\WorkflowChatView;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\WorkflowState;
use Bitrix\BizprocMobile\EntityEditor\Converter;
use Bitrix\BizprocMobile\EntityEditor\ParametersProvider;
use Bitrix\BizprocMobile\EntityEditor\ProcessDataProvider;
use Bitrix\BizprocMobile\UI\CommentCounterView;
use Bitrix\BizprocMobile\Trait\AddPublicErrorsTrait;
use Bitrix\BizprocMobile\UI\WorkflowUserDetailView;
use Bitrix\BizprocMobile\Workflow\Observer\WorkflowObserversReader;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\UI\EntityEditor\FormWrapper;

class LoadDetailsAction extends Action
{
	use AddPublicErrorsTrait;

	private \CBPDocumentService $documentService;

	public function run(string $workflowId)
	{
		$currentUserId = (int)($this->getCurrentUser()?->getId());
		if ($workflowId === '' || $currentUserId <= 0)
		{
			$this->addErrorsAsPublic([
				new Error(Loc::getMessage('M_BP_LIB_CONTROLLER_ACTION_LOAD_DETAILS')),
			]);

			return null;
		}

		$select = ['ID', 'MODULE_ID', 'ENTITY', 'DOCUMENT_ID','WORKFLOW_TEMPLATE_ID', 'TEMPLATE', 'STARTED_BY', 'STATE_TITLE'];
		$state = WorkflowStateTable::getByPrimary($workflowId, ['select' => $select])->fetchObject();
		if (!$state)
		{
			$this->addErrorsAsPublic([
				new Error(Loc::getMessage('M_BP_LIB_CONTROLLER_ACTION_LOAD_DETAILS')),
			]);

			return null;
		}

		$workflowView = new WorkflowUserDetailView($state, $currentUserId);

		$canView = $this->canUserViewWorkflow($currentUserId, $state);

		// The screen is asked for by identifier of a process, and the identifier of a stranger is asked for
		// just as easily, so nothing of the discussion is collected for a user the rule of the discussion
		// refuses: neither where it is held nor how much of it there is.
		//
		// Asked the way the page of the accumulated comments asks it, so that two ways into one discussion
		// answer the same: a portal that has moved the discussion to the chat answers by the rule of the
		// chat, and one that has not keeps the check of the old storage the numbers are still counted from.
		$canViewComments = (new WorkflowAccessService())
			->canViewLegacyComments(new CanViewTimelineRequest($workflowId, $currentUserId))
			->isSuccess()
		;
		$commentCounter = $canViewComments
			? new CommentCounterView($workflowId, $currentUserId)
			: CommentCounterView::hidden()
		;

		// Nothing is created here: a process nobody has written about answers with no chat, and the chat
		// appears on the first reading of the discussion, by the action bizproc.Workflow.Chat.get. The
		// screen shows the numbers of the discussion from commentCounter, so the payload is asked only for
		// what it alone answers and its counters are never built.
		$isChatEnabled = WorkflowChatFeature::isAvailable();
		$chat = $isChatEnabled && $canViewComments
			? new WorkflowChatView($workflowId, $currentUserId)
			: null
		;

		if ($workflowView->isLifeFeedProcess())
		{
			$payload = [
				'workflow' => null,
				'editor' => $canView ? $this->getWorkflowEditor($state) : null,
				'processEditor' => $canView ? $this->getProcessEditor($workflowView) : null,
				'taskCount' => $this->getTasksCount($state->getId(), $currentUserId),
				'commentCounter' => $commentCounter,
				'isLiveFeedProcess' => true,
				'documentId' => $state->getDocumentId(),
				'canViewWorkflow' => $canView,
				'isWorkflowChatEnabled' => $isChatEnabled,
				'chatId' => $chat?->getChatId(),
				'hasLegacyComments' => $chat?->hasLegacyComments() ?? false,
			];
		}
		else
		{
			$payload = [
				'workflow' => [
					'title' => $workflowView->getTypeName(),
					'description' => $workflowView->getDescription(),
					'documentTitle' => $workflowView->getName(),
				],
				'editor' => $canView ? $this->getWorkflowEditor($state) : null,
				'processEditor' => $canView ? $this->getProcessEditor($workflowView) : null,
				'taskCount' => $this->getTasksCount($state->getId(), $currentUserId),
				'commentCounter' => $commentCounter,
				'isLiveFeedProcess' => false,
				'documentId' => $state->getDocumentId(),
				'canViewWorkflow' => $canView,
				'isWorkflowChatEnabled' => $isChatEnabled,
				'chatId' => $chat?->getChatId(),
				'hasLegacyComments' => $chat?->hasLegacyComments() ?? false,
			];
		}

		// The reader answers null when the observers are not given to the card, and the key is then omitted.
		$observers = $this->getObserversReader()->read($workflowId, $currentUserId);
		if ($observers !== null)
		{
			$payload['observers'] = $observers;
		}

		return $payload;
	}

	private function getObserversReader(): WorkflowObserversReader
	{
		return ServiceLocator::getInstance()->get(WorkflowObserversReader::SERVICE_ID);
	}

	private function getDocumentName(array $complexDocumentId)
	{
		return $this->getDocumentService()->getDocumentName($complexDocumentId);
	}

	private function getTasksCount(string $workflowId, int $userId): int
	{
		return TaskTable::getCount([
			'=WORKFLOW_ID' => $workflowId,
			'=TASK_USERS.USER_ID' => $userId,
			'=TASK_USERS.STATUS' => \CBPTaskUserStatus::Waiting,
		]);
	}

	private function getWorkflowEditor(WorkflowState $state): ?array
	{
		try
		{
			$rootActivity = \CBPWorkflowPersister::getPersister()->loadWorkflow($state->getId(), true);
		}
		catch (\Exception $exception)
		{
			return null;
		}

		$complexDocumentType = $this->getDocumentType($state->getComplexDocumentId());
		if (!$complexDocumentType)
		{
			return null;
		}

		$readOnlyData = $rootActivity->getReadOnlyData();
		if ($readOnlyData && isset($readOnlyData['Template']) && is_array($readOnlyData['Template']))
		{
			$parameters = $readOnlyData['Template'];
			$properties = [];
			foreach ($parameters as $id => $value)
			{
				$property = $rootActivity->getPropertyType($id);
				if ($property)
				{
					$properties[$id] = $property;
				}
			}

			if ($properties)
			{
				$converter =
					(new Converter($properties, $state->getComplexDocumentId(), $parameters))
						->setContext(Converter::CONTEXT_PARAMETERS, ['templateId' => $state->getWorkflowTemplateId()])
						->setDocumentType($complexDocumentType)
				;
				$provider = new ParametersProvider(
					$converter->toMobile()->getConvertedProperties(),
					$state->getWorkflowTemplateId(),
					$this->getSignedDocument($complexDocumentType, $state->getDocumentId())
				);
				$provider->setIsReadOnly(true);
				$provider->setUseSectionBorder(true);

				return (new FormWrapper($provider))->getResult();
			}
		}

		return null;
	}

	private function getProcessEditor(WorkflowUserDetailView $workflowView): ?array
	{
		$provider = new ProcessDataProvider($workflowView);

		return (new FormWrapper($provider))->getResult();
	}

	private function getSignedDocument(array $complexDocumentType, string $documentId): string
	{
		return \CBPDocument::signParameters([$complexDocumentType, $documentId]);
	}

	private function getDocumentType(array $complexDocumentId)
	{
		try
		{
			$complexDocumentType = $this->getDocumentService()->getDocumentType($complexDocumentId);
		}
		catch (\Exception $exception)
		{
			$complexDocumentType = null;
		}

		return $complexDocumentType;
	}

	private function getDocumentService(): \CBPDocumentService
	{
		if (!isset($this->documentService))
		{
			$this->documentService = \CBPRuntime::getRuntime()->getDocumentService();
		}

		return $this->documentService;
	}

	private function canUserViewWorkflow(int $currentUserId, WorkflowState $state): bool
	{
		$complexDocumentId = $state->getComplexDocumentId();

		return \CBPDocument::canUserOperateDocument(
			\CBPCanUserOperateOperation::ViewWorkflow,
			$currentUserId,
			$complexDocumentId,
			[
				'WorkflowId' => $state->getId(),
				'WorkflowTemplateId' => $state->getWorkflowTemplateId(),
			]
		);
	}
}
