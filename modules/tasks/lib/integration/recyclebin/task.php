<?php

namespace Bitrix\Tasks\Integration\Recyclebin;

use Bitrix\Disk\Driver;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Recyclebin\Internals\Entity;
use Bitrix\Recyclebin\Internals\Contracts\AfterRemoveListener;
use Bitrix\Recyclebin\Internals\Contracts\Recyclebinable;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\Control\Log\ActionDictionary;
use Bitrix\Tasks\Control\Log\Command\AddCommand;
use Bitrix\Tasks\Control\Tag;
use Bitrix\Tasks\Flow\Internal\FlowTaskTable;
use Bitrix\Tasks\Integration;
use Bitrix\Tasks\Integration\Bitrix24;
use Bitrix\Tasks\Integration\Bitrix24\FeatureDictionary;
use Bitrix\Tasks\Integration\CRM\TimeLineManager;
use Bitrix\Tasks\Integration\Disk\UserField;
use Bitrix\Tasks\Internals\CacheConfig;
use Bitrix\Tasks\Internals\Counter;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\Routes\RouteDictionary;
use Bitrix\Tasks\Internals\Task\MemberTable;
use Bitrix\Tasks\Internals\Task\RegularParametersTable;
use Bitrix\Tasks\Internals\Task\ScenarioTable;
use Bitrix\Tasks\Internals\Task\TaskTagTable;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Internals\Task\SearchIndexTable;
use Bitrix\Tasks\Internals\Task\FavoriteTable;
use Bitrix\Tasks\Internals\Task\SortingTable;
use Bitrix\Tasks\Internals\Task\ViewedTable;
use Bitrix\Tasks\Internals\Task\ParameterTable;
use Bitrix\Tasks\Internals\Helper\Task\Dependence;
use Bitrix\Tasks\Internals\UserOption;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Kanban\TaskStageTable;
use Bitrix\Tasks\Replication\Task\Regularity\Time\Service\RegularityService;
use Bitrix\Tasks\Replication\Repository\TaskRepository;
use Bitrix\Tasks\Scrum\Internal\ItemTable;
use Bitrix\Tasks\Util\Entity\DateTimeField;
use Bitrix\Tasks\Util\Type\DateTime;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Infrastructure\Agent\RecyclebinMemberIndexStepper;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity as V2Entity;
use Bitrix\Tasks\V2\Internal\Event\Task\OnTaskRestoredEvent;
use Bitrix\Tasks\V2\Internal\Integration\Im\Chat;
use Bitrix\Tasks\V2\Internal\Integration\Recyclebin\Repository\RecyclebinMemberRepository;
use CCrmActivity;
use CCrmActivityType;
use CModule;
use CTaskDependence;
use CTaskFiles;
use CTaskItem;
use CTaskLog;
use CTaskMembers;
use CTaskReminders;
use CTasks;
use CTaskTags;
use CTaskTemplates;
use Exception;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * Class Task
 *
 * @package Bitrix\Tasks\Integration\Recyclebin
 */
if (!Loader::includeModule('recyclebin'))
{
	return;
}

class Task implements Recyclebinable, AfterRemoveListener
{
	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public static function OnBeforeTaskDelete(int $taskId, array $task = [])
	{
		$recyclebin = new Entity($taskId, Manager::TASKS_RECYCLEBIN_ENTITY, Manager::MODULE_ID);
		$recyclebin->setTitle($task['TITLE']);

		$additionalData = self::collectAdditionalData($taskId);
		if ($additionalData)
		{
			foreach ($additionalData as $action => $data)
			{
				$recyclebin->add($action, $data);
			}
		}

		$result = $recyclebin->save();
		$resultData = $result->getData();

		$recyclebinId = (int)($resultData['ID'] ?? 0);
		if ($result->isSuccess() && $recyclebinId > 0)
		{
			self::addMembersToIndex($recyclebinId, $taskId, $additionalData['MEMBERS'] ?? []);
		}

		self::addDeletionToLog($taskId);

		// a failed save has been rolled back: the task must not be erased as if it were in the recycle bin
		return $result->isSuccess() ? $recyclebinId : 0;
	}

	private static function addMembersToIndex(int $recyclebinId, int $taskId, array $members): void
	{
		try
		{
			Container::getInstance()
				->get(RecyclebinMemberRepository::class)
				->add($recyclebinId, $taskId, array_column($members, 'USER_ID'))
			;
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);

			self::addMembersToPending($recyclebinId);
		}
	}

	/**
	 * The record would stay out of the index for good: it waits in the queue of the index stepper, which
	 * indexes it later, and until then the record is found by its payload.
	 */
	private static function addMembersToPending(int $recyclebinId): void
	{
		try
		{
			Container::getInstance()
				->get(RecyclebinMemberRepository::class)
				->addPending([$recyclebinId])
			;

			RecyclebinMemberIndexStepper::bindForPending();
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}

	private static function deleteMembersFromIndex(Entity $entity): void
	{
		try
		{
			Container::getInstance()
				->get(RecyclebinMemberRepository::class)
				->deleteByRecyclebinIds([(int)$entity->getId()])
			;
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}

	protected static function addDeletionToLog(int $taskId): void
	{
		$addCommand = (new AddCommand())
			->setField(ActionDictionary::DELETE)
			->setTaskId($taskId)
			->setCreatedDate(new DateTime())
			->setUserId(User::getId());

		try
		{
			$service = ServiceLocator::getInstance()->get('tasks.control.log.task.service');
			$service->add($addCommand);
		}
		catch (Exception|NotFoundExceptionInterface $exception)
		{
			LogFacade::logThrowable($exception);
		}
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function collectAdditionalData(int $taskId): array
	{
		$data = [];

		$task = TaskTable::getByPrimary(
			$taskId,
			[
				'select' => ['*', 'UF_*', 'FLOW_TASK.FLOW_ID'],
			]
		);

		$relationData = self::collectRelationData($taskId);

		$task = $task->fetchObject();

		if ($task)
		{
			$data['TASK'] = $task->toArray();
			$data['TAGS'] = $relationData['TAGS'];
		}

		if (!empty($relationData['SCENARIO']))
		{
			$data['SCENARIO'] = $relationData['SCENARIO'];
		}

		if (!empty($relationData['STAGES']))
		{
			$data['STAGES'] = $relationData['STAGES'];
		}

		if (!empty($relationData['MEMBERS']))
		{
			$data['MEMBERS'] = $relationData['MEMBERS'];
		}

		if (!empty($relationData['DEPENDENCE_TASK']))
		{
			$data['DEPENDENCE_TASK'] = $relationData['DEPENDENCE_TASK'];
		}

		if (!empty($relationData['DEPENDENCE_ON']))
		{
			$data['DEPENDENCE_ON'] = $relationData['DEPENDENCE_ON'];
		}

		$data['REMINDERS'] = Container::getInstance()
			->getReminderRepository()
			->getAggregatesByTaskId($taskId)
		;

		$res = CTaskTemplates::GetList([], ['TASK_ID' => $taskId], [], [], ['ID']);
		while ($row = $res->Fetch())
		{
			$data['TEMPLATES'][] = $row['ID'];
		}

		$tree = Dependence::getSubTree($taskId);
		$subtasks = $tree->find(['__PARENT_ID' => $taskId])->getData();

		$subtaskIds = [];
		foreach ($subtasks as $relations)
		{
			$id = (int)$relations['__ID'];
			if ($id > 0)
			{
				$subtaskIds[] = $id;
			}
		}

		$data['SUBTASK_IDS'] = array_unique($subtaskIds);

		$regularParams = RegularParametersTable::getByTaskId($taskId);
		if ($data['TASK']['IS_REGULAR'] && !is_null($regularParams))
		{
			$data['REGULAR_PARAMS'] = $regularParams->getRegularParameters();
		}

		if ($task?->getFlowId() > 0)
		{
			$data['FLOW'] = ['ID' => $task->getFlowId()];
		}

		if (Loader::includeModule('crm'))
		{
			$needActivityFields = [
				'OWNER_ID',
				'OWNER_TYPE_ID',
				'TYPE_ID',
				'PROVIDER_ID',
				'PROVIDER_TYPE_ID',
				'PROVIDER_GROUP_ID',
				'CALENDAR_EVENT_ID',
				'PARENT_ID',
				'THREAD_ID',
				'ASSOCIATED_ENTITY_ID',
				'SUBJECT',
				'CREATED',
				'LAST_UPDATED',
				'START_TIME',
				'END_TIME',
				'DEADLINE',
				'COMPLETED',
				'STATUS',
				'RESPONSIBLE_ID',
				'PRIORITY',
				'NOTIFY_TYPE',
				'NOTIFY_VALUE',
				'DESCRIPTION',
				'DESCRIPTION_TYPE',
				'ORIGINATOR_ID',
			];

			$res = CCrmActivity::GetList([], [
				'TYPE_ID' => CCrmActivityType::Task,
				'ASSOCIATED_ENTITY_ID' => $taskId,
			]);

			while ($a = $res->Fetch())
			{
				$activity = [];
				foreach ($needActivityFields as $fieldCode)
				{
					$activity[$fieldCode] = $a[$fieldCode];
				}

				$data['ACTIVITIES'][] = $activity;
			}
		}
		return $data;
	}

	/**
	 * Collects tags, scenario, stages, members and dependencies in a single query via UNION ALL.
	 * Scenario and member type use separate columns: MySQL cannot merge columns of different collations in a UNION.
	 *
	 * @param int $taskId
	 * @return array
	 */
	private static function collectRelationData(int $taskId): array
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$tagTable = $sqlHelper->quote(TaskTagTable::getTableName());
		$scenarioTable = $sqlHelper->quote(ScenarioTable::getTableName());
		$stageTable = $sqlHelper->quote(TaskStageTable::getTableName());
		$memberTable = $sqlHelper->quote(MemberTable::getTableName());
		$dependenceTable = $sqlHelper->quote('b_tasks_dependence');

		$taskIdField = $sqlHelper->quote('TASK_ID');
		$tagIdField = $sqlHelper->quote('TAG_ID');
		$scenarioField = $sqlHelper->quote('SCENARIO');
		$stageIdField = $sqlHelper->quote('STAGE_ID');
		$userIdField = $sqlHelper->quote('USER_ID');
		$typeField = $sqlHelper->quote('TYPE');
		$dependsOnIdField = $sqlHelper->quote('DEPENDS_ON_ID');

		$sectionAlias = $sqlHelper->quote('SECTION');
		$relatedIdAlias = $sqlHelper->quote('RELATED_ID');
		$scenarioValueAlias = $sqlHelper->quote('SCENARIO_VALUE');
		$memberTypeAlias = $sqlHelper->quote('MEMBER_TYPE');

		$sql = "
			SELECT 'TAGS' AS {$sectionAlias}, {$tagIdField} AS {$relatedIdAlias},
				NULL AS {$scenarioValueAlias}, NULL AS {$memberTypeAlias}
			FROM {$tagTable}
			WHERE {$taskIdField} = {$taskId}
			UNION ALL
			SELECT 'SCENARIO' AS {$sectionAlias}, NULL AS {$relatedIdAlias},
				{$scenarioField} AS {$scenarioValueAlias}, NULL AS {$memberTypeAlias}
			FROM {$scenarioTable}
			WHERE {$taskIdField} = {$taskId}
			UNION ALL
			SELECT 'STAGES' AS {$sectionAlias}, {$stageIdField} AS {$relatedIdAlias},
				NULL AS {$scenarioValueAlias}, NULL AS {$memberTypeAlias}
			FROM {$stageTable}
			WHERE {$taskIdField} = {$taskId}
			UNION ALL
			SELECT 'MEMBERS' AS {$sectionAlias}, {$userIdField} AS {$relatedIdAlias},
				NULL AS {$scenarioValueAlias}, {$typeField} AS {$memberTypeAlias}
			FROM {$memberTable}
			WHERE {$taskIdField} = {$taskId} AND {$typeField} IN ('O', 'R', 'A', 'U')
			UNION ALL
			SELECT 'DEPENDENCE_TASK' AS {$sectionAlias}, {$dependsOnIdField} AS {$relatedIdAlias},
				NULL AS {$scenarioValueAlias}, NULL AS {$memberTypeAlias}
			FROM {$dependenceTable}
			WHERE {$taskIdField} = {$taskId}
			UNION ALL
			SELECT 'DEPENDENCE_ON' AS {$sectionAlias}, {$taskIdField} AS {$relatedIdAlias},
				NULL AS {$scenarioValueAlias}, NULL AS {$memberTypeAlias}
			FROM {$dependenceTable}
			WHERE {$dependsOnIdField} = {$taskId}
		";

		$res = $connection->query($sql);
		$relations = [
			'TAGS' => [],
			'SCENARIO' => [],
			'STAGES' => [],
			'MEMBERS' => [],
			'DEPENDENCE_TASK' => [],
			'DEPENDENCE_ON' => [],
		];

		while ($row = $res->fetch())
		{
			$section = (string)($row['SECTION'] ?? '');
			$relatedId = $row['RELATED_ID'] ?? null;
			$scenarioValue = $row['SCENARIO_VALUE'] ?? null;
			$memberType = $row['MEMBER_TYPE'] ?? null;

			switch ($section)
			{
				case 'TAGS':
					if ($relatedId !== null)
					{
						$relations['TAGS'][] = (int)$relatedId;
					}
					break;

				case 'SCENARIO':
					if ($scenarioValue !== null)
					{
						$relations['SCENARIO'][] = (string)$scenarioValue;
					}
					break;

				case 'STAGES':
					if ($relatedId !== null)
					{
						$relations['STAGES'][] = [
							'STAGE_ID' => $relatedId,
						];
					}
					break;

				case 'MEMBERS':
					if ($relatedId !== null && $memberType !== null)
					{
						$relations['MEMBERS'][] = [
							'USER_ID' => $relatedId,
							'TYPE' => (string)$memberType,
						];
					}
					break;

				case 'DEPENDENCE_TASK':
					if ($relatedId !== null)
					{
						$relations['DEPENDENCE_TASK'][] = [
							'DEPENDS_ON_ID' => $relatedId,
						];
					}
					break;

				case 'DEPENDENCE_ON':
					if ($relatedId !== null)
					{
						$relations['DEPENDENCE_ON'][] = [
							'TASK_ID' => $relatedId,
						];
					}
					break;
			}
		}

		return $relations;
	}

	public static function moveFromRecyclebin(Entity $entity): Result|bool
	{
		if (!Bitrix24::checkFeatureEnabled(FeatureDictionary::TASK_RECYCLE_BIN_RESTORE))
		{
			$restricted = new Result();
			$restricted->addError(new Error(Loc::getMessage('TASKS_RECYCLEBIN_RESTORE_RESTRICTED')));

			return $restricted;
		}

		$result = new Result();

		$taskId = $entity->getEntityId();
		$taskData = $entity->getData();

		try
		{
			$cache = Cache::createInstance();
			$cache->clean(CacheConfig::UNIQUE_CODE, CacheConfig::DIRECTORY);
		}
		catch (Exception $e)
		{
			$result->addError(new Error($e->getMessage(), $e->getCode()));
		}

		try
		{
			if (!$taskData)
			{
				return false;
			}

			if (TaskIdCollision::detected($taskId, self::extractTaskSnapshot($entity)))
			{
				self::logIdCollision($taskId, 'restore');

				$result->addError(
					new Error(Loc::getMessage('TASKS_RECYCLEBIN_TASK_ID_TAKEN'), 'TASK_ID_TAKEN'),
				);

				return $result;
			}

			self::checkTaskShouldCreateTaskChat($taskId, $entity);

			// we should to restore task first
			$taskRestored = false;
			foreach ($taskData as $key => $value)
			{
				if ($value['ACTION'] !== 'TASK')
				{
					continue;
				}

				$restore = self::restoreAdditionalData($taskId, $value);

				if (!$restore->isSuccess())
				{
					return false;
				}
				unset($taskData[$key]);
				$taskRestored = true;
			}

			if (!$taskRestored)
			{
				return false;
			}

			foreach ($taskData as $value)
			{
				$restore = self::restoreAdditionalData($taskId, $value);
				if (!$restore->isSuccess())
				{
					$result->addErrors($restore->getErrors());
				}
			}

			$task = CTaskItem::getInstance($taskId, User::getAdminId());
			$task->update([], [
				'FORCE_RECOUNT_COUNTER' => 'Y',
				'PIN_IN_STAGE' => false,
			]);

			$logFields = [
				"TASK_ID" => $taskId,
				"USER_ID" => User::getId(),
				"CREATED_DATE" => new DateTime(),
				"FIELD" => ActionDictionary::RENEW,
			];

			$log = new CTaskLog();
			$log->Add($logFields);

			if (FormV2Feature::isOn())
			{
				self::restoreTaskChatMembers($taskId);

				// this event will up task's chat
				Container::getInstance()->getEventDispatcher()::dispatch(
					new OnTaskRestoredEvent(
						task: new V2Entity\Task(id: $taskId, title: $task['TITLE']),
						triggeredBy: new V2Entity\User(id: User::getId())
					)
				);
			}

			Counter\CounterService::addEvent(
				Counter\Event\EventDictionary::EVENT_AFTER_TASK_RESTORE,
				$task->getData(
					returnEscapedData: false,
					bCheckPermissions: false,
				)
			);

			Integration\SocialNetwork\Log::showLogByTaskId($taskId);
			ItemTable::activateBySourceId($taskId);
			(new TimeLineManager($taskId, User::getId()))->onTaskCreated(true)->save();
		}
		catch (Exception $e)
		{
			AddMessage2Log('Tasks RecycleBin: '
				. $e->getMessage()
				. '. TaskId: '
				. $taskId
				. '. Data: '
				. var_export($taskData, true), 'tasks');
			return false;
		}

		if ($result->isSuccess())
		{
			self::deleteMembersFromIndex($entity);
		}

		return $result;
	}

	private static function checkTaskShouldCreateTaskChat(int $taskId, Entity $entity): void
	{
		if (!FormV2Feature::isOn())
		{
			return;
		}

		$chat = Container::getInstance()->getChatRepository()->getByTaskId($taskId);

		if ($chat?->getId() === null)
		{
			$task = new V2Entity\Task(
				id: $taskId,
				title: $entity->getTitle(),
				creator: new V2Entity\User(id: User::getId()),
			);

			Container::getInstance()
				->getEgressController()
				->createChatForRestoringTask($task)
			;
		}
	}

	/**
	 * Restores entity from recycle bin
	 */
	private static function restoreAdditionalData(int $taskId, $value): Result
	{
		$data = unserialize(
			$value['DATA'],
			[
				'allowed_classes' => [
					'Bitrix\Tasks\Util\Type\DateTime',
					'Bitrix\Main\Type\DateTime',
					'Bitrix\Main\Type\Date',
					'DateTime',
				],
			],
		);
		$action = $value['ACTION'];

		$result = new Result();

		try
		{
			$map = [
				'MEMBERS' => [
					'VALUE' => 'TASK_ID',
					'CLASS' => CTaskMembers::class,
				],
				'DEPENDENCE_TASK' => [
					'VALUE' => 'TASK_ID',
					'CLASS' => CTaskDependence::class,
				],
				'DEPENDENCE_ON' => [
					'VALUE' => 'DEPENDS_ON_ID',
					'CLASS' => CTaskDependence::class,
				],
			];

			switch ($action)
			{
				case 'TASK':
					$cachedTask = TaskRegistry::getInstance()->get($taskId);
					static::insert($data);
					if (
						is_array($cachedTask)
						&& (!array_key_exists('CREATED_BY', $cachedTask) || !array_key_exists('RESPONSIBLE_ID', $cachedTask))
					)
					{
						TaskRegistry::getInstance()->drop($taskId);
					}
					break;
				case 'STAGES':
					foreach ($data as $value)
					{
						if (StagesTable::getById($value['STAGE_ID'])->fetch())
						{
							StagesTable::pinInTheStage($taskId, $value['STAGE_ID']);
						}
						else
						{
							StagesTable::pinInStage($taskId);
						}
					}
					break;

				case 'MEMBERS':
				case 'DEPENDENCE_ON':
				case 'DEPENDENCE_TASK':
					foreach ($data as $value)
					{
						$currentMap = $map[$action];

						if ($currentMap['VALUE'])
						{
							$value[$currentMap['VALUE']] = $taskId;
						}

						$class = new $currentMap['CLASS'];
						$class->Add($value);
					}
					break;
				case 'REMINDERS':
					Container::getInstance()->getReminderRepository()->restoreAggregates($taskId, $data);
					break;

				case 'ACTIVITIES':
					if (CModule::IncludeModule('crm'))
					{
						foreach ($data as $value)
						{
							CCrmActivity::Add($value);
						}
					}
					break;

				case 'TEMPLATES':
					$connection = Application::getConnection();

					foreach ($data as $templateId)
					{
						$connection->queryExecute('UPDATE b_tasks_template SET TASK_ID = '
							. $taskId
							. ' WHERE ID = '
							. $templateId);
					}

					break;

				case 'PARENT_DEPENDENCIES':
					$parentId = $data['PARENT_ID'];
					$connection = Application::getConnection();

					foreach ($data['SUBTASKS'] as $subTaskId)
					{
						$filter = [
							'ID' => $subTaskId,
							'PARENT_ID' => $parentId,
						];

						if (CTasks::GetList([], $filter, ['ID'])->Fetch())
						{
							$connection->queryExecute('UPDATE b_tasks SET PARENT_ID = '
								. $taskId
								. ' WHERE ID = '
								. $subTaskId);
							Dependence::attach($subTaskId, $taskId);
						}
					}

					if ($parentId && CTasks::GetList([], ['ID' => $parentId], ['ID'])->Fetch())
					{
						Dependence::attach($taskId, $parentId);
					}
					break;

				case 'TAGS':
					$tagService = new Tag();
					$tagService->linkTags($taskId, $data);
					break;

				case 'SCENARIO':
					$scenarioService = Container::getInstance()->getScenarioService();
					$scenarioService->save($taskId, $data);

					break;

				case 'SUBTASK_IDS':
					$subtaskIds = array_map('intval', $data);

					if (empty($subtaskIds))
					{
						break;
					}

					$registry = TaskRegistry::getInstance();
					$registry->load($subtaskIds);

					foreach ($subtaskIds as $subtaskId)
					{
						$task = $registry->get($subtaskId);
						if (is_null($task))
						{
							continue;
						}

						$subResult = Dependence::attach($subtaskId, $taskId);
						if (!$subResult->isSuccess())
						{
							continue;
						}

						TaskTable::update($subtaskId, [
							'PARENT_ID' => $taskId,
						]);
					}
					break;

				case 'REGULAR_PARAMS':
					(new RegularityService(new TaskRepository($taskId)))->setRegularity($data);
					break;

				case 'FLOW':
					FlowTaskTable::insertIgnore($data['ID'], $taskId);
			}
		}
		catch (Exception $e)
		{
			$result->addError(new Error($e->getMessage(), $e->getCode()));
		}

		return $result;
	}

	/**
	 * Removes entity from recycle bin
	 */
	public static function removeFromRecyclebin(Entity $entity, array $params = []): Result
	{
		global $USER_FIELD_MANAGER;

		$result = new Result;

		$taskId = $entity->getEntityId();
		$taskData = self::extractTaskSnapshot($entity);

		try
		{
			if (TaskIdCollision::detected($taskId, $taskData))
			{
				self::logIdCollision($taskId, 'purge');
				self::deleteForumTopic($taskData);

				return $result;
			}

			$tablesToClear = [
				ViewedTable::class => ['TASK_ID', 'USER_ID'],
				ParameterTable::class => ['ID'],
				SearchIndexTable::class => ['ID'],
			];

			CTaskFiles::DeleteByTaskID($taskId);
			CTaskTags::DeleteByTaskID($taskId);
			CTaskReminders::DeleteByTaskID($taskId);
			FavoriteTable::deleteByTaskId($taskId, ['LOW_LEVEL' => true]);
			SortingTable::deleteByTaskId($taskId);
			UserOption::deleteByTaskId($taskId);
			Container::getInstance()->getTaskStageRepository()->deleteByTaskId($taskId);
			TaskCheckListFacade::deleteByEntityIdOnLowLevel($taskId);
			Container::getInstance()->getCheckListTaskLinkRepository()->deleteBySourceTaskId($taskId);

			foreach ($tablesToClear as $table => $select)
			{
				/** @var \Bitrix\Main\ORM\Query\Result $tableResult */
				/** @var DataManager $table */
				$tableResult = $table::getList([
					"select" => $select,
					"filter" => [
						"=TASK_ID" => $taskId,
					],
				]);

				while ($item = $tableResult->fetch())
				{
					$table::delete($item);
				}
			}

			if ($taskData)
			{
				Integration\Forum\Task\Topic::delete($taskData["FORUM_TOPIC_ID"]);
			}

			Integration\IM\Internals\LinkTask::delete($taskId);

			$USER_FIELD_MANAGER->Delete('TASKS_TASK', $taskId);

			ItemTable::deleteBySourceId($taskId);

			TaskTable::delete($taskId);

			Container::getInstance()->get(Chat::class)->deleteChatByTaskId($taskId);

			Integration\SocialNetwork\Log::deleteLogByTaskId($taskId);
		}
		catch (Exception $e)
		{
			$result->addError(new Error($e->getMessage(), $e->getCode()));
		}

		return $result;
	}

	/**
	 * The members leave the index only with the record: a record the recycle bin has failed to delete keeps
	 * the deleted task of its members.
	 */
	public static function onAfterRemoveFromRecyclebin(Entity $entity): void
	{
		self::deleteMembersFromIndex($entity);
	}

	public static function getNotifyMessages(): array
	{
		return [
			'NOTIFY' => [
				'RESTORE' => Loc::getMessage('TASKS_RECYCLEBIN_RESTORE_MESSAGE'),
				'REMOVE' => Loc::getMessage('TASKS_RECYCLEBIN_REMOVE_MESSAGE'),
			],
			'CONFIRM' => [
				'RESTORE' => Loc::getMessage('TASKS_RECYCLEBIN_RESTORE_CONFIRM'),
				'REMOVE' => Loc::getMessage('TASKS_RECYCLEBIN_REMOVE_CONFIRM'),
			],
		];
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getAdditionalData(): array
	{
		return [
			'LIMIT_DATA' => [
				'RESTORE' => [
					'DISABLE' => !Bitrix24::checkFeatureEnabled(FeatureDictionary::TASK_RECYCLE_BIN_RESTORE),
					'FEATURE_ID' => FeatureDictionary::TASK_RECYCLE_BIN_RESTORE,
					'SLIDER_CODE' => 'limit_tasks_recycle_bin_restore',
				],
			],
		];
	}

	/**
	 * Checks if tasks are in the recycle bin.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function isInTheRecycleBin(array $taskIds): array
	{
		$resultMap = [];

		foreach ($taskIds as $taskId)
		{
			$resultMap[$taskId] = false;
		}

		$queryObject = RecyclebinTable::getList([
			'select' => ['ENTITY_ID'],
			'filter' => [
				'=MODULE_ID' => 'tasks',
				'=ENTITY_TYPE' => Manager::TASKS_RECYCLEBIN_ENTITY,
				'=ENTITY_ID' => $taskIds,
			],
		]);
		while ($data = $queryObject->fetch())
		{
			$resultMap[$data['ENTITY_ID']] = true;
		}

		return $resultMap;
	}

	public static function getDeleteMessage(int $userId = 0): string
	{
		return Loc::getMessage('TASKS_RECYCLEBIN_TASK_MOVED_TO_RECYCLEBIN', [
			'#RECYCLEBIN_URL#' => str_replace('#user_id#', $userId, RouteDictionary::PATH_TO_RECYCLEBIN),
		]);
	}

	/**
	 * @deprecated and will be removed since recyclebin 23.0.0
	 * @throws NotImplementedException
	 */
	public static function previewFromRecyclebin(Entity $entity): void
	{
		throw new NotImplementedException("Coming soon...");
	}

	private static function insert(array $data): void
	{
		$fields = TaskTable::getEntity()->getFields();
		$id = 0;
		$siteId = SITE_ID;
		$insertData = [];
		foreach ($data as $field => $value)
		{
			if (!array_key_exists($field, $fields))
			{
				continue;
			}
			if ($field === 'ID')
			{
				$id = (int)$value;
				continue;
			}
			if ($field === 'SITE_ID')
			{
				$siteId = $value;
			}
			if ($fields[$field] instanceof DateTimeField && is_numeric($value))
			{
				$insertData[$field] = DateTime::createFromTimestampGmt($value);
			}
			else
			{
				$insertData[$field] = $value;
			}
		}
		if (!$id)
		{
			return;
		}
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$sql = $helper->getInsertIgnore(TaskTable::getTableName(), ' (ID, SITE_ID)', " VALUES ({$id}, '{$siteId}')");
		$connection->queryExecute($sql);
		$taskObject = TaskTable::getByPrimary($id)->fetchObject();
		if (!$taskObject)
		{
			return;
		}
		$driver = Driver::getInstance();
		$userFieldManager = $driver->getUserFieldManager();
		$attachedObjects = $userFieldManager->getAttachedObjectByEntity(
			'TASKS_TASK',
			$id,
			UserField::getMainSysUFCode()
		);
		$ids = array_map(static function($el): int {
			return $el->getId();
		}, $attachedObjects);
		$insertData[UserField::getMainSysUFCode()] = $ids;
		foreach ($insertData as $field => $value)
		{
			$taskObject->set($field, $value);
		}
		try
		{
			$taskObject->save();
		}
		catch (Exception $e)
		{
			Container::getInstance()
				->getLogger()
				->logError($e);
		}
	}

	private static function extractTaskSnapshot(Entity $entity): ?array
	{
		$snapshot = null;

		foreach ($entity->getData() as $data)
		{
			if (
				is_array($data)
				&& array_key_exists('ACTION', $data)
				&& $data['ACTION'] === 'TASK'
			)
			{
				$snapshot = unserialize($data['DATA'], [
					'allowed_classes' => [
						'Bitrix\Tasks\Util\Type\DateTime',
						'Bitrix\Main\Type\DateTime',
						'DateTime',
					],
				]);
			}
		}

		return is_array($snapshot) ? $snapshot : null;
	}

	/**
	 * The topic is addressed by FORUM_TOPIC_ID of the snapshot, so it is removed even when the task number
	 * has been taken by another task. The purge must report success, otherwise the recycle bin record stays
	 * forever, hence the swallowed exception.
	 */
	private static function deleteForumTopic(?array $taskData): void
	{
		if (!$taskData)
		{
			return;
		}

		try
		{
			Integration\Forum\Task\Topic::delete($taskData['FORUM_TOPIC_ID']);
		}
		catch (Exception $e)
		{
			LogFacade::logThrowable($e);
		}
	}

	private static function logIdCollision(int $taskId, string $operation): void
	{
		LogFacade::log(
			'Tasks RecycleBin: task ' . $taskId . ' in the bin is not the task holding this id now, '
			. $operation
			. ' skipped',
		);
	}

	private static function restoreTaskChatMembers(int $taskId): void
	{
		try
		{
			$taskEntity = Container::getInstance()->getTaskRepository()->getById($taskId);
			if ($taskEntity === null || $taskEntity->chatId <= 0)
			{
				return;
			}

			Container::getInstance()->getChatIntegration()->updateParentChat($taskEntity);

			$members = $taskEntity->getMembers();

			if (!$members->isEmpty())
			{
				Container::getInstance()->getChatIntegration()->addChatMembers(
					task: $taskEntity,
					membersToAdd: $members->getIdList(),
				);
			}
		}
		catch (Exception $e)
		{
			Container::getInstance()
				->getLogger()
				->logError($e);
		}
	}
}
