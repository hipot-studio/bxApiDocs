<?php

namespace Bitrix\Tasks\Rest\Controllers\Task\Action;

use Bitrix\Main\Engine\Action;
use	Bitrix\Main\Engine\Controller;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\TaskModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Access\TaskAccessController;
use Bitrix\Tasks\Access\AccessCacheLoader;
use Bitrix\Tasks\Flow\Access\FlowAccessController;
use Bitrix\Tasks\Flow\Access\FlowAction;
use Bitrix\Tasks\Flow\Provider\FlowProvider;
use Bitrix\Tasks\Feature\KanbanBulkActionsFeature;
use Bitrix\Tasks\GroupAction\ActionRegistry;
use Bitrix\Tasks\Integration\CRM\CrmInTasksFeature;
use Bitrix\Tasks\Rest\Controllers\Task\CrmItemGate;
use Bitrix\Tasks\Util\Error;
use Bitrix\Tasks\Util\Error\Collection;
use Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Provider\TaskList;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Control\Group\Mute;
use Bitrix\Tasks\Control\Group\UnMute;
use Bitrix\Tasks\Control\Group\Ping;
use Bitrix\Tasks\Control\Group\Complete;
use Bitrix\Tasks\Control\Group\SetDeadline;
use Bitrix\Tasks\Control\Group\AdjustDeadline;
use Bitrix\Tasks\Control\Group\RemoveDeadline;
use Bitrix\Tasks\Control\Group\SetTaskControl;
use Bitrix\Tasks\Control\Group\SetResponsible;
use Bitrix\Tasks\Control\Group\SetOriginator;
use Bitrix\Tasks\Control\Group\AddAuditor;
use Bitrix\Tasks\Control\Group\AddAccomplice;
use Bitrix\Tasks\Control\Group\Favorite;
use Bitrix\Tasks\Control\Group\SetGroup;
use Bitrix\Tasks\Control\Group\SetFlow;
use Bitrix\Tasks\Control\Group\SetCrmItems;
use Bitrix\Tasks\Control\Group\AddTag;
use Bitrix\Tasks\Control\Group\Delete;
use Bitrix\Tasks\Control\Group\SetStage;
use Bitrix\Tasks\Control\Group\Stage\MoveAndDeleteStage;
use Bitrix\Tasks\Control\Group\Selection\StageSelectionPage;
use Bitrix\Tasks\Control\Group\Selection\StageSelectionResolverRegistry;
use Bitrix\Tasks\Control\Group\Selection\TaskSelection;
use Bitrix\Tasks\Control\Group\Selection\TaskSelectionValidator;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Control\Group\TaskControlFactory;
use Bitrix\Tasks\Integration\SocialNetwork\Group as SocialNetworkGroup;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Scrum\Service\SprintService;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Repository\GanttLinkRepositoryInterface;
use Throwable;

class Group extends Controller
{
	private const STATUS_COMPLETED = 'COMPLETED';
	private const STATUS_PROGRESS = 'PROGRESS';
	private const STATUS_ERROR = 'ERROR';
	private const GROUP_ACTIONS_READ_ACCESS = [
		ActionRegistry::ACTION_UNMUTE,
		ActionRegistry::ACTION_MUTE,
		ActionRegistry::ACTION_PING,
		ActionRegistry::ACTION_ADD_FAVORITE,
		ActionRegistry::ACTION_REMOVE_FAVORITE,
	];
	private const DEADLINE_EXTENSION_LIMIT = 999;

	private int $totalItems = 0;
	private int $processedItems = 0;
	private bool $isProcessCompleted = false;
	private int $userId;
	private int $lastProcessedId = 0;
	private int $hiddenTaskCount = 0;
	private Collection $errors;
	private array $actionNotAvailable;
	private TaskControlFactory $taskControlFactory;
	private ?StageSelectionResolverRegistry $stageSelectionResolverRegistry = null;
	public const DEADLINE_EXTENSION_TYPE = ['day', 'week', 'month'];

	protected function processBeforeAction(Action $action): bool
	{
		$this->userId = (int)$this->getCurrentUser()?->getId();
		$this->errors = new Collection();
		$this->taskControlFactory = new TaskControlFactory();

		return parent::processBeforeAction($action);
	}

	public function getTotalCountTasksAction(array $data): array
	{
		if (!array_key_exists('groupId', $data))
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
			return $this->preformProcessAnswer();
		}

		$ownerId = $this->getOwnerId($data);

		$filter = Filter::getInstance($ownerId, (int)$data['groupId']);

		if (!$filter)
		{
			$this->addForbiddenError();
		}

		$filter = $filter->process();
		unset($filter['ONLY_ROOT_TASKS']);

		$list = new TaskList();

		$queryTotalCount = (new TaskQuery($this->userId))
			->setBehalfUser($ownerId)
			->setWhere($filter);

		$totalCount = $list->getCount($queryTotalCount);

		$this->setTotalItems($totalCount);
		$this->setProcessDone();

		return $this->preformProcessAnswer();
	}

	public function unMuteAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_UNMUTE);
		$unMute = new UnMute();
		$result = $unMute->runBatch($this->userId, $accessedTaskIds);

		$this->checkErrors($result);

		return $this->processAnswer(count($taskIds));
	}

	public function muteAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_MUTE);

		$mute = new Mute();
		$result = $mute->runBatch($this->userId, $accessedTaskIds);

		$this->checkErrors($result);

		return $this->processAnswer(count($taskIds));
	}

	public function pingAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_PING);

		$ping = new Ping();
		$ping->runBatch($this->userId, $accessedTaskIds);

		return $this->processAnswer(count($taskIds));
	}

	public function completeAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_COMPLETE);

		$complete = new Complete($this->taskControlFactory);
		$complete->runBatch($this->userId, $accessedTaskIds);

		return $this->processAnswer(count($taskIds));
	}

	public function setDeadlineAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$deadline = $data['setDeadline'] ?? '';
		$isCorrectDeadline = DateTime::isCorrect($deadline);

		if (!$isCorrectDeadline)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_DEADLINE_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck(
			$taskIds,
			ActionRegistry::ACTION_SET_DEADLINE,
			null,
			['DEADLINE' => $deadline],
		);

		$setDeadline = new SetDeadline($this->taskControlFactory);
		$results = $setDeadline->runBatch($this->userId, $accessedTaskIds, $deadline);
		$this->checkErrors($results);

		return $this->processAnswer(count($taskIds));
	}

	public function adjustDeadlineAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$adjust['type'] = $data['type'] ?? '';
		$adjust['num'] = (int)$data['num'];

		if (!$adjust['num'] || !$adjust['type'] || !in_array($adjust['type'], self::DEADLINE_EXTENSION_TYPE))
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_DAYS_NUM_INVALID_TEXT'));
			return $this->preformProcessAnswer();
		}

		if ($adjust['num'] > self::DEADLINE_EXTENSION_LIMIT)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_DAYS_NUM_INVALID_TEXT_NOT_CORRECT'));
			return $this->preformProcessAnswer();
		}

		if (array_key_exists('substract', $data))
		{
			$adjust['num'] *= -1;
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_ADJUST_DEADLINE);

		$adjustDeadline = new AdjustDeadline($this->taskControlFactory);
		$result = $adjustDeadline->runBatch($this->userId, $accessedTaskIds, $adjust);

		$this->checkErrors($result);

		return $this->processAnswer(count($taskIds));
	}

	public function substractDeadlineAction(array $data): array
	{
		$data['substract'] = true;

		return $this->adjustDeadlineAction($data);
	}

	public function removeDeadlineAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_REMOVE_DEADLINE);

		$removeDeadline = new RemoveDeadline($this->taskControlFactory);

		// a task without a deadline has nothing to remove, so it must not be reported as excluded
		$taskIdsWithDeadline = $removeDeadline->filterTaskIdsWithDeadline($accessedTaskIds);
		$unlinkedTaskIds = $this->excludeTasksWithGanttLinks($taskIdsWithDeadline);

		$result = $removeDeadline->runBatch($this->userId, $unlinkedTaskIds);

		$this->checkErrors($result);

		return $this->processAnswer(count($taskIds));
	}

	public function setTaskControlAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$state = $data['taskControlState'] ?? [];

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_TASK_CONTROL);

		$setTaskControl = new SetTaskControl($this->taskControlFactory);
		$setTaskControl->runBatch($this->userId, $accessedTaskIds, $state);

		return $this->processAnswer(count($taskIds));
	}

	public function setResponsibleAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$responsibleId = (int)$data['responsibleId'];

		if (!$responsibleId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_USER_RESPONSIBLE_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_RESPONSIBLE, $responsibleId);

		$setResponsible = new SetResponsible($this->taskControlFactory);
		$setResponsible->runBatch($this->userId, $accessedTaskIds, $responsibleId);

		return $this->processAnswer(count($taskIds));
	}

	public function setOriginatorAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$originatorId = (int)$data['originatorId'];

		if (!$originatorId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_USER_ORIGINATOR_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_ORIGINATOR, $originatorId);

		$setOriginator = new SetOriginator($this->taskControlFactory);
		$setOriginator->runBatch($this->userId, $accessedTaskIds, $originatorId);

		return $this->processAnswer(count($taskIds));
	}

	public function addAuditorAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$auditorId = (int)$data['auditorId'];

		if (!$auditorId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_USER_AUDITOR_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_ADD_AUDITOR, $auditorId);

		$addAuditor = new AddAuditor($this->taskControlFactory);
		$addAuditor->runBatch($this->userId, $accessedTaskIds, $auditorId);

		return $this->processAnswer(count($taskIds));
	}

	public function addAccompliceAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$accompliceId = (int)$data['accompliceId'];

		if (!$accompliceId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_USER_ACCOMPLICE_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_ADD_ACCOMPLICE, $accompliceId);

		$addAccomplice = new AddAccomplice($this->taskControlFactory);
		$addAccomplice->runBatch($this->userId, $accessedTaskIds, $accompliceId);

		return $this->processAnswer(count($taskIds));
	}

	public function addToFavoriteAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_ADD_FAVORITE);

		$addToFavorite = new Favorite();
		$addToFavorite->add($this->userId, $accessedTaskIds);

		return $this->processAnswer(count($taskIds));
	}

	public function removeFromFavoriteAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_REMOVE_FAVORITE);

		$removeFromFavorite = new Favorite();
		$removeFromFavorite->remove($this->userId, $accessedTaskIds);

		return $this->processAnswer(count($taskIds));
	}

	public function setGroupAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$groupId = (int)$data['specifyGroupId'];

		if (!$groupId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_GROUP_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}
		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_GROUP, $groupId);

		$setGroup = new SetGroup($this->taskControlFactory);
		$setGroup->runBatch($this->userId, $accessedTaskIds, $groupId);

		return $this->processAnswer(count($taskIds));
	}

	public function setCollabAction(array $data): array
	{
		return $this->setGroupAction($data);
	}

	public function setFlowAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$flowId = (int)$data['flowId'];

		if (!$flowId)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_FLOW_CANNOT_BE_EMPTY'));
			return $this->preformProcessAnswer();
		}

		$flow = (new FlowProvider())->getFlow($flowId, ['*', 'OPTIONS']);
		if (!$flow->isActive())
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_FLOW_OFF'));
			return $this->preformProcessAnswer();
		}

		if (!$this->flowAccessCheck($flowId))
		{
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_FLOW);

		$setFlow = new SetFlow($this->taskControlFactory);
		$setFlow->runBatch($this->userId, $accessedTaskIds, $flowId);

		return $this->processAnswer(count($taskIds));
	}

	public function bindCrmAction(array $data): array
	{
		if (!CrmInTasksFeature::isOn())
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
			return $this->preformProcessAnswer();
		}

		$taskIds = $this->checkTaskParams($data);

		$crmItemId = (string)($data['crmItemId'] ?? '');
		if (!CrmItemGate::isConcreteItem($crmItemId))
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', CrmItemGate::getInvalidItemError()->getMessage());
			return $this->preformProcessAnswer();
		}

		$crmAccessService = Container::getInstance()->getCrmAccessService();
		if (count($crmAccessService->filterCrmItemsWithAccess([$crmItemId], $this->userId)) !== 1)
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_BIND_CRM);

		$setCrmItems = new SetCrmItems($this->taskControlFactory);
		$results = $setCrmItems->runBatch($this->userId, $accessedTaskIds, [$crmItemId]);

		$this->checkErrors($results);

		return $this->processAnswer(count($taskIds));
	}

	public function addTagAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$tagName = $data['tagName'] ?? '';
		if (!is_string($tagName) || trim($tagName) === '')
		{
			$this->errors->add(
				'ACTION_NOT_ALLOWED.RESTRICTED',
				Loc::getMessage('TASKS_ACTION_TAG_CANNOT_BE_EMPTY'),
			);

			return $this->preformProcessAnswer();
		}

		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_ADD_TAG);
		$results = (new AddTag($this->taskControlFactory))->runBatch($this->userId, $accessedTaskIds, $tagName);

		$this->checkErrors($results);

		return $this->processAnswer(count($taskIds));
	}

	public function setStageAction(array $data): array
	{
		if (!$this->isKanbanBulkActionsFeatureEnabled())
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$selectedIds = $data['selectedIds'] ?? null;
		if (is_array($selectedIds) && count($selectedIds) > SetStage::SELECTION_LIMIT)
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$selectionResult = TaskSelection::fromRequest($data);
		if (!$selectionResult->isSuccess())
		{
			$this->addSelectionErrors($selectionResult->getErrors());

			return $this->preformProcessAnswer();
		}

		/** @var TaskSelection|null $selection */
		$selection = $selectionResult->getData()['selection'] ?? null;
		if ($selection === null)
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$validationResult = (new TaskSelectionValidator())->validate($this->userId, $selection);
		if (!$validationResult->isSuccess())
		{
			$this->addSelectionErrors($validationResult->getErrors());

			return $this->preformProcessAnswer();
		}

		$stageId = (int)($data['stageId'] ?? 0);
		if ($stageId <= 0)
		{
			$this->errors->add(
				'ACTION_NOT_ALLOWED.RESTRICTED',
				Loc::getMessage('TASKS_ACTION_STAGE_CANNOT_BE_EMPTY'),
			);

			return $this->preformProcessAnswer();
		}

		$board = $selection->isStage()
			? $selection->boardContext
			: $this->resolveStageBoardContext($data);
		if ($board === null)
		{
			return $this->preformProcessAnswer();
		}

		// the stage has to belong to the stage entity of this board, not just to exist
		$stages = $board->getStages();
		if (!isset($stages[$stageId]))
		{
			$this->addForbiddenError();
			if ($selection->isExplicit())
			{
				$this->setTotalItems(count($selection->taskIds));
			}

			return $this->preformProcessAnswer();
		}

		if ($selection->isExplicit())
		{
			$data['selectedIds'] = $selection->taskIds;
			$taskIds = $this->checkTaskParams($data);
			if ($this->hasErrors())
			{
				return $this->preformProcessAnswer();
			}

			$this->moveTasksToStage($taskIds, $stageId, $board);

			$answer = $this->processAnswer(count($taskIds));
			if (
				($data['continueWithWarnings'] ?? 'N') === 'Y'
				&& ($answer['STATUS'] ?? null) === self::STATUS_ERROR
				&& ($answer['ERRORS'] ?? null) === ''
				&& !empty($answer['WARNING_TEXT'])
			)
			{
				$answer['STATUS'] = self::STATUS_COMPLETED;
			}

			return $answer;
		}

		if (!$this->initializeStageSelectionProgress($data))
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$this->taskControlFactory = TaskControlFactory::createFromActionData($data);
		$resolver = $this->getStageSelectionResolverRegistry()->get($board->boardMode);
		if ($resolver === null)
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$page = $resolver->resolvePage(
			$this->userId,
			$selection,
			$this->lastProcessedId,
			SetStage::SELECTION_LIMIT,
		);
		if (!$this->isValidStageSelectionPage($page, $this->lastProcessedId))
		{
			$this->addForbiddenError();

			return $this->preformProcessAnswer();
		}

		$taskIds = $page->taskIds;
		$minimumTotal = $this->processedItems + count($taskIds) + ($page->nextTaskId === null ? 0 : 1);
		$this->setTotalItems(max($this->totalItems, $minimumTotal));
		$this->moveTasksToStage($taskIds, $stageId, $board);
		$this->incrementProcessedItems(count($taskIds));

		if ($page->nextTaskId !== null)
		{
			$this->setLastProcessedId($page->nextTaskId);
		}
		elseif ($taskIds !== [])
		{
			$this->setLastProcessedId((int)end($taskIds));
		}
		else
		{
			$this->setProcessDone();
		}

		if ($page->nextTaskId === null)
		{
			$this->setProcessDone();
		}

		$answer = $this->preformProcessAnswer();
		if (
			($answer['STATUS'] ?? null) === self::STATUS_ERROR
			&& ($answer['ERRORS'] ?? null) === ''
			&& !empty($answer['WARNING_TEXT'])
		)
		{
			$answer['STATUS'] = $page->nextTaskId === null
				? self::STATUS_COMPLETED
				: self::STATUS_PROGRESS;
		}

		return $answer;
	}

	public function moveAndDeleteStageAction(array $data): array
	{
		if (!$this->isKanbanBulkActionsFeatureEnabled())
		{
			$this->addMoveAndDeleteStageError(MoveAndDeleteStage::ERROR_ACCESS_DENIED);

			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_ACCESS_DENIED);
		}

		if (($data['selectionMode'] ?? null) !== TaskSelection::MODE_STAGE || array_key_exists('purpose', $data))
		{
			$this->addMoveAndDeleteStageError(MoveAndDeleteStage::ERROR_SELECTION_UNAVAILABLE);

			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_SELECTION_UNAVAILABLE);
		}

		$sourceStageId = $this->normalizeNonNegativeInteger($data['sourceStageId'] ?? null);
		$targetStageId = $this->normalizeNonNegativeInteger($data['targetStageId'] ?? null);
		if ($sourceStageId === null || $sourceStageId <= 0 || $targetStageId === null || $targetStageId <= 0)
		{
			$this->addMoveAndDeleteStageError(MoveAndDeleteStage::ERROR_INVALID_STAGE);

			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_INVALID_STAGE);
		}

		if (!$this->initializeStageSelectionProgress($data, false))
		{
			$this->addMoveAndDeleteStageError(MoveAndDeleteStage::ERROR_SELECTION_UNAVAILABLE);

			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_SELECTION_UNAVAILABLE);
		}

		$board = $this->resolveStageBoardContext($data, false);
		if ($board === null)
		{
			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_ACCESS_DENIED);
		}

		try
		{
			$this->taskControlFactory = TaskControlFactory::createFromActionData($data);
			$result = $this->getMoveAndDeleteStage()->run(
				$this->userId,
				$sourceStageId,
				$targetStageId,
				$board,
				$this->totalItems,
				$this->processedItems,
				$this->lastProcessedId,
				$this->hiddenTaskCount,
			);
		}
		catch (Throwable $throwable)
		{
			$this->logMoveAndDeleteStageThrowable($throwable);
			$this->addMoveAndDeleteStageError(MoveAndDeleteStage::ERROR_DELETE_FAILED);

			return $this->createMoveAndDeleteStageErrorResponse(MoveAndDeleteStage::ERROR_DELETE_FAILED);
		}
		if (!$result->isSuccess())
		{
			$errorCode = (string)($result->getData()['ERROR_CODE'] ?? MoveAndDeleteStage::ERROR_DELETE_FAILED);
			$this->addMoveAndDeleteStageError($errorCode);
		}

		return $this->normalizeMoveAndDeleteStageResponse($result->getData());
	}

	private function createMoveAndDeleteStageErrorResponse(string $errorCode): array
	{
		$safeMessage = $this->getMoveAndDeleteStageSafeMessage();

		return [
			'TOTAL_ITEMS' => $this->totalItems,
			'PROCESSED_ITEMS' => $this->processedItems,
			'ERRORS' => $safeMessage,
			'ERROR_CODE' => $errorCode,
			'WARNING_TEXT' => '',
			'STATUS' => self::STATUS_ERROR,
			'LAST_PROCESSED_ID' => $this->lastProcessedId,
			'stageStatus' => MoveAndDeleteStage::STATUS_CHANGED,
			'stageDeleted' => false,
			'remainingTaskIds' => [],
			'hiddenTaskCount' => $this->hiddenTaskCount,
		];
	}

	private function normalizeMoveAndDeleteStageResponse(array $data): array
	{
		$errorCode = (string)($data['ERROR_CODE'] ?? '');
		$status = (string)($data['STATUS'] ?? self::STATUS_ERROR);
		if (!in_array($status, [self::STATUS_COMPLETED, self::STATUS_PROGRESS, self::STATUS_ERROR], true))
		{
			$status = self::STATUS_ERROR;
			$errorCode = MoveAndDeleteStage::ERROR_DELETE_FAILED;
		}
		elseif ($status === self::STATUS_ERROR && $errorCode === '')
		{
			$errorCode = MoveAndDeleteStage::ERROR_DELETE_FAILED;
		}

		$remainingTaskIds = array_values(array_filter(
			array_unique(array_map('intval', (array)($data['remainingTaskIds'] ?? []))),
			static fn (int $taskId): bool => $taskId > 0,
		));
		$safeMessage = $this->getMoveAndDeleteStageSafeMessage();
		$isError = $status === self::STATUS_ERROR;
		$needsWarning = !$isError && (
			$errorCode !== ''
			|| (
				$status === self::STATUS_COMPLETED
				&& ($data['stageStatus'] ?? null) === MoveAndDeleteStage::STATUS_NOT_EMPTY
			)
		);

		return [
			'TOTAL_ITEMS' => max(0, (int)($data['TOTAL_ITEMS'] ?? $this->totalItems)),
			'PROCESSED_ITEMS' => max(0, (int)($data['PROCESSED_ITEMS'] ?? $this->processedItems)),
			'ERRORS' => $isError ? $safeMessage : '',
			'ERROR_CODE' => $errorCode,
			'WARNING_TEXT' => $needsWarning ? $safeMessage : '',
			'STATUS' => $status,
			'LAST_PROCESSED_ID' => max(0, (int)($data['LAST_PROCESSED_ID'] ?? $this->lastProcessedId)),
			'stageStatus' => (string)($data['stageStatus'] ?? MoveAndDeleteStage::STATUS_CHANGED),
			'stageDeleted' => (bool)($data['stageDeleted'] ?? false),
			'remainingTaskIds' => $remainingTaskIds,
			'hiddenTaskCount' => max(0, (int)($data['hiddenTaskCount'] ?? $this->hiddenTaskCount)),
		];
	}

	private function addMoveAndDeleteStageError(string $errorCode): void
	{
		$this->errors->add($errorCode, $this->getMoveAndDeleteStageSafeMessage());
	}

	private function getMoveAndDeleteStageSafeMessage(): string
	{
		return (string)(Loc::getMessage('TASKS_ACTION_NOT_ALLOWED') ?: 'Action is not allowed.');
	}

	protected function getMoveAndDeleteStage(): MoveAndDeleteStage
	{
		return new MoveAndDeleteStage(setStage: new SetStage($this->taskControlFactory));
	}

	protected function logMoveAndDeleteStageThrowable(Throwable $throwable): void
	{
		LogFacade::logThrowable($throwable, 'TASKS_KANBAN_MOVE_AND_DELETE_STAGE');
	}

	private function getStageSelectionResolverRegistry(): StageSelectionResolverRegistry
	{
		return $this->stageSelectionResolverRegistry ??= new StageSelectionResolverRegistry();
	}

	private function addSelectionErrors(array $errors): void
	{
		foreach ($errors as $error)
		{
			$this->errors->add($error);
		}
	}

	private function initializeStageSelectionProgress(array $data, bool $requiresKeysetCursor = true): bool
	{
		$totalItems = $this->normalizeNonNegativeInteger($data['totalItems'] ?? 0);
		$processedItems = $this->normalizeNonNegativeInteger($data['processedItems'] ?? 0);
		$lastProcessedId = $this->normalizeNonNegativeInteger($data['lastProcessedId'] ?? 0);
		$hiddenTaskCount = $this->normalizeNonNegativeInteger($data['hiddenTaskCount'] ?? 0);
		if (
			$totalItems === null
			|| $processedItems === null
			|| $lastProcessedId === null
			|| $hiddenTaskCount === null
			|| $processedItems + $hiddenTaskCount > $totalItems
			|| ($requiresKeysetCursor && $processedItems > 0 && $lastProcessedId === 0)
		)
		{
			return false;
		}

		$this->setTotalItems($totalItems);
		$this->setProcessedItems($processedItems);
		$this->setLastProcessedId($lastProcessedId);
		$this->hiddenTaskCount = $hiddenTaskCount;

		return true;
	}

	private function normalizeNonNegativeInteger(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value >= 0 ? $value : null;
		}

		if (
			!is_string($value)
			|| preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1
			|| (string)(int)$value !== $value
		)
		{
			return null;
		}

		return (int)$value;
	}

	private function isValidStageSelectionPage(StageSelectionPage $page, int $lastProcessedId): bool
	{
		if (count($page->taskIds) > SetStage::SELECTION_LIMIT)
		{
			return false;
		}

		$previousTaskId = $lastProcessedId;
		foreach ($page->taskIds as $taskId)
		{
			if (!is_int($taskId) || $taskId <= $previousTaskId)
			{
				return false;
			}

			$previousTaskId = $taskId;
		}

		return $page->nextTaskId === null
			|| (
				$page->nextTaskId > $lastProcessedId
				&& $page->nextTaskId >= $previousTaskId
			);
	}

	private function moveTasksToStage(array $taskIds, int $stageId, StageBoardContext $board): void
	{
		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_SET_STAGE);
		$results = (new SetStage($this->taskControlFactory))->runBatch(
			$this->userId,
			$accessedTaskIds,
			$stageId,
			$board,
		);

		foreach ($results as $result)
		{
			if (!$result[0]->isSuccess())
			{
				$this->actionNotAvailable[] = $result['taskId'];
			}
		}
	}

	protected function isKanbanBulkActionsFeatureEnabled(): bool
	{
		return Feature::isEnabled(KanbanBulkActionsFeature::class);
	}

	public function deleteAction(array $data): array
	{
		$taskIds = $this->checkTaskParams($data);
		$accessedTaskIds = $this->tasksAccessCheck($taskIds, ActionRegistry::ACTION_DELETE);

		$groupId = (int)($data['groupId'] ?? 0);

		$delete = new Delete($this->taskControlFactory);
		$delete->runBatch($this->userId, $accessedTaskIds, $groupId);

		return $this->processAnswer(count($taskIds));
	}

	public function hasErrors(): bool
	{
		if ($this->errors)
		{
			return $this->errors->checkHasErrors();
		}

		return false;
	}

	private function checkTaskParams(array $data): array
	{
		if (
			($data['selectionMode'] ?? null) === TaskSelection::MODE_STAGE
			&& empty($data['selectedIds'])
		)
		{
			$this->addForbiddenError();

			return [];
		}

		$this->taskControlFactory = TaskControlFactory::createFromActionData($data);

		if (!isset($data['groupId']))
		{
			$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
			return $this->preformProcessAnswer();
		}

		$taskIds = $data['selectedIds'] ?? [];

		if (isset($data['processedItems']))
		{
			$this->setProcessedItems((int)$data['processedItems']);
		}

		if (isset($data['lastProcessedId']))
		{
			$this->setLastProcessedId((int)$data['lastProcessedId']);
		}

		if (isset($data['totalItems']))
		{
			$this->setTotalItems((int)$data['totalItems']);
		}
		else
		{
			$this->setTotalItems(count($taskIds));
		}

		if (empty($taskIds))
		{
			$taskIds = $this->getTaskIds($data);
		}

		return $taskIds;
	}

	private function getTaskIds(array $data): array
	{
		$taskIds = [];

		$ownerId = $this->getOwnerId($data);

		$filter = Filter::getInstance($ownerId, $data['groupId'])->process();

		if ($this->lastProcessedId)
		{
			$filter['::SUBFILTER-ID']['>ID'] =  $this->lastProcessedId;
		}

		unset($filter['ONLY_ROOT_TASKS']);

		$select = [
			'ID',
		];

		$query = (new TaskQuery($this->userId))
			->setBehalfUser($ownerId)
			->setSelect($select)
			->setOrder([
					'ID' => 'ASC'
				])
			->setWhere($filter)
			->setLimit($data['nPageSize']);

		$list = new TaskList();
		$tasks = $list->getList($query);

		foreach ($tasks as $item)
		{
			$taskIds[] = $item['ID'];
		}

		$this->lastProcessedId = end($taskIds);

		return $taskIds;
	}

	private function getOwnerId(array $data): int
	{
		if (array_key_exists('ownerId', $data) && (int)$data['ownerId'])
		{
			return (int)$data['ownerId'];
		}

		return $this->userId;
	}

	private function tasksAccessCheck(
		array $ids,
		string $action,
		int $differentUserId = null,
		$params = null,
	): array
	{
		(new AccessCacheLoader())->preload($this->userId, $ids);
		$result = [];

		if (in_array($action, self::GROUP_ACTIONS_READ_ACCESS))
		{
			$actionError = [];
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, (int)$id))
				{
					$result[] = $id;
				}
				else
				{
					$actionError[] = $id;
				}
			}
			if ($actionError) {
				$taskIdsError = join(', ', $actionError);
				$this->errors->addWarning(
					'RESULT_REQUIRED',
					Loc::getMessage(
						'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
						['#TASK_LIST#' => $taskIdsError]
					),
				);
			}
		}

		if ($action === ActionRegistry::ACTION_ADD_AUDITOR)
		{
			$actionError = [];
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_ADD_AUDITORS, (int)$id, $differentUserId))
				{
					$result[] = $id;
				}
				else
				{
					$actionError[] = $id;
				}
			}
			if ($actionError) {
				$taskIdsError = join(', ', $actionError);
				$this->errors->addWarning(
					'RESULT_REQUIRED',
					Loc::getMessage(
						'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
						['#TASK_LIST#' => $taskIdsError]
					),
				);
			}
		}

		if ($action === ActionRegistry::ACTION_SET_TASK_CONTROL)
		{
			foreach ($ids as $id)
			{
				$oldTask = TaskModel::createFromId((int)$id);

				$newTask = clone $oldTask;
				$members = $newTask->getMembers();
				$newTask->setMembers($members);
				if ((new TaskAccessController($this->userId))->check(ActionDictionary::ACTION_TASK_SAVE, $oldTask, $newTask))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_COMPLETE)
		{
			$actionErrorCompliteResult = [];
			foreach ($ids as $id)
			{
				$task = TaskModel::createFromId((int)$id);
				if ($task->isClosed())
				{
					continue;
				}
				elseif (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_COMPLETE, $id))
				{
					$this->actionNotAvailable[] = $id;
				}
				elseif (!TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_COMPLETE_RESULT, $id))
				{
					$actionErrorCompliteResult[] = $id;
				}
				else
				{
					$result[] = $id;
				}
			}
			if ($actionErrorCompliteResult) {
				$taskIdsError = join(', ', $actionErrorCompliteResult);
				$this->errors->addWarning(
					'RESULT_REQUIRED',
					Loc::getMessage(
						'TASKS_ACTION_RESULT_REQUIRED',
						['#TASK_LIST#' => $taskIdsError]
					),
				);
			}
		}

		if (
			$action === ActionRegistry::ACTION_SET_DEADLINE
			|| $action === ActionRegistry::ACTION_ADJUST_DEADLINE
			|| $action === ActionRegistry::ACTION_REMOVE_DEADLINE
		)
		{
			foreach ($ids as $id)
			{
				if (
					TaskAccessController::can(
						$this->userId,
						ActionDictionary::ACTION_TASK_DEADLINE,
						(int)$id,
						$params,
					)
				)
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = (int)$id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_SET_RESPONSIBLE)
		{
			$taskAccessController = new TaskAccessController($this->userId);

			foreach ($ids as $id)
			{
				$oldTask = TaskModel::createFromId((int)$id);
				$newTask = clone $oldTask;
				$members = $newTask->getMembers();
				$members[RoleDictionary::ROLE_RESPONSIBLE] = [
					(int)$differentUserId
				];
				$newTask->setMembers($members);

				if ($taskAccessController->check(ActionDictionary::ACTION_TASK_CHANGE_RESPONSIBLE, $oldTask, $newTask))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_SET_ORIGINATOR)
		{
			$taskAccessController = new TaskAccessController($this->userId);

			foreach ($ids as $id)
			{
				$id = (int)$id;
				$originatorId = (int)$differentUserId;
				if ($id <=0 || $originatorId <= 0)
				{
					$this->addForbiddenError();
				}

				$oldTask = TaskModel::createFromId($id);
				$newTask = clone $oldTask;
				$members = $newTask->getMembers();
				$members[RoleDictionary::ROLE_DIRECTOR] = [
					$originatorId
				];

				$newTask->setMembers($members);

				if ($taskAccessController->check(ActionDictionary::ACTION_TASK_CHANGE_DIRECTOR, $oldTask, $newTask))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_ADD_ACCOMPLICE)
		{
			$taskAccessController = new TaskAccessController($this->userId);

			foreach ($ids as $id)
			{
				$id = (int)$id;
				$accompliceId = (int)$differentUserId;
				if ($id <=0 || $accompliceId <= 0)
				{
					$this->addForbiddenError();
				}

				$oldTask = TaskModel::createFromId($id);
				$newTask = clone $oldTask;
				$members = $newTask->getMembers();
				$members[RoleDictionary::ROLE_ACCOMPLICE] = [
					$accompliceId
				];
				$newTask->setMembers($members);

				if ($taskAccessController->check(ActionDictionary::ACTION_TASK_CHANGE_ACCOMPLICES, $oldTask, $newTask))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_SET_GROUP)
		{
			$taskAccessController = new TaskAccessController($this->userId);

			foreach ($ids as $id)
			{
				$id = (int)$id;
				$groupId = (int)$differentUserId;
				if ($id <=0 || $groupId <= 0)
				{
					$this->addForbiddenError();
				}

				$oldTask = TaskModel::createFromId($id);
				$newTask = clone $oldTask;
				$newTask->setGroupId($groupId);

				if ($taskAccessController->check(ActionDictionary::ACTION_TASK_SAVE, $oldTask, $newTask))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_SET_FLOW)
		{
			$taskAccessController = new TaskAccessController($this->userId);
			$taskIdsError = [];
			foreach ($ids as $id)
			{
				if ($taskAccessController->can($this->userId, ActionDictionary::ACTION_TASK_EDIT, $id))
				{
					$result[] = $id;
				}
				else
				{
					$taskIdsError[] = $id;
				}
			}

			if (!empty($taskIdsError))
			{
				$taskIdsError = join(', ', $taskIdsError);
				$this->errors->addWarning(
					'ACTION_NOT_ALLOWED.RESTRICTED',
					Loc::getMessage(
						'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
						['#TASK_LIST#' => $taskIdsError]
					)
				);
			}
		}

		if ($action === ActionRegistry::ACTION_ADD_TAG)
		{
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, (int)$id))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_BIND_CRM)
		{
			$taskIdsError = [];
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_EDIT, (int)$id))
				{
					$result[] = $id;
				}
				else
				{
					$taskIdsError[] = $id;
				}
			}

			if (!empty($taskIdsError))
			{
				$taskIdsError = join(', ', $taskIdsError);
				$this->errors->addWarning(
					'ACTION_NOT_ALLOWED.RESTRICTED',
					Loc::getMessage(
						'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
						['#TASK_LIST#' => $taskIdsError]
					)
				);
			}
		}

		if ($action === ActionRegistry::ACTION_DELETE)
		{
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_REMOVE, (int)$id))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		if ($action === ActionRegistry::ACTION_SET_STAGE)
		{
			// the single move gates a card by the board sorting right plus its own visibility on the
			// board; the sorting right is checked once for the whole board before this loop
			foreach ($ids as $id)
			{
				if (TaskAccessController::can($this->userId, ActionDictionary::ACTION_TASK_READ, (int)$id))
				{
					$result[] = $id;
				}
				else
				{
					$this->actionNotAvailable[] = $id;
				}
			}
		}

		return $result;
	}

	/**
	 * Validates the board the request claims to come from. The stage entity id of the client is never
	 * taken on trust: it has to match the mode and an entity available to the acting user.
	 */
	private function resolveStageBoardContext(array $data, bool $requireTaskSort = true): ?StageBoardContext
	{
		$boardMode = (string)($data['boardMode'] ?? '');
		if (!StageBoardContext::isKnownMode($boardMode))
		{
			$this->addForbiddenError();

			return null;
		}

		$groupId = (int)($data['groupId'] ?? 0);
		$ownerId = $this->getOwnerId($data);
		$stagesEntityId = (int)($data['stagesEntityId'] ?? 0);

		if (
			$boardMode === StageBoardContext::MODE_PERSONAL
			|| $boardMode === StageBoardContext::MODE_TIMELINE
		)
		{
			// a personal board belongs to its owner only, as the kanban component says
			if ($ownerId !== $this->userId || $stagesEntityId !== $this->userId)
			{
				$this->addForbiddenError();

				return null;
			}

			return $boardMode === StageBoardContext::MODE_TIMELINE
				? StageBoardContext::forTimeline($this->userId, $groupId)
				: StageBoardContext::forPersonal($this->userId, $groupId)
			;
		}

		if (
			$groupId <= 0
			|| ($requireTaskSort && !$this->canSortGroupTasks($groupId))
			|| (!$requireTaskSort && !SocialNetworkGroup::canReadGroupTasks($this->userId, $groupId))
		)
		{
			$this->addForbiddenError();

			return null;
		}

		if ($boardMode === StageBoardContext::MODE_SPRINT)
		{
			if ($stagesEntityId !== $this->getActiveSprintId($groupId))
			{
				$this->addForbiddenError();

				return null;
			}

			return StageBoardContext::forActiveSprint($stagesEntityId, $groupId);
		}

		if ($stagesEntityId !== $groupId)
		{
			$this->addForbiddenError();

			return null;
		}

		return StageBoardContext::forGroup($groupId);
	}

	private function canSortGroupTasks(int $groupId): bool
	{
		return SocialNetworkGroup::canReadGroupTasks($this->userId, $groupId)
			&& SocialNetworkGroup::can($groupId, SocialNetworkGroup::ACTION_SORT_TASKS, $this->userId)
		;
	}

	private function getActiveSprintId(int $groupId): int
	{
		$sprint = (new SprintService($this->userId))->getActiveSprintByGroupId($groupId);

		return $sprint->isActiveSprint() ? $sprint->getId() : 0;
	}

	private function excludeTasksWithGanttLinks(array $taskIds): array
	{
		if (empty($taskIds))
		{
			return $taskIds;
		}

		// A gantt-linked task is scheduled by that link, so its deadline stays.
		$repository = Container::getInstance()->get(GanttLinkRepositoryInterface::class);
		$linkedIds = array_flip($repository->filterTaskIdsWithLinks($taskIds));

		if (empty($linkedIds))
		{
			return $taskIds;
		}

		$result = [];

		foreach ($taskIds as $id)
		{
			if (isset($linkedIds[(int)$id]))
			{
				$this->actionNotAvailable[] = (int)$id;
			}
			else
			{
				$result[] = $id;
			}
		}

		return $result;
	}

	private function flowAccessCheck(int $flowId): bool
	{
		if (FlowAccessController::can($this->userId, FlowAction::READ, $flowId))
		{
			return true;
		}
		else
		{
			$this->addForbiddenError();
		}

		return false;
	}

	private function preformProcessAnswer(array $actionResult = []): array
	{
		if (!empty($this->actionNotAvailable))
		{
			$taskIdsError = join(', ', $this->actionNotAvailable);
			$this->errors->addWarning(
				'ACTION_NOT_ALLOWED.RESTRICTED',
				Loc::getMessage(
					'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
					['#TASK_LIST#' => $taskIdsError]
				)
			);
		}

		$warning = $this->errors->filter(['TYPE' => Error::TYPE_WARNING]);
		$warningText = $warning ? implode(' <br><br> ', $warning->getMessages()) : '';
		$errors = $this->errors->filter(['TYPE' => Error::TYPE_FATAL])->getMessages();
		$errorsText = $errors ? implode(', ', $errors) : '';

		if ($this->totalItems > 0)
		{
			$actionResult['TOTAL_ITEMS'] = $this->totalItems;
			$actionResult['PROCESSED_ITEMS'] = $this->processedItems;
			$actionResult['ERRORS'] = $errorsText;
			$actionResult['WARNING_TEXT'] = $warningText;
			$actionResult['STATUS'] = $this->getStatus();
			$actionResult['LAST_PROCESSED_ID'] = $this->lastProcessedId;
		}

		return $actionResult;
	}

	private function processAnswer(int $processedItems): array
	{
		$this->incrementProcessedItems($processedItems);

		if ($this->shouldProcessBeCompleted($processedItems))
		{
			$this->setProcessDone();
		}

		return $this->preformProcessAnswer();
	}

	private function getStatus(): string
	{
		$status = self::STATUS_PROGRESS;

		if ($this->hasErrors())
		{
			$status = self::STATUS_ERROR;
		}
		elseif ($this->hasProcessCompleted())
		{
			$status = self::STATUS_COMPLETED;
		}

		return $status;
	}

	private function setTotalItems(int $totalItems): void
	{
		$this->totalItems = $totalItems;
	}

	private function setProcessedItems(int $processedItems): void
	{
		$this->processedItems = $processedItems;
	}

	private function setLastProcessedId(int $lastProcessedId): void
	{
		$this->lastProcessedId = $lastProcessedId;
	}

	private function incrementProcessedItems(int $incrementItems): void
	{
		$this->processedItems += $incrementItems;
	}

	private function shouldProcessBeCompleted(int $processedItems): bool
	{
		return
			$processedItems === 0
			|| $this->totalItems === $this->processedItems
		;
	}

	private function setProcessDone(bool $done = true): void
	{
		$this->isProcessCompleted = $done;
	}

	private function hasProcessCompleted(): bool
	{
		return $this->isProcessCompleted;
	}

	private function checkErrors(array $results): void
	{
		$errorsList = [];

		foreach ($results as $result )
		{
			$errors = $result[0]->getErrors();
			$taskId = $result['taskId'];

			foreach ($errors as $error)
			{
				$errorsList[$error->getMessage()][] = $taskId;
			}
		}

		if (!empty($errorsList))
		{
			foreach ($errorsList as $error => $taskIds)
			{
				$taskIdsError = join(', ', $taskIds);
				$this->errors->add(
					'ACTION_NOT_ALLOWED.RESTRICTED',
					Loc::getMessage(
						'TASKS_ACTION_NOT_ALLOWED_IN_TASKS',
						['#TASK_LIST#' => $taskIdsError]
					)
				);
			}
		}
	}

	protected function addForbiddenError()
	{
		$this->errors->add('ACTION_NOT_ALLOWED.RESTRICTED', Loc::getMessage('TASKS_ACTION_NOT_ALLOWED'));
	}

}
