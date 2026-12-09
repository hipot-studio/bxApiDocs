<?php

namespace Bitrix\BizprocMobile\Controller;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanViewTimelineRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Integration\Im\WorkflowChatFeature;
use Bitrix\Bizproc\UI\WorkflowChatView;
use Bitrix\BizprocMobile\EntityEditor\Converter;
use Bitrix\BizprocMobile\EntityEditor\TaskProvider;
use Bitrix\BizprocMobile\Trait\AddPublicErrorsTrait;
use Bitrix\BizprocMobile\UI\CommentCounterView;
use Bitrix\BizprocMobile\Workflow\Task\Fields;
use Bitrix\BizprocMobile\UI\TaskView;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\UI\EntityEditor\FormWrapper;
use Bitrix\Mobile\UI\StatefulList\BaseController;
use Bitrix\Bizproc;
use Bitrix\Bizproc\Workflow\Task\TaskTable;

Loader::requireModule('bizproc');
Loader::requireModule('mobile');

class Task extends BaseController
{
	use AddPublicErrorsTrait;

	public function configureActions(): array
	{
		return [];
	}

	public function loadDetailsAction(int $taskId, int $targetUserId = null)
	{
		$currentUserId = (int)($this->getCurrentUser()?->getId());
		$targetUserId = $targetUserId !== null && $targetUserId > 0 ? $targetUserId : $currentUserId;

		$taskService = new Bizproc\Api\Service\TaskService(
			new Bizproc\Api\Service\TaskAccessService($currentUserId)
		);

		$taskRequest = new Bizproc\Api\Request\TaskService\GetUserTaskRequest($taskId, $targetUserId);

		$getTaskResponse = $taskService->getUserTask($taskRequest);
		if (!$getTaskResponse->isSuccess())
		{
			$this->addErrorsAsPublic($getTaskResponse->getErrors());

			return null;
		}

		$task = $getTaskResponse->getTask();

		if ($currentUserId !== $targetUserId)
		{
			if (isset($task['PARAMETERS']['AccessControl']) && $task['PARAMETERS']['AccessControl'] === 'Y')
			{
				$task['DESCRIPTION'] = '';
			}

			unset($task['FIELDS'], $task['BUTTONS']);
		}

		$provider = null;
		if (isset($task['FIELDS'], $task['COMPLEX_DOCUMENT_ID']))
		{
			$converter = (new Converter($task['FIELDS'], $task['COMPLEX_DOCUMENT_ID']));
			$converter->setContext(Converter::CONTEXT_TASK);

			$provider = new TaskProvider((int)$task['ID'], $converter->toMobile()->getConvertedProperties());
		}

		// The screen of a task opens by a wider rule than the discussion of the process does - the boss of a
		// performer reaches a task of their subordinate - so nothing of the discussion is collected for a
		// user the rule of it refuses: neither where it is held nor how much of it there is.
		//
		// Asked the way the page of the accumulated comments asks it, so that two ways into one discussion
		// answer the same: a portal that has moved the discussion to the chat answers by the rule of the
		// chat, and one that has not keeps the check of the old storage the numbers are still counted from.
		$canViewComments = (new WorkflowAccessService())
			->canViewLegacyComments(new CanViewTimelineRequest($task['WORKFLOW_ID'], $currentUserId))
			->isSuccess()
		;
		$commentCounter = $canViewComments
			? new CommentCounterView($task['WORKFLOW_ID'], $currentUserId)
			: CommentCounterView::hidden()
		;

		// Nothing is created here: a process nobody has written about answers with no chat, and the chat
		// appears on the first reading of the discussion, by the action bizproc.Workflow.Chat.get. The
		// screen of a task reads two things of the discussion - whether the portal holds it in a chat and
		// which chat that is - so nothing else is asked of the payload: the numbers come from
		// commentCounter, and the entry to the accumulated comments belongs to the screen of the process.
		$isChatEnabled = WorkflowChatFeature::isAvailable();
		$chat = $isChatEnabled && $canViewComments
			? new WorkflowChatView($task['WORKFLOW_ID'], $currentUserId)
			: null
		;

		return [
			'task' => new TaskView($task),
			'allCount' => $this->countParallelTasks($task['WORKFLOW_ID'], $targetUserId),
			'editor' => $provider ? (new FormWrapper($provider))->getResult() : null,
			'taskResponsibleMessage' => Loc::getMessage(
				'M_BP_LIB_CONTROLLER_TASK_RESPONSIBLE',
				['#USER#' => $this->getUserFormatName($targetUserId)]
			),
			'rights' => [
				'delegate' =>
					(int)$task['DELEGATION_TYPE'] !== 3 // todo: use \CBPTaskDelegationType::ExactlyNone
					&& (((int)$task['DELEGATION_TYPE'] !== \CBPTaskDelegationType::None) || $this->isCurrentUserAdmin()),
			],
			'commentCounter' => $commentCounter,
			'isWorkflowChatEnabled' => $isChatEnabled,
			'chatId' => $chat?->getChatId(),
		];
	}

	private function countParallelTasks(string $workflowId, int $userId): int
	{
		return TaskTable::getCount([
			'=WORKFLOW_ID' => $workflowId,
			'=TASK_USERS.USER_ID' => $userId,
			'=TASK_USERS.STATUS' => \CBPTaskUserStatus::Waiting,
		]);
	}

	public function doCollectionAction(): ?AjaxJson
	{
		$createInternalError = static fn (string $reason) => new Error('', 0, ['reason' => $reason]);

		if (!$this->request->isJson())
		{
			$this->addError($createInternalError('Wrong request format. Expected json in request body.'));

			return null;
		}

		$taskIds = $this->request->getJsonList()->get('taskIds');
		$taskRequest = $this->request->getJsonList()->get('taskRequest');

		if (!is_array($taskIds))
		{
			$this->addError(
				$createInternalError('Wrong request format. Expected taskIds array in request json body.')
			);

			return null;
		}
		if (!is_array($taskRequest))
		{
			$this->addError(
				$createInternalError('Wrong request format. Expected taskRequest in request json body.')
			);

			return null;
		}

		$results = [];
		foreach ($taskIds as $id)
		{
			if (is_int($id))
			{
				$results[] = $this->doAction($id, $taskRequest) ?? false;
			}
			else
			{
				$results[] = false;
			}
		}

		$this->errorCollection->clear();

		return AjaxJson::createSuccess($results);
	}

	public function doAction(int $taskId, array $taskRequest): ?bool
	{
		$currentUserId = $this->getCurrentUser()->getId();

		$taskService = new Bizproc\Api\Service\TaskService(
			new Bizproc\Api\Service\TaskAccessService($currentUserId)
		);

		$taskFields = new Fields($taskId);
		try
		{
			if (isset($taskRequest['fields']) && is_array($taskRequest['fields']))
			{
				$taskRequest['fields'] = $taskFields->extract($taskRequest['fields'], $currentUserId);
			}

			if (isset($taskRequest['INLINE_USER_STATUS']) && is_numeric($taskRequest['INLINE_USER_STATUS']))
			{
				$taskRequest['INLINE_USER_STATUS'] = \CBPTaskUserStatus::resolveStatus($taskRequest['INLINE_USER_STATUS']);
			}

			$request = new Bizproc\Api\Request\TaskService\DoTaskRequest(
				taskId: $taskId,
				userId: $currentUserId,
				taskRequest: $taskRequest,
			);

			$getTasksResult = $taskService->doTask($request);
			if (!$getTasksResult->isSuccess())
			{
				$this->addErrorsAsPublic($getTasksResult->getErrors());

				return null;
			}

			$taskFields->savePendingFiles();

			return true;
		}
		finally
		{
			$this->addErrors($taskFields->compensateAttempt()->getErrors());
		}
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\Csrf(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Scope(ActionFilter\Scope::NOT_REST),
		];
	}

	private function getUserFormatName(int $userId)
	{
		$format = \CSite::GetNameFormat(false);
		$user = \CUser::GetList(
			'id',
			'asc',
			['ID_EQUAL_EXACT' => $userId],
			[
				'FIELDS' => [
					'TITLE',
					'NAME',
					'LAST_NAME',
					'SECOND_NAME',
					'NAME_SHORT',
					'LAST_NAME_SHORT',
					'SECOND_NAME_SHORT',
					'EMAIL',
					'ID'
				],
			]
		)->Fetch();

		return $user ? \CUser::FormatName($format, $user, true, false) : '';
	}

	private function isCurrentUserAdmin(): bool
	{
		$currentUser = $this->getCurrentUser();
		if ($currentUser)
		{
			return (
				$currentUser->isAdmin()
				|| (Loader::includeModule('bitrix24') && \CBitrix24::IsPortalAdmin($currentUser->getId()))
			);
		}

		return false;
	}
}
