<?php /** @noinspection PhpFullyQualifiedNameUsageInspection */

namespace Bitrix\Rpa\Integration\Bizproc;

use Bitrix\Bizproc;
use Bitrix\Bizproc\Automation\Helper;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main;
use Bitrix\Rpa\Components\Base;
use Bitrix\Rpa\Driver;
use Bitrix\Rpa\Model\Item;

class TaskManager
{
	public const TASKS_FILTER_FIELD = 'tasks';
	public const TASKS_FILTER_HAS_TASKS_VALUE = 'has_tasks';
	public const TASKS_FILTER_NO_TASKS_VALUE = 'no_tasks';

	private const TOTAL_COUNTER_CACHE_ID_PREFIX = 'rpa_tasks_cnt_';
	// a task whose document is not resolved does not reach rpa, so the cache must not live long
	private const TOTAL_COUNTER_CACHE_TTL = 3600;

	public function __construct()
	{
		if (!Main\Loader::includeModule('bizproc'))
		{
			throw new Main\InvalidOperationException('Unresolved dependency. Bizproc module needed');
		}
	}

	public function onItemStageUpdate(Item $item, int $stageId, int $userId): bool
	{
		$tasks = $this->getIncompleteItemTasks($item, $userId);

		$errors = [];
		foreach ($tasks as $task)
		{
			\CBPDocument::sendExternalEvent(
				$task['WORKFLOW_ID'],
				$task['ACTIVITY_NAME'],
				[
					'USER_ID' => $userId,
					'onStageUpdate' => true,
					'stageId' => $stageId
				],
				$errors
			);
		}

		return (!empty($errors) && reset($errors)['code'] === \CBPRuntime::EXCEPTION_CODE_INSTANCE_TERMINATED);
	}

	public function getItemTaskParticipants(Item $item, int $taskUserStatus = null): array
	{
		$taskUserStatus = $taskUserStatus ?? \CBPTaskUserStatus::Waiting;

		$documentId = Document\Item::makeComplexId($item->getType()->getId(), $item->getId());
		$instanceIds = WorkflowInstanceTable::getIdsByDocument($documentId);
		$workflowId = reset($instanceIds);

		return $workflowId ? \CBPTaskService::getWorkflowParticipants($workflowId, $taskUserStatus) : [];
	}

	public function getItemFaces(int $typeId, int $itemId): array
	{
		$result = [
			'completed' => [],
			'running' => [],
			'all' => [],
		];

		$documentId = Document\Item::makeComplexId($typeId, $itemId);
		$workflowIds = WorkflowStateTable::getIdsByDocument($documentId);

		if (!$workflowIds)
		{
			return $result;
		}

		$ids = [];
		$taskIterator = \CBPTaskService::GetList(
			['MODIFIED' => 'DESC'],
			['@WORKFLOW_ID' => $workflowIds],
			false,
			['nTopCount' => 50],
			['ID']
		);

		while ($task = $taskIterator->fetch())
		{
			$ids[] = $task['ID'];
		}

		if (!$ids)
		{
			return $result;
		}

		$taskUsers = \CBPTaskService::getTaskUsers($ids);
		$taskUsers = array_values($taskUsers);
		$taskUsers = count($taskUsers) > 1 ? array_merge(...$taskUsers) : reset($taskUsers);

		if ($taskUsers)
		{
			foreach ($taskUsers as $user)
			{
				if ($user['STATUS'] === \CBPTaskUserStatus::Waiting)
				{
					$result['running'][] = (int)$user['USER_ID'];
				}
				else
				{
					$result['completed'][] = (int)$user['USER_ID'];
				}
			}
		}

		$result['completed'] = array_unique($result['completed']);
		$result['running'] = array_unique($result['running']);
		$result['all'] = array_unique(array_merge($result['completed'], $result['running']));

		return $result;
	}


	public function getIncompleteItemTasks(Item $item, int $userId = null): array
	{
		$itemId = $item->getId() ?: 0;
		$documentId = Document\Item::makeComplexId($item->getType()->getId(), $itemId);
		$instanceIds = WorkflowInstanceTable::getIdsByDocument($documentId);
		if (empty($instanceIds))
		{
			return [];
		}

		$workflowId = reset($instanceIds);
		$filter = [
			'WORKFLOW_ID' => $workflowId,
			'USER_STATUS' => \CBPTaskUserStatus::Waiting,
		];

		if ($userId)
		{
			$filter['USER_ID'] = $userId;
		}

		$tasksIterator = \CBPTaskService::GetList([], $filter, false, false,
			['ID', 'USER_ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'NAME', 'DESCRIPTION', 'PARAMETERS']
		);

		$tasks = [];
		$taskUsers = [];

		while ($row = $tasksIterator->fetch())
		{
			if (!isset($taskUsers[$row['ID']]))
			{
				$taskUsers[$row['ID']] = [];
			}
			$taskUsers[$row['ID']][] = (int) $row['USER_ID'];
			$tasks[$row['ID']] = $row;
		}

		foreach ($taskUsers as $taskId => $users)
		{
			$tasks[$taskId]['USER_ID'] = $users[0];
			if (in_array($userId, $users))
			{
				$tasks[$taskId]['USER_ID'] = $userId;
			}
			$tasks[$taskId]['USERS'] = $users;
		}

		return array_values($tasks);
	}

	public function getTaskById(int $taskId): ?array
	{
		$task = \CBPTaskService::GetList(
			[], ['ID' => $taskId], false, false,
			['ID', 'USER_ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'NAME', 'DESCRIPTION', 'PARAMETERS']
		)->fetch();
		if ($task)
		{
			$taskUsers = $this->getTaskUsers($taskId);
			$task['USERS'] = array_column($taskUsers, 'id');
			$task['INCOMPLETE_USERS'] = array_filter(array_map(
				function ($user)
				{
					return ($user['status'] === \CBPTaskUserStatus::Waiting) ? $user['id'] : null;
				},
				$taskUsers
			));

			return $task;
		}

		return null;
	}

	public function getTaskUsers(int $taskId): array
	{
		$result = [];
		$taskUsers = \CBPTaskService::getTaskUsers($taskId)[$taskId];
		if ($taskUsers)
		{
			foreach ($taskUsers as $user)
			{
				$result[] = [
					'id' => (int) $user['USER_ID'],
					'status' => (int) $user['STATUS'],
				];
			}
		}
		return $result;
	}

	public function countTypeStageRobots(int $typeId, int $stageId): int
	{
		$documentType = Document\Item::makeComplexType($typeId);
		$template = new Bizproc\Automation\Engine\Template($documentType, $stageId);
		return count($template->getRobots());
	}

	public function getTypeStageTasks(int $typeId, int $stageId): array
	{
		$documentType = Document\Item::makeComplexType($typeId);
		$template = new Bizproc\Automation\Engine\Template($documentType, $stageId);
		$robots = $template->getRobots();

		$tasks = [];

		foreach ($robots as $robot)
		{
			if ($this->isTaskRobot($robot))
			{
				$robotData = $robot->toArray();
				$tasks[] = [
					'title' => $robotData['Properties']['Name'],
					'robotType' => $robotData['Type'],
					'robotName' => $robotData['Name'],
					'canAppendResponsibles' => !(
						$robotData['Type'] === 'RpaApproveActivity'
						&&
						$robotData['Properties']['ResponsibleType'] === 'heads'
					),
					'users' => $this->prepareUsers($documentType, $robotData['Properties']['Responsible'])
				];
			}
		}
		return $tasks;
	}

	public function getUserIncompleteTasksByType(array $typeIds = [], int $userId = null): array
	{
		if ($userId === null)
		{
			$userId = Main\Engine\CurrentUser::get()->getId();
		}

		//todo filter by type ids, not all instances for module
		$typeInstanceIds = [];
		$instanceIds = [];
		$moduleInstances = WorkflowInstanceTable::getList([
			'select' => [
				'ID', 'DOCUMENT_ID',
			],
			'filter' => [
				'=MODULE_ID' => Driver::MODULE_ID,
				'=ENTITY' => Document\Item::class,
			],
		]);
		while($moduleInstance = $moduleInstances->fetch())
		{
			$instanceTypeId = Document\Item::getDocumentTypeId($moduleInstance['DOCUMENT_ID']);
			if(empty($typeIds) || in_array($instanceTypeId, $typeIds))
			{
				$instanceIds[] = $moduleInstance['ID'];
				$typeInstanceIds[$moduleInstance['ID']] = $instanceTypeId;
			}
		}

		$tasksIterator = \CBPTaskService::GetList([], [
			'WORKFLOW_ID' => $instanceIds,
			'USER_ID' => $userId,
			'USER_STATUS' => \CBPTaskUserStatus::Waiting,
		]
		);

		$tasks = [];
		while ($row = $tasksIterator->fetch())
		{
			if (isset($typeInstanceIds[$row['WORKFLOW_ID']]))
			{
				$tasks[$typeInstanceIds[$row['WORKFLOW_ID']]][$row['ID']] = $row;
			}
		}
		return $tasks;
	}

	public function getUserIncompleteTasksForType(int $typeId, int $userId = null): array
	{
		$tasks = $this->getUserIncompleteTasksByType([$typeId], $userId);
		if(isset($tasks[$typeId]) && is_array($tasks[$typeId]))
		{
			return $tasks[$typeId];
		}

		return [];
	}

	public function getUserTotalIncompleteCounter(int $userId = null): int
	{
		if ($userId === null)
		{
			$userId = Main\Engine\CurrentUser::get()->getId();
		}

		$userId = (int)$userId;
		$cache = Main\Application::getInstance()->getManagedCache();
		$cacheId = self::TOTAL_COUNTER_CACHE_ID_PREFIX . $userId;
		if ($cache->read(self::TOTAL_COUNTER_CACHE_TTL, $cacheId))
		{
			$cnt = (int)$cache->get($cacheId);
		}
		else
		{
			$cnt = $this->countUserIncompleteTasks($userId);
			$cache->set($cacheId, $cnt);
		}

		$currentCounter = (int)\CUserCounter::GetValue($userId, 'rpa_tasks', '**');
		if ($currentCounter !== $cnt)
		{
			\CUserCounter::Set($userId, 'rpa_tasks', $cnt, '**');
		}

		return $cnt;
	}

	/**
	 * Drops the cached total counters of the users; the cache of bizproc counters is dropped on a change of any task,
	 * so rpa keeps its own one, dropped on changes of rpa tasks only.
	 *
	 * @param array $userIds
	 */
	public static function cleanUserTotalIncompleteCounterCache(array $userIds): void
	{
		$cache = Main\Application::getInstance()->getManagedCache();
		foreach (array_unique(array_map('intval', $userIds)) as $userId)
		{
			$cache->clean(self::TOTAL_COUNTER_CACHE_ID_PREFIX . $userId);
		}
	}

	protected function countUserIncompleteTasks(int $userId): int
	{
		$row = Bizproc\Workflow\Task\TaskTable::query()
			->registerRuntimeField(
				(new Main\ORM\Fields\Relations\Reference(
					'TASK_USER',
					Bizproc\Workflow\Task\TaskUserTable::class,
					Main\ORM\Query\Join::on('this.ID', 'ref.TASK_ID'),
				))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
			)
			->registerRuntimeField(
				(new Main\ORM\Fields\Relations\Reference(
					'INSTANCE',
					WorkflowInstanceTable::class,
					Main\ORM\Query\Join::on('this.WORKFLOW_ID', 'ref.ID'),
				))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
			)
			->registerRuntimeField(new Main\ORM\Fields\ExpressionField('CNT', 'COUNT(1)'))
			->setSelect(['CNT'])
			->where('TASK_USER.STATUS', \CBPTaskUserStatus::Waiting)
			->where('TASK_USER.USER_ID', $userId)
			->where('INSTANCE.MODULE_ID', Driver::MODULE_ID)
			->fetch()
		;

		return (int)($row['CNT'] ?? 0);
	}

	public function getUserItemIncompleteCounter(Item $item, int $userId = null): int
	{
		if ($userId === null)
		{
			$userId = Main\Engine\CurrentUser::get()->getId();
		}

		$itemId = $item->getId() ?: 0;
		$documentId = Document\Item::makeComplexId($item->getType()->getId(), $itemId);
		$instanceIds = WorkflowInstanceTable::getIdsByDocument($documentId);
		if (empty($instanceIds))
		{
			return 0;
		}
		$workflowId = $instanceIds[0];

		return
			Bizproc\Workflow\Task\TaskTable::query()
				->setSelect(['COUNT_TASK'])
				->where([
					['WORKFLOW_ID', $workflowId],
					['TASK_USERS.STATUS', \CBPTaskUserStatus::Waiting],
					['TASK_USERS.USER_ID', $userId]
				])
				->registerRuntimeField(new Main\Entity\ExpressionField('COUNT_TASK', 'COUNT(*)'))
				->fetch()['COUNT_TASK']
			;
	}

	/**
	 * Returns ids of items of the type that have tasks the user has not answered yet (all workflow instances).
	 *
	 * @param int $typeId
	 * @param int $userId
	 * @return int[]
	 */
	public function getUserIncompleteTaskItemIds(int $typeId, int $userId): array
	{
		$rows = $this->fetchIncompleteTaskRows([
			'MODULE_ID' => Driver::MODULE_ID,
			'ENTITY' => Document\Item::class,
			'USER_STATUS' => \CBPTaskUserStatus::Waiting,
			'USER_ID' => $userId,
			// tasks of other processes are not read
			'~DOCUMENT_ID' => $typeId . ':%',
		]);

		$itemIds = [];
		foreach ($rows as $row)
		{
			// the document id is "<typeId>:<itemId>", see Document\Item::makeComplexId()
			[$documentTypeId, $itemId] = array_map('intval', explode(':', (string)$row['DOCUMENT_ID'], 2) + [1 => 0]);
			if ($documentTypeId === $typeId && $itemId > 0)
			{
				$itemIds[$itemId] = $itemId;
			}
		}

		return array_values($itemIds);
	}

	/**
	 * Returns ids of users who have not answered tasks of the item yet (all workflow instances).
	 *
	 * @param Item $item
	 * @return int[]
	 */
	public function getItemIncompleteParticipantIds(Item $item): array
	{
		$rows = $this->fetchIncompleteTaskRows([
			'MODULE_ID' => Driver::MODULE_ID,
			'ENTITY' => Document\Item::class,
			'USER_STATUS' => \CBPTaskUserStatus::Waiting,
			'DOCUMENT_ID' => $item->getType()->getId() . ':' . (int)$item->getId(),
		]);

		$userIds = [];
		foreach ($rows as $row)
		{
			$userId = (int)$row['USER_ID'];
			$userIds[$userId] = $userId;
		}

		return array_values($userIds);
	}

	/**
	 * @param array $filter MODULE_ID, ENTITY, USER_STATUS and either USER_ID with ~DOCUMENT_ID ("<typeId>:%")
	 * or DOCUMENT_ID
	 * @return iterable rows with DOCUMENT_ID ("<typeId>:<itemId>") and USER_ID
	 */
	protected function fetchIncompleteTaskRows(array $filter): iterable
	{
		$tasksIterator = \CBPTaskService::GetList([], $filter, false, false, ['DOCUMENT_ID', 'USER_ID']);
		while ($row = $tasksIterator->fetch())
		{
			yield $row;
		}
	}

	public function onTaskPropertiesChanged(array $documentType, int $templateId, array $robotData): void
	{
		$workflowIds = WorkflowInstanceTable::getIdsByTemplateId($templateId);
		// the task list drops an empty workflow filter and would select tasks of other templates
		if (!$workflowIds)
		{
			return;
		}

		$tasksIterator = \CBPTaskService::GetList([], [
			'@WORKFLOW_ID' => $workflowIds,
			'ACTIVITY_NAME' => $robotData['Name'],
			'ACTIVITY' => $robotData['Type'],
			'STATUS' => 0
		], false, false, ['ID', 'PARAMETERS']);
		$props = $robotData['Properties'];
		while ($task = $tasksIterator->fetch())
		{
			$presentedUsers = \CBPTaskService::getTaskUserIds($task['ID']);
			$users = \CBPHelper::ExtractUsers($props['Responsible'], $task['PARAMETERS']['DOCUMENT_ID']);

			\CBPTaskService::Update($task['ID'], [
				'NAME' => $props['Name'],
				'DESCRIPTION' => $props['Description'],
				'USERS' => array_merge($presentedUsers, $users),
			]);
		}
	}

	public function getTimelineTasks(Item $item, $userId = null): array
	{
		$userId = $userId ?? (int) Main\Engine\CurrentUser::get()->getId();
		$fields = $this->getFieldsForTasks($item);

		return array_map(
			function($task) use ($userId, $fields)
			{
				$fieldsToSet = !empty($task['PARAMETERS']['FIELDS_TO_SET']) ?
					array_values(array_intersect_key($fields, array_flip($task['PARAMETERS']['FIELDS_TO_SET'])))
					: null;

				$taskUserId = (int) $task['USER_ID'];
				$isMine = in_array($userId, $task['USERS']);
				$participantJoint = 'or';
				if ($task['ACTIVITY'] === 'RpaApproveActivity')
				{
					if ($task['PARAMETERS']['APPROVE_TYPE'] == 'queue' || $task['PARAMETERS']['RESPONSIBLE_TYPE'] === 'heads')
					{
						$participantJoint = 'queue';
					}
					elseif ($task['PARAMETERS']['APPROVE_TYPE'] === 'all')
					{
						$participantJoint = 'and';
					}
				}

				$taskUsers = $this->getTaskUsers($task['ID']);

				return [
					'id' => $task['ID'],
					'title' => $task['NAME'],
					'description' => $task['DESCRIPTION'],
					'userId' => $taskUserId,
					'data' => [
						'participantJoint' => $participantJoint,
						'isMine' => $isMine,
						'controls' => $isMine ? \CBPDocument::getTaskControls($task) : null,
						'type' => $task['ACTIVITY'],
						'url' => Driver::getInstance()->getUrlManager()->getTaskIdUrl($task['ID']),
						'fieldsToShow' => null,
						'fieldsToSet' => $fieldsToSet,
						'users' => $taskUsers,
					],
					'itemClassName' => 'BX.Rpa.Timeline.Task',
					'users' => Base::getUsers(array_column($taskUsers, 'id')),
				];
			},
			$this->getIncompleteItemTasks($item)
		);
	}

	private function getFieldsForTasks(Item $item): array
	{
		$fields = [];
		$stage = $item->getStage();
		if($stage)
		{
			foreach ($stage->getUserFieldCollection() as $field)
			{
				$fields[$field->getName()] = $field->getTitle();
			}
		}

		return $fields;
	}

	private function isTaskRobot(Bizproc\Automation\Engine\Robot $robot): bool
	{
		return in_array($robot->getType(), [
			'RpaApproveActivity',
			'RpaMoveActivity',
			'RpaRequestActivity',
			'RpaReviewActivity',
		]);
	}

	private function prepareUsers(array $documentType, $users): array
	{
		return Helper::prepareUserSelectorEntities($documentType, $users);
	}
}
