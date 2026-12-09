<?php

use Bitrix\Main;
use Bitrix\Bizproc;
use Bitrix\Bizproc\Internal\Service\TestRun\TaskEventHandlers;
use Bitrix\Bizproc\Internal\Service\WorkflowState\TasksPresence;

class CBPTaskService extends CBPRuntimeService
{
	const COUNTERS_CACHE_TAG_PREFIX = 'b_bp_tasks_cnt_';
	private const TASK_USER_BATCH_SIZE = 500;

	/** Lengths of the string columns of a task in characters: a longer value is cut as a loose sql_mode does. */
	private const TASK_ROW_LENGTHS = [
		'WORKFLOW_ID' => 32,
		'ACTIVITY' => 128,
		'ACTIVITY_NAME' => 128,
		'NAME' => 255,
		'DOCUMENT_NAME' => 255,
	];

	private const LIST_DEFAULT_SELECT = [
		'ID',
		'WORKFLOW_ID',
		'ACTIVITY',
		'ACTIVITY_NAME',
		'MODIFIED',
		'OVERDUE_DATE',
		'NAME',
		'DESCRIPTION',
		'PARAMETERS',
	];

	/** Raw serialized column: the ORM field of the entity would decode it. */
	private const LIST_RAW_PARAMETERS = 'RAW_PARAMETERS';

	/** Legacy fields of getList: key => [type, ORM path, join of the path]. */
	private const LIST_FIELDS = [
		'ID' => ['int', 'ID', null],
		'WORKFLOW_ID' => ['string', 'WORKFLOW_ID', null],
		'ACTIVITY' => ['string', 'ACTIVITY', null],
		'ACTIVITY_NAME' => ['string', 'ACTIVITY_NAME', null],
		'MODIFIED' => ['datetime', 'MODIFIED', null],
		'CREATED_DATE' => ['datetime', 'CREATED_DATE', null],
		'OVERDUE_DATE' => ['datetime', 'OVERDUE_DATE', null],
		'NAME' => ['string', 'NAME', null],
		'DESCRIPTION' => ['string', 'DESCRIPTION', null],
		'PARAMETERS' => ['string', self::LIST_RAW_PARAMETERS, null],
		'IS_INLINE' => ['string', 'IS_INLINE', null],
		'DELEGATION_TYPE' => ['int', 'DELEGATION_TYPE', null],
		'STATUS' => ['int', 'STATUS', null],
		'DOCUMENT_NAME' => ['string', 'DOCUMENT_NAME', null],
		'USER_ID' => ['int', 'TASK_USER.USER_ID', 'USER'],
		'USER_STATUS' => ['int', 'TASK_USER.STATUS', 'USER'],
		'WORKFLOW_TEMPLATE_ID' => ['int', 'STATE.WORKFLOW_TEMPLATE_ID', 'STATE'],
		'MODULE_ID' => ['string', 'STATE.MODULE_ID', 'STATE'],
		'ENTITY' => ['string', 'STATE.ENTITY', 'STATE'],
		'DOCUMENT_ID' => ['string', 'STATE.DOCUMENT_ID', 'STATE'],
		'WORKFLOW_TEMPLATE_NAME' => ['string', 'TEMPLATE.NAME', 'TEMPLATE'],
		'WORKFLOW_TEMPLATE_TEMPLATE_ID' => ['int', 'STATE.WORKFLOW_TEMPLATE_ID', 'STATE'],
		'WORKFLOW_STATE' => ['string', 'STATE.STATE_TITLE', 'STATE'],
		'WORKFLOW_STARTED' => ['datetime', 'STATE.STARTED', 'STATE'],
		'WORKFLOW_STARTED_BY' => ['int', 'STATE.STARTED_BY', 'STATE'],
	];

	/** Joins of getList => runtime references of the query, all of them INNER as the legacy SQL. */
	private const LIST_JOINS = ['USER' => 'TASK_USER', 'STATE' => 'STATE', 'TEMPLATE' => 'TEMPLATE'];

	private const LIST_AGGREGATES = ['COUNT', 'AVG', 'MIN', 'MAX', 'SUM'];

	/** Legacy filter operation => ORM operator. */
	private const LIST_OPERATORS = [
		'=' => '=',
		'>=' => '>=',
		'>' => '>',
		'<=' => '<=',
		'<' => '<',
	];

	/** Keys of a row of getTaskUsers() => ORM path, in the order of the row. */
	private const TASK_USERS_SELECT = [
		'ID' => 'ID',
		'USER_ID' => 'USER_ID',
		'TASK_ID' => 'TASK_ID',
		'STATUS' => 'STATUS',
		'ORIGINAL_USER_ID' => 'ORIGINAL_USER_ID',
		'DATE_UPDATE' => 'DATE_UPDATE',
		'PERSONAL_PHOTO' => 'USER.PERSONAL_PHOTO',
		'NAME' => 'USER.NAME',
		'LAST_NAME' => 'USER.LAST_NAME',
		'SECOND_NAME' => 'USER.SECOND_NAME',
		'LOGIN' => 'USER.LOGIN',
		'TITLE' => 'USER.TITLE',
	];

	private static $taskUsers = [];
	private static int $listExpressionCounter = 0;

	public function deleteTask($id)
	{
		self::Delete($id);
	}

	public function deleteAllWorkflowTasks($workflowId)
	{
		self::DeleteByWorkflow($workflowId);
	}

	public function markCompleted($taskId, $userId, $status = CBPTaskUserStatus::Ok)
	{
		$taskId = (int)$taskId;
		if ($taskId <= 0)
		{
			throw new Main\ArgumentOutOfRangeException('id', 1);
		}

		$userId = (int)$userId;
		if ($userId <= 0)
		{
			throw new Main\ArgumentOutOfRangeException('userId', 1);
		}

		$status = (int)$status;

		Bizproc\Workflow\Task\TaskUserTable::updateStatus($taskId, [$userId], $status);

		$workflowId = self::getWorkflowIdByTask($taskId);

		self::decrementUserTaskCounter($userId);
		self::onTaskChange(
			$taskId,
			[
				'USERS' => [$userId],
				'USERS_STATUSES' => [$userId => $status],
				'COUNTERS_DECREMENTED' => [$userId],
				'STATUS_NAME' => 'COMPLETED',
				'WORKFLOW_ID' => $workflowId,
			],
			CBPTaskChangedStatus::Update
		);

		Bizproc\Workflow\Entity\WorkflowUserTable::touchAuthor($workflowId);

		foreach (TaskEventHandlers::ofWorkflow('OnTaskMarkCompleted', $workflowId) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$taskId, $userId, $status]);
		}
	}

	/**
	 * @throws Main\ArgumentOutOfRangeException
	 * @throws Main\ArgumentNullException
	 */
	public function markUnCompleted(int $taskId, array $userIds)
	{
		if ($taskId <= 0)
		{
			throw new Main\ArgumentOutOfRangeException('taskId', 1);
		}

		Main\Type\Collection::normalizeArrayValuesByInt($userIds, false);
		if (empty($userIds))
		{
			throw new Main\ArgumentNullException('userIds');
		}

		$status = CBPTaskUserStatus::Waiting;

		Bizproc\Workflow\Task\TaskUserTable::updateStatus($taskId, $userIds, $status);

		$usersStatuses = [];
		foreach ($userIds as $userId)
		{
			self::incrementUserTaskCounter($userId);
			$usersStatuses[$userId] = $status;
		}
		self::onTaskChange(
			$taskId,
			[
				'USERS' => $userIds,
				'USERS_STATUSES' => $usersStatuses,
				'COUNTERS_INCREMENTED' => $userIds,
				'STATUS_NAME' => 'UNCOMPLETED',
			],
			CBPTaskChangedStatus::Update
		);
		foreach (GetModuleEvents('bizproc', 'OnTaskMarkUnCompleted', true) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$taskId, $userIds, $status]);
		}
	}

	public static function getTaskUsers($taskId)
	{
		$taskId = (array)$taskId;
		$taskId = array_map('intval', $taskId);
		$taskId = array_filter($taskId);
		if (count($taskId) < 1)
		{
			throw new Exception("taskId");
		}

		$users = [];
		$idsToRead = [];
		foreach ($taskId as $id)
		{
			if (!isset(self::$taskUsers[$id]))
			{
				$idsToRead[] = $id;
				self::$taskUsers[$id] = [];
			}
			else
			{
				$users[$id] = self::$taskUsers[$id];
			}
		}

		if ($idsToRead)
		{
			$iterator = Bizproc\Workflow\Task\TaskUserTable::query()
				->registerRuntimeField(
					(new Main\ORM\Fields\Relations\Reference(
						'USER',
						Main\UserTable::class,
						Main\ORM\Query\Join::on('this.USER_ID', 'ref.ID'),
					))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
				)
				->setSelect(self::TASK_USERS_SELECT)
				->whereIn('TASK_ID', $idsToRead)
				->setOrder(['DATE_UPDATE' => 'DESC'])
				->exec()
			;

			while ($row = $iterator->fetch())
			{
				$user = [];
				foreach (array_keys(self::TASK_USERS_SELECT) as $key)
				{
					$user[$key] = self::toLegacyValue($row[$key] ?? null);
				}

				$users[$user['TASK_ID']][] = $user;
				self::$taskUsers[$user['TASK_ID']][] = $user;
			}
		}

		return $users;
	}

	public static function getTaskUserIds(int $taskId): array
	{
		$ids = [];
		$taskUsers = static::getTaskUsers($taskId);
		if (isset($taskUsers[$taskId]))
		{
			$ids = array_column($taskUsers[$taskId], 'USER_ID');
		}

		return array_map('intval', $ids);
	}

	/**
	 * @param string $workflowId - Internal workflow id.
	 * @param null|int $userStatus - Filter participants by status.
	 * @return array - User ids array (ex. array(1, 2, 3)).
	 * @throws Exception
	 */
	public static function getWorkflowParticipants($workflowId, $userStatus = null)
	{
		if ($workflowId == '')
		{
			throw new Exception('workflowId');
		}

		$query = self::workflowTaskUsersQuery((string)$workflowId, ['USER_ID']);
		if ($userStatus !== null)
		{
			$query->where('STATUS', (int)$userStatus);
		}

		$users = [];
		$iterator = $query->exec();
		while ($user = $iterator->fetch())
		{
			$users[] = (int)$user['USER_ID'];
		}

		return $users;
	}

	public static function getWorkflowUsers(string $workflowId): array
	{
		$users = [];
		$iteratorOverdueNull = self::workflowTaskUsersQuery($workflowId, ['USER_ID', 'STATUS'])
			->whereNull('TASK.OVERDUE_DATE')
			->exec()
		;
		self::extractUsers($iteratorOverdueNull, $users);

		$now = Main\Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction();
		$iteratorOverdueFuture = self::workflowTaskUsersQuery($workflowId, ['USER_ID', 'STATUS'])
			->where('TASK.OVERDUE_DATE', '>', new Main\DB\SqlExpression($now))
			->exec()
		;
		self::extractUsers($iteratorOverdueFuture, $users);

		return $users;
	}

	/**
	 * Distinct rows of the participants of the tasks of the workflow.
	 */
	private static function workflowTaskUsersQuery(string $workflowId, array $select): Main\ORM\Query\Query
	{
		return Bizproc\Workflow\Task\TaskUserTable::query()
			->registerRuntimeField(
				(new Main\ORM\Fields\Relations\Reference(
					'TASK',
					Bizproc\Workflow\Task\TaskTable::class,
					Main\ORM\Query\Join::on('this.TASK_ID', 'ref.ID'),
				))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
			)
			->setSelect($select)
			->setDistinct()
			->where('TASK.WORKFLOW_ID', $workflowId)
		;
	}

	public static function extractUsers(mixed $usersIterator, array &$users): void
	{
		while ($user = $usersIterator->fetch())
		{
			$userId = (int)$user['USER_ID'];
			$status = (int)$user['STATUS'];

			if (isset($users[$userId]))
			{
				$users[$userId] = min($users[$userId], $status);
				continue;
			}

			$users[$userId] = $status;
		}
	}

	public static function delegateTask($taskId, $fromUserId, $toUserId)
	{
		$taskId = (int)$taskId;
		$fromUserId = (int)$fromUserId;
		$toUserId = (int)$toUserId;

		if (!$taskId || !$fromUserId || !$toUserId)
		{
			return false;
		}

		// check USER_ID (USER_ID must be unique for task)
		$row =
			Bizproc\Workflow\Task\TaskUserTable::query()
				->setSelect(['ID'])
				->where('TASK_ID', $taskId)
				->where('USER_ID', $toUserId)
				->exec()
				->fetch()
		;
		if ($row)
		{
			return false;
		}

		Bizproc\Workflow\Task\TaskUserTable::delegateTask($taskId, $fromUserId, $toUserId);

		self::decrementUserTaskCounter($fromUserId);
		self::incrementUserTaskCounter($toUserId);
		self::onTaskChange(
			$taskId,
			[
				'USERS' => [$toUserId],
				'USERS_ADDED' => [$toUserId],
				'USERS_REMOVED' => [$fromUserId],
				'COUNTERS_DECREMENTED' => [$fromUserId],
				'COUNTERS_INCREMENTED' => [$toUserId],
			],
			CBPTaskChangedStatus::Delegate
		);
		foreach (GetModuleEvents('bizproc', 'OnTaskDelegate', true) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$taskId, $fromUserId, $toUserId]);
		}

		return true;
	}

	/**
	 * Every executor of the running task who has not answered gives way to one employee: the employee keeps
	 * his own row if he is waiting already, otherwise the first waiting row is handed over to him, so the
	 * original executor of the row stays known. Answers given are not touched. Neither the delegation type
	 * of the task nor the subordination of the employee is checked here - that is the business of the caller.
	 *
	 * @internal
	 * @return array{changed: bool, movedFromUserId: int, removedUserIds: list<int>}|null null - refused, nothing
	 *     changed: the task is not running, nobody waits, or the employee has answered it already
	 */
	public static function replaceWaitingUsers(int $taskId, int $toUserId): ?array
	{
		if ($taskId <= 0 || $toUserId <= 0)
		{
			return null;
		}

		$connection = Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			// the rows are read and changed under one lock: an answer given meanwhile waits for the change
			$plan = self::planWaitingUsersReplacement($taskId, $toUserId);
			if ($plan !== null && $plan['changed'])
			{
				self::applyWaitingUsersReplacement($taskId, $toUserId, $plan);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		if ($plan === null)
		{
			return null;
		}

		if (!$plan['changed'])
		{
			return ['changed' => false, 'movedFromUserId' => 0, 'removedUserIds' => []];
		}

		$movedFromUserId = $plan['movedFromUserId'];
		$removedUserIds = $plan['removedUserIds'];

		unset(self::$taskUsers[$taskId]);

		foreach ($removedUserIds as $removedUserId)
		{
			self::decrementUserTaskCounter((int)$removedUserId);
		}

		$taskData = [
			'USERS' => [$toUserId],
			'USERS_REMOVED' => $removedUserIds,
			'COUNTERS_DECREMENTED' => $removedUserIds,
			'WORKFLOW_ID' => $plan['workflowId'],
		];

		if ($movedFromUserId > 0)
		{
			self::incrementUserTaskCounter($toUserId);

			$taskData['USERS_ADDED'] = [$toUserId];
			$taskData['COUNTERS_INCREMENTED'] = [$toUserId];

			self::onTaskChange($taskId, $taskData, CBPTaskChangedStatus::Delegate);
			foreach (GetModuleEvents('bizproc', 'OnTaskDelegate', true) as $event)
			{
				ExecuteModuleEventEx($event, [$taskId, $movedFromUserId, $toUserId]);
			}
		}
		else
		{
			// the employee kept his own row: the others are taken off the task the way an update of its
			// executors takes them off, and nothing is delegated
			$taskData['COUNTERS_INCREMENTED'] = [];

			self::onTaskChange($taskId, $taskData, CBPTaskChangedStatus::Update);
		}

		return [
			'changed' => true,
			'movedFromUserId' => $movedFromUserId,
			'removedUserIds' => $removedUserIds,
		];
	}

	/**
	 * Reads the task and its rows with a lock taken until the end of the transaction, so an answer given while the
	 * rows are changed waits for the change, and an answer given before it is seen.
	 *
	 * @return array{
	 *     changed: bool,
	 *     workflowId: string,
	 *     employeeRow: array{id: int, status: int}|null,
	 *     waiting: array<int, int>,
	 *     keptRowId: int,
	 *     movedFromUserId: int,
	 *     removedUserIds: list<int>,
	 * }|null null - refused, see {@see replaceWaitingUsers()}
	 */
	private static function planWaitingUsersReplacement(int $taskId, int $toUserId): ?array
	{
		$connection = Main\Application::getConnection();

		// the query builder cannot emit FOR UPDATE
		$task = $connection->query(
			(new Main\DB\SqlExpression(
				'SELECT ?#, ?# FROM ?# WHERE ?# = ?i FOR UPDATE',
				'WORKFLOW_ID',
				'STATUS',
				Bizproc\Workflow\Task\TaskTable::getTableName(),
				'ID',
				$taskId,
			))->compile()
		)->fetch();
		if (!$task || (int)$task['STATUS'] !== CBPTaskStatus::Running)
		{
			return null;
		}

		// read past the cache of getTaskUsers(): a long background job would see the rows it held long ago
		$rows = $connection->query(
			(new Main\DB\SqlExpression(
				'SELECT ?#, ?#, ?# FROM ?# WHERE ?# = ?i ORDER BY ?# ASC FOR UPDATE',
				'ID',
				'USER_ID',
				'STATUS',
				Bizproc\Workflow\Task\TaskUserTable::getTableName(),
				'TASK_ID',
				$taskId,
				'ID',
			))->compile()
		)->fetchAll();

		$waiting = [];
		$employeeRow = null;
		foreach ($rows as $row)
		{
			$userId = (int)$row['USER_ID'];
			$status = (int)$row['STATUS'];
			if ($userId === $toUserId)
			{
				$employeeRow = ['id' => (int)$row['ID'], 'status' => $status];
			}
			if ($userId > 0 && $status === CBPTaskUserStatus::Waiting)
			{
				$waiting[(int)$row['ID']] = $userId;
			}
		}

		if (!$waiting)
		{
			return null;
		}

		$employeeStatus = $employeeRow['status'] ?? null;
		if ($employeeStatus !== null && $employeeStatus !== CBPTaskUserStatus::Waiting)
		{
			return null;
		}

		$employeeWaits = $employeeStatus === CBPTaskUserStatus::Waiting;

		return [
			'changed' => !($employeeWaits && count($waiting) === 1),
			'workflowId' => (string)$task['WORKFLOW_ID'],
			'employeeRow' => $employeeRow,
			'waiting' => $waiting,
			'keptRowId' => $employeeWaits ? $employeeRow['id'] : array_key_first($waiting),
			'movedFromUserId' => $employeeWaits ? 0 : reset($waiting),
			'removedUserIds' => array_values(
				array_filter($waiting, static fn(int $userId) => $userId !== $toUserId)
			),
		];
	}

	/** @param array $plan what {@see planWaitingUsersReplacement()} gave inside the same transaction */
	private static function applyWaitingUsersReplacement(int $taskId, int $toUserId, array $plan): void
	{
		foreach (array_keys($plan['waiting']) as $rowId)
		{
			if ($rowId !== $plan['keptRowId'])
			{
				Bizproc\Workflow\Task\TaskUserTable::deleteById($rowId);
			}
		}

		if ($plan['movedFromUserId'] > 0)
		{
			Bizproc\Workflow\Task\TaskUserTable::delegateTask($taskId, $plan['movedFromUserId'], $toUserId);
		}
	}

	public static function getOriginalTaskUserId($taskId, $realUserId)
	{
		$taskId = (int)$taskId;
		$realUserId = (int)$realUserId;

		$originalUserId = Bizproc\Workflow\Task\TaskUserTable::getOriginalTaskUserId($taskId, $realUserId);
		if ($originalUserId !== null)
		{
			return $originalUserId > 0 ? $originalUserId : $realUserId;
		}

		return false;
	}

	public static function delete($id)
	{
		$id = intval($id);
		if ($id <= 0)
		{
			throw new Exception("id");
		}

		self::deleteTaskUsersOf($id);

		$workflowIdOfTask = static fn() => self::getWorkflowIdByTask($id);
		foreach (TaskEventHandlers::ofWorkflow('OnTaskDelete', $workflowIdOfTask) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$id]);
		}

		Bizproc\Workflow\Task\TaskTable::deleteByFilter(['=ID' => $id]);
	}

	public static function deleteByWorkflow($workflowId, $taskStatus = null)
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
		{
			throw new Exception("workflowId");
		}

		$query = Bizproc\Workflow\Task\TaskTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_ID', $workflowId)
		;
		if ($taskStatus !== null)
		{
			$query->where('STATUS', (int)$taskStatus);
		}

		$taskIds = [];
		foreach ($query->exec()->fetchAll() as $row)
		{
			$taskId = (int)$row['ID'];
			$taskIds[] = $taskId;

			self::deleteTaskUsersOf($taskId);
			foreach (TaskEventHandlers::ofWorkflow('OnTaskDelete', $workflowId) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, [$taskId]);
			}
		}

		if (!$taskIds)
		{
			return;
		}

		Bizproc\Workflow\Task\TaskTable::deleteByFilter(['@ID' => $taskIds]);

		Bizproc\Workflow\Entity\WorkflowUserTable::syncOnTaskUpdated($workflowId);
	}

	/**
	 * Removes the participants of a task that is being deleted, takes the task off the counters of the waiting ones
	 * and tells the document; the row of the task is still there.
	 */
	private static function deleteTaskUsersOf(int $taskId): void
	{
		$removedUsers = $decremented = [];
		foreach (self::getTaskUserRows($taskId) as $row)
		{
			// the ids of the users go on as strings, as the legacy statement read them
			$userId = (string)$row['USER_ID'];
			if ((int)$row['STATUS'] === CBPTaskUserStatus::Waiting)
			{
				self::decrementUserTaskCounter((int)$userId);
				$decremented[] = $userId;
			}
			$removedUsers[] = $userId;
		}
		Bizproc\Workflow\Task\TaskUserTable::deleteByFilter(['=TASK_ID' => $taskId]);

		self::onTaskChange(
			$taskId,
			[
				'USERS_REMOVED' => $removedUsers,
				'COUNTERS_DECREMENTED' => $decremented,
			],
			CBPTaskChangedStatus::Delete
		);
	}

	public static function getCounters($userId)
	{
		$counters = array('*' => 0);
		$cache = \Bitrix\Main\Application::getInstance()->getManagedCache();
		$cacheTag = self::COUNTERS_CACHE_TAG_PREFIX.$userId;
		if ($cache->read(3600*24*7, $cacheTag))
		{
			$counters = (array) $cache->get($cacheTag);
		}
		else
		{
			$iterator = Bizproc\Workflow\Task\TaskTable::query()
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
						Bizproc\Workflow\Entity\WorkflowInstanceTable::class,
						Main\ORM\Query\Join::on('this.WORKFLOW_ID', 'ref.ID'),
					))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
				)
				->registerRuntimeField(new Main\ORM\Fields\ExpressionField('CNT', 'COUNT(1)'))
				->setSelect(['MODULE_ID' => 'INSTANCE.MODULE_ID', 'ENTITY' => 'INSTANCE.ENTITY', 'CNT'])
				->where('TASK_USER.STATUS', CBPTaskUserStatus::Waiting)
				->where('TASK_USER.USER_ID', (int)$userId)
				->setGroup(['INSTANCE.MODULE_ID', 'INSTANCE.ENTITY'])
				->exec()
			;

			while ($row = $iterator->fetch())
			{
				$cnt = (int)$row['CNT'];
				$counters[$row['MODULE_ID']][$row['ENTITY']] = $cnt;
				$counters[$row['MODULE_ID']]['*'] ??= 0;
				$counters[$row['MODULE_ID']]['*'] += $cnt;
				$counters['*'] += $cnt;
			}
			$cache->set($cacheTag, $counters);
		}
		return $counters;
	}

	private static function getWorkflowIdByTask(int $taskId): string
	{
		$iterator = CBPTaskService::GetList(['ID' => 'DESC'], ['ID' => $taskId], false, false, ['WORKFLOW_ID']);
		$row = $iterator->fetch();

		return (string)($row['WORKFLOW_ID'] ?? '');
	}

	protected static function onTaskChange($taskId, $taskData, $status)
	{
		$workflowId = isset($taskData['WORKFLOW_ID']) ? $taskData['WORKFLOW_ID'] : null;
		if (!$workflowId)
		{
			$iterator = CBPTaskService::GetList(array('ID'=>'DESC'), array('ID' => $taskId), false, false, array('WORKFLOW_ID'));
			$row = $iterator->fetch();
			if (!$row)
			{
				return false;
			}
			$workflowId = $row['WORKFLOW_ID'];
			$taskData['WORKFLOW_ID'] = $workflowId;
		}

		//clean counters cache
		$users = array();
		if (!empty($taskData['USERS']))
		{
			$users = $taskData['USERS'];
		}
		if (!empty($taskData['USERS_REMOVED']))
		{
			$users = array_merge($users, $taskData['USERS_REMOVED']);
		}
		if (!empty($taskData['USERS_STATUSES']))
		{
			$users = array_merge($users, array_keys($taskData['USERS_STATUSES']));
		}
		self::cleanCountersCache($users);

		if (!empty($taskData['USERS_REMOVED']) || !empty($taskData['USERS_ADDED']) || !empty($taskData['USERS_STATUSES']))
		{
			unset(self::$taskUsers[$taskId]);
		}

		self::setSearchContent($status, $taskId, $taskData);

		//ping document
		$runtime = CBPRuntime::GetRuntime();
		$runtime->StartRuntime();
		$documentId = CBPStateService::GetStateDocumentId($workflowId);
		if ($documentId)
		{
			$documentService = $runtime->GetService('DocumentService');
			try
			{
				$documentService->onTaskChange($documentId, $taskId, $taskData, $status);
			}
			catch (Exception $e)
			{

			}
		}

		// currently out of usage
		//static::pushChanges($taskId, $taskData, $status);

		return true;
	}

	private static function pushChanges($taskId, $taskData, $status)
	{
		$eventName = Bizproc\Integration\Push\BasePush::EVENT_ADDED;
		$users = [];

		switch ($status)
		{
			case CBPTaskChangedStatus::Add:
				$users = $taskData['USERS'];
				break;
			case CBPTaskChangedStatus::Update:
			case CBPTaskChangedStatus::Delegate:
				$eventName = Bizproc\Integration\Push\BasePush::EVENT_UPDATED;
				$users = array_unique(
					array_merge(
						$taskData['USERS'] ?? [],
						$taskData['USERS_ADDED'] ?? [],
						$taskData['USERS_REMOVED'] ?? [],
						array_keys($taskData['USERS_STATUSES'] ?? []),
					)
				);
				break;
			case CBPTaskChangedStatus::Delete:
				$eventName = Bizproc\Integration\Push\BasePush::EVENT_DELETED;
				$users = $taskData['USERS_REMOVED'];
				break;
		}

		if (empty($users))
		{
			$users = static::getTaskUserIds($taskId);
		}

		Bizproc\Integration\Push\TaskPush::pushLastEvent($eventName, $taskId, $users);
	}

	protected static function cleanCountersCache($users)
	{
		$users = (array) $users;
		$users = array_unique($users);
		$cache = \Bitrix\Main\Application::getInstance()->getManagedCache();
		foreach ($users as $userId)
		{
			$cache->clean(self::COUNTERS_CACHE_TAG_PREFIX.$userId);
		}
	}

	protected static function parseFields(&$arFields, $id = 0)
	{
		global $DB;

		$id = intval($id);
		$updateMode = ($id > 0 ? true : false);
		$addMode = !$updateMode;

		if ($addMode && !is_set($arFields, "USERS"))
			throw new Exception("USERS");

		if (is_set($arFields, "USERS"))
		{
			$arUsers = $arFields["USERS"];
			if (!is_array($arUsers))
				$arUsers = array($arUsers);

			$arFields["USERS"] = array();
			foreach ($arUsers as $userId)
			{
				$userId = intval($userId);
				if ($userId > 0 && !in_array($userId, $arFields["USERS"]))
					$arFields["USERS"][] = $userId;
			}

			if (count($arFields["USERS"]) <= 0)
				throw new Exception(GetMessage("BPTS_AI_AR_USERS"));
		}

		if (is_set($arFields, "WORKFLOW_ID") || $addMode)
		{
			$arFields["WORKFLOW_ID"] = trim($arFields["WORKFLOW_ID"]);
			if ($arFields["WORKFLOW_ID"] == '')
				throw new Exception("WORKFLOW_ID");
		}

		if (is_set($arFields, "ACTIVITY") || $addMode)
		{
			$arFields["ACTIVITY"] = trim($arFields["ACTIVITY"]);
			if ($arFields["ACTIVITY"] == '')
				throw new Exception("ACTIVITY");
		}

		if (is_set($arFields, "ACTIVITY_NAME") || $addMode)
		{
			$arFields["ACTIVITY_NAME"] = trim($arFields["ACTIVITY_NAME"]);
			if ($arFields["ACTIVITY_NAME"] == '')
				throw new Exception("ACTIVITY_NAME");
		}

		if (is_set($arFields, "NAME") || $addMode)
		{
			$arFields["NAME"] = is_scalar($arFields["NAME"]) ? trim($arFields["NAME"]) : '';
			if ($arFields["NAME"] == '')
				throw new Exception("NAME");

			$arFields["NAME"] = htmlspecialcharsback($arFields["NAME"]);
		}

		if (is_set($arFields, "DESCRIPTION"))
		{
			$arFields["DESCRIPTION"] = htmlspecialcharsback(CBPHelper::stringify($arFields["DESCRIPTION"]));
		}

		if (is_set($arFields, "PARAMETERS"))
		{
			if ($arFields["PARAMETERS"] == null)
			{
				$arFields["PARAMETERS"] = false;
			}
			else
			{
				$arParameters = $arFields["PARAMETERS"];
				if (!is_array($arParameters))
					$arParameters = array($arParameters);
				if (count($arParameters) > 0)
				{
					$arFields['PARAMETERS'] = Bizproc\Workflow\Task\TaskTable::getEntity()
						->getField('PARAMETERS')->encode($arParameters);
				}
			}
		}

		if (is_set($arFields, "OVERDUE_DATE"))
		{
			if ($arFields["OVERDUE_DATE"] == null)
			{
				$arFields["OVERDUE_DATE"] = false;
			}
			elseif (!$DB->IsDate($arFields["OVERDUE_DATE"], false, LANG, "FULL"))
			{
				throw new Exception("OVERDUE_DATE");
			}
		}

		if (isset($arFields['CREATED_DATE']) && !$DB->IsDate($arFields['CREATED_DATE']))
		{
			throw new Main\ArgumentException('Field CREATED_DATE must be datetime');
		}
	}

	public static function onAdminInformerInsertItems()
	{
		global $USER;

		if(!defined("BX_AUTH_FORM"))
		{
			$tasksCount = CUserCounter::GetValue($USER->GetID(), 'bp_tasks');

			if($tasksCount > 0)
			{
				$bpAIParams = array(
					"TITLE" => GetMessage("BPTS_AI_BIZ_PROC"),
					"HTML" => '<span class="adm-informer-strong-text">'.GetMessage("BPTS_AI_EX_TASKS").'</span><br>'.GetMessage("BPTS_AI_TASKS_NUM").' '.$tasksCount,
					"FOOTER" => '<a href="/bitrix/admin/bizproc_task_list.php?lang='.LANGUAGE_ID.'">'.GetMessage("BPTS_AI_TASKS_PERF").'</a>',
					"COLOR" => "red",
					"ALERT" => true,
				);

				CAdminInformer::AddItem($bpAIParams);
			}
		}
	}

	public function createTask($arFields)
	{
		return self::add($arFields);
	}

	public static function add($arFields): int
	{
		$arFields['CREATED_DATE'] = new Main\Type\DateTime();

		self::ParseFields($arFields, 0);

		$taskId = Bizproc\Workflow\Task\TaskTable::insertTask(self::toTaskRow($arFields));

		if ($taskId > 0)
		{
			$users = [];
			foreach ($arFields["USERS"] as $userId)
			{
				$userId = (int)($userId);
				if (in_array($userId, $users))
				{
					continue;
				}

				$users[] = $userId;
			}

			// the executors of a task come from a group code and are of no bounded number, so their rows
			// are written by the list and not one statement per user
			self::insertTaskUsers($taskId, $users, CBPTaskUserStatus::Waiting);
			foreach ($users as $userId)
			{
				self::incrementUserTaskCounter($userId);
			}

			$arFields['COUNTERS_INCREMENTED'] = $users;
			self::onTaskChange($taskId, $arFields, CBPTaskChangedStatus::Add);

			foreach (TaskEventHandlers::ofWorkflow('OnTaskAdd', (string)$arFields['WORKFLOW_ID']) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, [$taskId, $arFields]);
			}

			$workflowId = (string)$arFields['WORKFLOW_ID'];
			TasksPresence::onTaskParticipants(
				$workflowId,
				self::getLoadedRootActivity($workflowId),
				$users,
				[],
				self::toOverdueDateTime($arFields['OVERDUE_DATE'] ?? null),
			);
		}

		return $taskId;
	}

	/**
	 * The columns of the task out of the parsed fields, as the legacy statement took them: unknown keys and raw SQL
	 * keys are dropped, null is skipped, false is NULL, a string date is the time of the user.
	 */
	private static function toTaskRow(array $fields): array
	{
		$row = [];
		foreach (Bizproc\Workflow\Task\TaskTable::getEntity()->getScalarFields() as $name => $field)
		{
			// MODIFIED is always the time of the database
			if ($name === 'ID' || $name === 'MODIFIED' || !isset($fields[$name]))
			{
				continue;
			}

			$value = $fields[$name];
			if ($name === 'PARAMETERS')
			{
				// no parameters (false) are NULL; the decoded value is serialized again by the same field,
				// byte for byte
				if ($value === false)
				{
					$row[$name] = null;
				}
				elseif (is_string($value) && $value !== '')
				{
					$row[$name] = $field->decode($value);
				}

				continue;
			}

			if ($value === false)
			{
				$row[$name] = null;
			}
			elseif ($field instanceof Main\ORM\Fields\DatetimeField)
			{
				$row[$name] = self::toTaskDateTime($value);
			}
			elseif (is_scalar($value))
			{
				$row[$name] = isset(self::TASK_ROW_LENGTHS[$name])
					? mb_substr((string)$value, 0, self::TASK_ROW_LENGTHS[$name])
					: $value
				;
			}
		}

		return $row;
	}

	/**
	 * DataManager::updateMulti() sorts the values of a row and warns on an integer next to an object, such as the time
	 * of the database; an integer given as an expression is written the same. TaskTable::updateTask() does it itself.
	 */
	private static function withIntegersAsSql(Main\ORM\Entity $entity, array $row): array
	{
		foreach ($row as $name => $value)
		{
			if (is_scalar($value) && $entity->getField($name) instanceof Main\ORM\Fields\IntegerField)
			{
				$row[$name] = new Main\DB\SqlExpression('?i', $value);
			}
		}

		return $row;
	}

	/**
	 * A date of the task: a string is the time of the user in the format of the site, as CharToDateFunction reads it.
	 * The string is written as the naive time of the database, so that the time zone of the server does not move it.
	 */
	private static function toTaskDateTime(mixed $value): Main\Type\DateTime|Main\DB\SqlExpression|null
	{
		if ($value instanceof Main\Type\DateTime)
		{
			return $value;
		}

		if ($value instanceof Main\Type\Date)
		{
			return Main\Type\DateTime::createFromTimestamp($value->getTimestamp());
		}

		if (!is_string($value) || trim($value) === '')
		{
			return null;
		}

		$naive = self::toNaiveServerTime($value);
		if ($naive === null)
		{
			return null;
		}

		return new Main\DB\SqlExpression(
			Main\Application::getConnection()->getSqlHelper()->getCharToDateFunction($naive)
		);
	}

	/**
	 * The root of the workflow only if the workflow is already running in this process: loading it just to
	 * read its mark would cost more than the mark saves.
	 */
	private static function getLoadedRootActivity(string $workflowId): ?CBPActivity
	{
		$runtime = CBPRuntime::getRuntime();

		return $runtime->hasWorkflow($workflowId) ? $runtime->getWorkflow($workflowId)->getRootActivity() : null;
	}

	private static function toOverdueDateTime(mixed $overdueDate): ?Main\Type\DateTime
	{
		if ($overdueDate instanceof Main\Type\DateTime)
		{
			return $overdueDate;
		}

		$timestamp = is_string($overdueDate) && $overdueDate !== '' ? (int)MakeTimeStamp($overdueDate) : 0;

		return $timestamp > 0 ? Main\Type\DateTime::createFromTimestamp($timestamp) : null;
	}

	/**
	 * Rows of the participants of the task, one statement per batch and not one per user: a group code
	 * unfolds into a list of no bounded length, while the row every user of it gets is the same one.
	 *
	 * @param list<int> $userIds
	 */
	private static function insertTaskUsers(int $taskId, array $userIds, int $status): void
	{
		foreach (array_chunk($userIds, self::TASK_USER_BATCH_SIZE) as $batch)
		{
			$rows = [];
			foreach ($batch as $userId)
			{
				$userId = (int)$userId;
				$rows[] = [
					'USER_ID' => $userId,
					'TASK_ID' => $taskId,
					'ORIGINAL_USER_ID' => $userId,
					'STATUS' => $status,
				];
			}

			// events are ignored: with them the ORM writes the rows of an autoincrement table one by one
			$result = Bizproc\Workflow\Task\TaskUserTable::addMulti($rows, true);
			if (!$result->isSuccess())
			{
				throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
			}
		}
	}

	/**
	 * @param list<int> $userIds
	 */
	private static function deleteTaskUsers(int $taskId, array $userIds): void
	{
		foreach (array_chunk($userIds, self::TASK_USER_BATCH_SIZE) as $batch)
		{
			Bizproc\Workflow\Task\TaskUserTable::deleteByTaskUsers($taskId, array_map('intval', $batch));
		}
	}

	/**
	 * Statuses of the participants of the task, as `userId => status`.
	 *
	 * @return array<int, int>
	 */
	private static function getTaskUserStatuses(int $taskId): array
	{
		$statuses = [];
		$taskUsers = static::getTaskUsers($taskId);
		foreach ($taskUsers[$taskId] ?? [] as $user)
		{
			$statuses[(int)$user['USER_ID']] = (int)$user['STATUS'];
		}

		return $statuses;
	}

	public static function update($id, $arFields)
	{
		$id = intval($id);
		if ($id <= 0)
		{
			throw new Exception("id");
		}

		self::ParseFields($arFields, $id);

		Bizproc\Workflow\Task\TaskTable::updateTask($id, self::toTaskRow($arFields));

		$removedUsers = $addedUsers = $decremented = $incremented = [];

		if (is_set($arFields, 'USERS'))
		{
			$arFields['USERS'] = array_map('intval', array_unique($arFields['USERS']));
			$previousUserIds = array_keys(static::getTaskUserStatuses($id));
			$previousUserMap = array_flip($previousUserIds);
			$newExecutors = [];

			foreach ($arFields['USERS'] as $userId)
			{
				if (isset($previousUserMap[$userId]))
				{
					continue;
				}

				$newExecutors[] = $userId;

				$addedUsers[] = $userId;
				$incremented[] = $userId;
			}

			// the executors added get one statement per batch and not one per user: the recipients of a
			// reassignment come from a group code and are of no bounded number, while the row every one of
			// them needs is the same one
			self::insertTaskUsers($id, $newExecutors, CBPTaskUserStatus::Waiting);
			foreach ($incremented as $userId)
			{
				self::incrementUserTaskCounter($userId);
			}

			$diff = array_values(array_diff($previousUserIds, $arFields['USERS']));
			if ($diff)
			{
				$decremented = array_merge($decremented, $diff);
				$removedUsers = array_merge($removedUsers, $diff);

				self::deleteTaskUsers($id, $diff);
				foreach ($diff as $removedUserId)
				{
					self::decrementUserTaskCounter((int)$removedUserId);
				}
			}
		}

		$userStatuses = [];
		if (isset($arFields['STATUS']) && $arFields['STATUS'] > CBPTaskStatus::Running)
		{
			$isTimeout = $arFields['STATUS'] == CBPTaskStatus::Timeout;
			$waitingRowIds = [];
			foreach (self::getTaskUserRows($id, CBPTaskUserStatus::Waiting) as $row)
			{
				// the ids of the users go on as strings, as the legacy statement read them
				$userId = (string)$row['USER_ID'];
				$waitingRowIds[] = (int)$row['ID'];
				$decremented[] = $userId;
				self::decrementUserTaskCounter((int)$userId);

				if ($isTimeout)
				{
					$userStatuses[$userId] = CBPTaskUserStatus::No;
				}
				else
				{
					$removedUsers[] = $userId;
				}
			}

			if ($isTimeout)
			{
				self::answerTaskUsersNo($waitingRowIds);
			}
			else
			{
				Bizproc\Workflow\Task\TaskUserTable::deleteByFilter([
					'=TASK_ID' => $id,
					'=STATUS' => CBPTaskUserStatus::Waiting,
				]);
			}
		}

		$workflowIdOfTask = static fn() => (string)($arFields['WORKFLOW_ID'] ?? '') ?: self::getWorkflowIdByTask($id);
		foreach (TaskEventHandlers::ofWorkflow('OnTaskUpdate', $workflowIdOfTask) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$id, $arFields]);
		}

		if ($removedUsers)
		{
			$arFields['USERS_REMOVED'] = $removedUsers;
		}
		if ($addedUsers)
		{
			$arFields['USERS_ADDED'] = $addedUsers;
		}
		if ($userStatuses)
		{
			$arFields['USERS_STATUSES'] = $userStatuses;
		}

		$arFields['COUNTERS_INCREMENTED'] = $incremented;
		$arFields['COUNTERS_DECREMENTED'] = $decremented;

		$renewsDueDate = self::renewsDueDate($arFields);
		$storedTask = null;
		if (($addedUsers || $renewsDueDate) && empty($arFields['WORKFLOW_ID']))
		{
			// read here instead of in onTaskChange(): the same row also gives the due date of the task
			$storedTask = self::getTaskRow($id);
			$arFields['WORKFLOW_ID'] = $storedTask['WORKFLOW_ID'] ?? null;
		}

		self::onTaskChange($id, $arFields, CBPTaskChangedStatus::Update);

		$workflowId = (string)($arFields['WORKFLOW_ID'] ?? '');
		if (($addedUsers || $renewsDueDate) && $workflowId !== '')
		{
			$root = self::getLoadedRootActivity($workflowId);
			if (TasksPresence::acceptsParticipants($root))
			{
				$overdueDate = array_key_exists('OVERDUE_DATE', $arFields)
					? $arFields['OVERDUE_DATE']
					: ($storedTask ?? self::getTaskRow($id))['OVERDUE_DATE'] ?? null
				;
				[$executors, $answered] = $renewsDueDate
					? self::splitParticipants(static::getTaskUserStatuses($id))
					: [$addedUsers, []]
				;

				TasksPresence::onTaskParticipants(
					$workflowId,
					$root,
					$executors,
					$answered,
					self::toOverdueDateTime($overdueDate),
				);
			}
		}

		return $id;
	}

	/**
	 * Rows of the participants of the task as the table has them, of one status or of all.
	 *
	 * @return list<array{ID: int, USER_ID: int, STATUS: int}>
	 */
	private static function getTaskUserRows(int $taskId, ?int $status = null): array
	{
		$query = Bizproc\Workflow\Task\TaskUserTable::query()
			->setSelect(['ID', 'USER_ID', 'STATUS'])
			->where('TASK_ID', $taskId)
		;
		if ($status !== null)
		{
			$query->where('STATUS', $status);
		}

		return $query->exec()->fetchAll();
	}

	/**
	 * The waiting users of a task out of time are answered No, by one statement and the time of the database.
	 *
	 * @param list<int> $rowIds
	 */
	private static function answerTaskUsersNo(array $rowIds): void
	{
		if (!$rowIds)
		{
			return;
		}

		$now = Main\Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction();
		$result = Bizproc\Workflow\Task\TaskUserTable::updateMulti(
			$rowIds,
			self::withIntegersAsSql(Bizproc\Workflow\Task\TaskUserTable::getEntity(), [
				'STATUS' => CBPTaskUserStatus::No,
				'DATE_UPDATE' => new Main\DB\SqlExpression($now),
			]),
			true,
		);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
		}
	}

	/**
	 * A task given a due date still ahead, or none at all, is seen by the sync again - even if it was past its
	 * due date before and its participants were never written.
	 */
	private static function renewsDueDate(array $fields): bool
	{
		if (!array_key_exists('OVERDUE_DATE', $fields))
		{
			return false;
		}

		$overdueDate = self::toOverdueDateTime($fields['OVERDUE_DATE']);

		return $overdueDate === null || $overdueDate->getTimestamp() > time();
	}

	/**
	 * @param array<int, int> $userStatuses
	 * @return array{list<int>, list<int>} users waiting to answer, and the rest the sync counts as done
	 */
	private static function splitParticipants(array $userStatuses): array
	{
		$waiting = array_keys(array_filter(
			$userStatuses,
			static fn(int $status) => $status === CBPTaskUserStatus::Waiting,
		));

		return [$waiting, array_values(array_diff(array_keys($userStatuses), $waiting))];
	}

	private static function getTaskRow(int $taskId): ?array
	{
		$row = CBPTaskService::GetList(
			['ID' => 'DESC'],
			['ID' => $taskId],
			false,
			false,
			['WORKFLOW_ID', 'OVERDUE_DATE'],
		)->fetch();

		return $row ?: null;
	}

	public static function getList($arOrder = array("ID" => "DESC"), $arFilter = array(), $arGroupBy = false, $arNavStartParams = false, $arSelectFields = array())
	{
		if (count($arSelectFields) <= 0)
		{
			$arSelectFields = self::LIST_DEFAULT_SELECT;
		}

		$filter = is_array($arFilter) ? $arFilter : [];
		$group = is_array($arGroupBy) ? $arGroupBy : false;

		if (is_array($group) && count($group) === 0)
		{
			[$query] = self::buildListQuery($arOrder, $filter, $group, $arSelectFields, null);
			$row = $query->exec()->fetch();

			return $row ? (string)$row['CNT'] : false;
		}

		$isNavigation = is_array($arNavStartParams) && empty($arNavStartParams['nTopCount']);
		$topCount = is_array($arNavStartParams) ? (int)($arNavStartParams['nTopCount'] ?? 0) : 0;

		[$query, $rawDateKeys, $aliases] = self::buildListQuery(
			$arOrder,
			$filter,
			$group,
			$arSelectFields,
			(!$isNavigation && $topCount > 0) ? $topCount : null,
		);

		if (!$isNavigation)
		{
			return self::createResult($query, $rawDateKeys, $aliases);
		}

		$count = self::countListRows($query);
		$sql = isset($arNavStartParams['SubstitutionFunction']) ? (clone $query)->getQuery() : '';
		$loadPage = static function (int $offset, ?int $limit) use ($query, $rawDateKeys, $aliases): array
		{
			if ($limit !== null && $limit <= 0)
			{
				return [];
			}

			$pageQuery = clone $query;
			$pageQuery->setOffset($offset);
			if ($limit !== null)
			{
				$pageQuery->setLimit($limit);
			}

			$page = $pageQuery->exec();
			$page->addFetchDataModifier(self::listRowModifier($rawDateKeys, $aliases));

			return $page->fetchAll();
		};

		$result = new CBPTaskResult();
		// the public methods of CBPTaskResult stay as they were, so the navigation is called in its scope
		(fn() => $this->navigateRows($count, $arNavStartParams, $loadPage, $sql))->call($result);

		return $result;
	}

	/**
	 * Rows of the result as the legacy SQL gave them: the driver result is read by CDBResult row by row, every
	 * value is turned into its legacy form by the fetch data modifier.
	 *
	 * @param list<string> $rawDateKeys Keys whose date is given in the raw database form.
	 * @param array<string, string> $aliases ORM alias => key of the row, in the order of the row.
	 */
	private static function createResult(
		Main\ORM\Query\Query $query,
		array $rawDateKeys,
		array $aliases = []
	): CBPTaskResult
	{
		$result = $query->exec();
		$result->addFetchDataModifier(self::listRowModifier($rawDateKeys, $aliases));

		return new CBPTaskResult($result);
	}

	private static function listRowModifier(array $rawDateKeys, array $aliases): Closure
	{
		$rawDateKeys = array_flip($rawDateKeys);

		return static function (array $row) use ($rawDateKeys, $aliases): array
		{
			$keys = $aliases ?: array_combine(array_keys($row), array_keys($row));

			$legacyRow = [];
			foreach ($keys as $alias => $key)
			{
				if (!array_key_exists($alias, $row))
				{
					continue;
				}

				$value = $row[$alias];
				$legacyRow[$key] =
					(isset($rawDateKeys[$key]) && $value instanceof Main\Type\Date)
						? $value->format('Y-m-d H:i:s')
						: self::toLegacyValue($value)
				;
			}

			return $legacyRow;
		};
	}

	/**
	 * A value in the form the legacy database layer gave: a string, a date in the full site format shifted to the
	 * time zone of the user, or null.
	 */
	private static function toLegacyValue(mixed $value): ?string
	{
		if ($value === null)
		{
			return null;
		}

		if ($value instanceof Main\Type\DateTime)
		{
			// CDatabase::DateToCharFunction shifted every row by the offset of the current moment, not of the date
			$date = (clone $value)->setDefaultTimeZone()->disableUserTime();
			$offset = CTimeZone::Enabled() ? (int)CTimeZone::GetOffset() : 0;
			if ($offset !== 0)
			{
				$date->add(($offset < 0 ? '-' : '') . 'PT' . abs($offset) . 'S');
			}

			return $date->toString();
		}

		if ($value instanceof Main\Type\Date)
		{
			return $value->toString();
		}

		if (is_bool($value))
		{
			return $value ? '1' : '0';
		}

		return (string)$value;
	}

	/**
	 * Number of rows of the query, or of its groups for a grouped one, without the sort.
	 */
	private static function countListRows(Main\ORM\Query\Query $query): int
	{
		$countQuery = clone $query;
		$countQuery->setOrder([]);

		if (!empty($countQuery->getGroup()))
		{
			return (int)$countQuery->exec()->getSelectedRowsCount();
		}

		$countQuery->registerRuntimeField(new Main\ORM\Fields\ExpressionField('BPT_COUNT', 'COUNT(1)'));
		$countQuery->setSelect(['BPT_COUNT']);
		$row = $countQuery->exec()->fetch();

		return (int)($row['BPT_COUNT'] ?? 0);
	}

	/**
	 * Translates the legacy order, filter, group and select of getList into an ORM query.
	 *
	 * @return array{Main\ORM\Query\Query, list<string>, array<string, string>} The query, the keys whose date is
	 * given in the raw database form and the map of ORM aliases to the keys of the row.
	 */
	private static function buildListQuery(
		array $order,
		array $filter,
		array|false $group,
		array $select,
		?int $top
	): array
	{
		$order = array_change_key_case($order, CASE_UPPER);
		$isCount = is_array($group) && count($group) === 0;

		$groupFields = [];
		if (is_array($group) && !$isCount)
		{
			foreach ($group as $function => $field)
			{
				$field = mb_strtoupper((string)$field);
				if (
					isset(self::LIST_FIELDS[$field])
					&& !in_array(mb_strtoupper((string)$function), self::LIST_AGGREGATES, true)
					&& !in_array($field, $groupFields, true)
				)
				{
					$groupFields[] = $field;
				}
			}
			$select = $group;
		}
		$isGrouped = !empty($groupFields);

		$keys = $isCount ? [] : self::buildListSelectKeys($select, $order, $groupFields);
		// an aggregate without a group is one row over all the selected rows, as the legacy SQL gave on MySQL
		$isAggregateOnly = !$isGrouped
			&& array_filter($keys, static fn(array $key) => str_starts_with($key[0], 'agg:')) !== []
		;

		$joins = [];
		foreach ($keys as [, $field])
		{
			self::markListJoin($joins, $field);
		}
		foreach ($filter as $key => $value)
		{
			$field = CBPHelper::GetFilterOperation((string)$key)['FIELD'];
			if (isset(self::LIST_FIELDS[$field]))
			{
				self::markListJoin($joins, $field);
			}
		}
		foreach ($order as $by => $direction)
		{
			if (isset(self::LIST_FIELDS[$by]))
			{
				self::markListJoin($joins, $by);
			}
		}
		foreach ($groupFields as $field)
		{
			self::markListJoin($joins, $field);
		}

		$query = Bizproc\Workflow\Task\TaskTable::query();
		$query->registerRuntimeField(
			new Main\ORM\Fields\ExpressionField(self::LIST_RAW_PARAMETERS, '%s', 'PARAMETERS')
		);
		$references = [
			'USER' => [Bizproc\Workflow\Task\TaskUserTable::class, 'this.ID', 'ref.TASK_ID'],
			'STATE' => [Bizproc\Workflow\Entity\WorkflowStateTable::class, 'this.WORKFLOW_ID', 'ref.ID'],
			'TEMPLATE' => [
				Bizproc\Workflow\Template\Entity\WorkflowTemplateTable::class,
				'this.' . self::LIST_JOINS['STATE'] . '.WORKFLOW_TEMPLATE_ID',
				'ref.ID',
			],
		];
		foreach ($references as $join => [$referenceEntity, $thisField, $refField])
		{
			// an INNER runtime reference is always joined, so it is registered only when a field of it is used
			if (isset($joins[$join]))
			{
				$query->registerRuntimeField(
					(new Main\ORM\Fields\Relations\Reference(
						self::LIST_JOINS[$join],
						$referenceEntity,
						Main\ORM\Query\Join::on($thisField, $refField),
					))->configureJoinType(Main\ORM\Query\Join::TYPE_INNER)
				);
			}
		}

		$entity = $query->getEntity();
		$ormSelect = [];
		$aliases = [];
		$rawDateKeys = [];

		if ($isCount)
		{
			$query->registerRuntimeField(new Main\ORM\Fields\ExpressionField('CNT', 'COUNT(%s)', 'ID'));
			$ormSelect[] = 'CNT';
		}
		else
		{
			if ($isGrouped)
			{
				$query->registerRuntimeField(new Main\ORM\Fields\ExpressionField('CNT', 'COUNT(%s)', 'ID'));
				$keys['CNT'] = ['cnt', 'ID'];
			}

			foreach ($keys as $key => [$kind, $field])
			{
				$path = self::LIST_FIELDS[$field][1];
				$alias = (!$entity->hasField($key) || ($kind === 'field' && $path === $key)) ? $key : 'BPT_' . $key;

				if ($kind === 'cnt')
				{
					$ormSelect[] = 'CNT';
					$alias = 'CNT';
				}
				elseif ($kind === 'field')
				{
					$ormSelect[$alias] = $path;
				}
				else
				{
					// the raw alias of a sort selects the same column once more, so it is an expression of its own
					$function = match ($kind)
					{
						'x1' => '',
						'max', 'max_x1' => 'MAX',
						default => substr($kind, 4),
					};
					$name = 'BPT_EXPR_' . $key;
					$query->registerRuntimeField(new Main\ORM\Fields\ExpressionField($name, $function . '(%s)', $path));
					$ormSelect[$alias] = $name;
				}

				$aliases[$alias] = $key;
				if ($kind === 'x1' || $kind === 'max_x1' || str_starts_with($kind, 'agg:'))
				{
					$rawDateKeys[] = $key;
				}
			}
		}

		$query->setSelect($ormSelect);
		$query->where(self::buildListFilter($filter));

		if ($isGrouped)
		{
			$query->setGroup(array_map(static fn(string $field) => self::LIST_FIELDS[$field][1], $groupFields));
		}

		if (!$isCount)
		{
			$ormOrder = [];
			foreach ($order as $by => $direction)
			{
				$by = (string)$by;
				if (!isset(self::LIST_FIELDS[$by]))
				{
					continue;
				}

				$direction = $direction ? mb_strtoupper((string)$direction) : '';
				$direction = $direction === 'ASC' ? 'ASC' : 'DESC';
				$path = self::LIST_FIELDS[$by][1];

				if ($isAggregateOnly || ($isGrouped && !in_array($by, $groupFields, true)))
				{
					// a sort field outside the group is aggregated, so the query stays valid on PostgreSQL and the
					// ORM does not group by it
					$name = 'BPT_ORDER_' . $by;
					$query->registerRuntimeField(new Main\ORM\Fields\ExpressionField($name, 'MAX(%s)', $path));
					$path = $name;
				}

				if (!isset($ormOrder[$path]))
				{
					$ormOrder[$path] = $direction;
				}
			}
			$query->setOrder($ormOrder);
		}

		if ($top !== null)
		{
			$query->setLimit($top);
		}

		return [$query, $rawDateKeys, $aliases];
	}

	/**
	 * Keys of the row in the order of the legacy SELECT: key => [kind, legacy field].
	 *
	 * @return array<string, array{string, string}>
	 */
	private static function buildListSelectKeys(array $select, array $order, array $groupFields): array
	{
		$keys = [];
		$isAggregateOnly = false;
		if (empty($groupFields))
		{
			foreach ($select as $function => $field)
			{
				if (
					in_array(mb_strtoupper((string)$function), self::LIST_AGGREGATES, true)
					&& isset(self::LIST_FIELDS[mb_strtoupper((string)$field)])
				)
				{
					$isAggregateOnly = true;
				}
			}
		}

		if (count($select) <= 0 || in_array('*', $select))
		{
			foreach (self::LIST_FIELDS as $field => [$type])
			{
				if ($type === 'datetime' && array_key_exists($field, $order))
				{
					$keys[$field . '_X1'] = ['x1', $field];
				}
				$keys[$field] = ['field', $field];
			}

			return $keys;
		}

		foreach ($order as $by => $direction)
		{
			$by = (string)$by;
			if (
				isset(self::LIST_FIELDS[$by])
				&& self::LIST_FIELDS[$by][0] === 'datetime'
				&& !in_array($by, $select)
			)
			{
				$select[] = $by;
			}
		}

		foreach ($select as $function => $field)
		{
			$field = mb_strtoupper((string)$field);
			$function = mb_strtoupper((string)$function);
			if (!isset(self::LIST_FIELDS[$field]))
			{
				continue;
			}

			if (in_array($function, self::LIST_AGGREGATES, true))
			{
				$keys[$field] ??= ['agg:' . $function, $field];

				continue;
			}

			if (self::LIST_FIELDS[$field][0] !== 'datetime')
			{
				$keys[$field] ??= [$isAggregateOnly ? 'max' : 'field', $field];

				continue;
			}

			$outsideGroup = $isAggregateOnly || (!empty($groupFields) && !in_array($field, $groupFields, true));
			if (array_key_exists($field, $order))
			{
				$keys[$field . '_X1'] ??= [$outsideGroup ? 'max_x1' : 'x1', $field];
			}
			$keys[$field] ??= [$outsideGroup ? 'max' : 'field', $field];
		}

		return $keys;
	}

	private static function markListJoin(array &$joins, string $field): void
	{
		$join = self::LIST_FIELDS[$field][2];
		if ($join !== null)
		{
			$joins[$join] = true;
			if ($join === 'TEMPLATE')
			{
				$joins['STATE'] = true;
			}
		}
	}

	/**
	 * Translates the legacy filter by the rules of the legacy SQL filter of CBPHelper.
	 */
	private static function buildListFilter(array $filter): Main\ORM\Query\Filter\ConditionTree
	{
		$tree = Main\ORM\Query\Query::filter();

		foreach ($filter as $key => $values)
		{
			if (!is_array($values))
			{
				$values = [$values];
			}

			$operation = CBPHelper::GetFilterOperation((string)$key);
			$field = $operation['FIELD'];
			if (!isset(self::LIST_FIELDS[$field]))
			{
				continue;
			}

			[$type, $path] = self::LIST_FIELDS[$field];
			$negative = ($operation['NEGATIVE'] === 'Y');

			$branches = [];
			for ($j = 0, $count = count($values); $j < $count; $j++)
			{
				$branch = self::buildListFilterBranch(
					$path,
					$type,
					$operation['OPERATION'],
					$negative,
					$values[$j] ?? null
				);
				if ($branch !== null)
				{
					$branches[] = $branch;
				}
			}

			if ($operation['OR_NULL'] === 'Y')
			{
				$branches[] = $negative
					? Main\ORM\Query\Query::filter()->whereNotNull($path)
					: Main\ORM\Query\Query::filter()->whereNull($path)
				;
				if ($type === 'int')
				{
					$branches[] = Main\ORM\Query\Query::filter()->where($path, $negative ? '<>' : '=', 0);
				}
				elseif ($type === 'string')
				{
					$branches[] = Main\ORM\Query\Query::filter()->where($path, $negative ? '<>' : '=', '');
				}
			}

			if (empty($branches))
			{
				continue;
			}

			$keyTree = Main\ORM\Query\Query::filter()->logic(
				$negative
					? Main\ORM\Query\Filter\ConditionTree::LOGIC_AND
					: Main\ORM\Query\Filter\ConditionTree::LOGIC_OR
			);
			foreach ($branches as $branch)
			{
				$keyTree->where($branch);
			}
			$tree->where($keyTree);
		}

		return $tree;
	}

	private static function buildListFilterBranch(
		string $path,
		string $type,
		string $operation,
		bool $negative,
		mixed $value
	): ?Main\ORM\Query\Filter\ConditionTree
	{
		if ($type === 'int')
		{
			if ($operation === 'QUERY')
			{
				// the query language "%" applies to strings only, the legacy SQL failed on other types
				return Main\ORM\Query\Query::filter()->whereExpr('1=0', []);
			}

			// LIKE of an integer column and an integer is the equality
			$ormOperator = self::LIST_OPERATORS[$operation] ?? '=';
			$value = intval($value);
			if ($value == 0 && str_contains($operation, '='))
			{
				return $negative
					? Main\ORM\Query\Query::filter()
						->whereNotNull($path)
						->where(Main\ORM\Query\Query::filter()->where($path, $ormOperator, 0)->negative())
					: Main\ORM\Query\Query::filter()
						->logic(Main\ORM\Query\Filter\ConditionTree::LOGIC_OR)
						->whereNull($path)
						->where($path, $ormOperator, 0)
				;
			}

			return self::negateListCondition(
				$path,
				Main\ORM\Query\Query::filter()->where($path, $ormOperator, $value),
				$negative
			);
		}

		if ($type === 'string')
		{
			if ($operation === 'QUERY')
			{
				return self::buildListQueryLanguageBranch($path, $value);
			}

			if ($value == '' && str_contains($operation, '='))
			{
				$helper = Main\Application::getConnection()->getSqlHelper();
				$emptyLength = Main\ORM\Query\Query::filter()
					->whereExpr($helper->getLengthFunction('%s') . ' <= 0', [$path])
				;
				$equal = Main\ORM\Query\Query::filter()->where($path, self::LIST_OPERATORS[$operation], '');

				return $negative
					? Main\ORM\Query\Query::filter()
						->whereNotNull($path)
						->where($emptyLength->negative())
						->where($equal->negative())
					: Main\ORM\Query\Query::filter()
						->logic(Main\ORM\Query\Filter\ConditionTree::LOGIC_OR)
						->whereNull($path)
						->where($emptyLength)
						->where($equal)
				;
			}

			if ($operation === 'LIKE')
			{
				// LIKE of the legacy SQL is case-sensitive on PostgreSQL, the ORM operator gives ILIKE there
				$helper = Main\Application::getConnection()->getSqlHelper();
				$pattern = str_replace('%', '%%', $helper->convertToDbString((string)$value));

				return self::negateListCondition(
					$path,
					self::whereListExpr('%s LIKE ' . $pattern, [$path]),
					$negative
				);
			}

			return self::negateListCondition(
				$path,
				Main\ORM\Query\Query::filter()->where($path, self::LIST_OPERATORS[$operation], (string)$value),
				$negative
			);
		}

		// datetime
		if ($value instanceof Stringable)
		{
			$value = (string)$value;
		}

		if ($value == '')
		{
			return $negative
				? Main\ORM\Query\Query::filter()->where(Main\ORM\Query\Query::filter()->whereNull($path)->negative())
				: Main\ORM\Query\Query::filter()->whereNull($path)
			;
		}

		if ($operation === 'QUERY')
		{
			// the query language "%" applies to strings only, the legacy SQL failed on other types
			return Main\ORM\Query\Query::filter()->whereExpr('1=0', []);
		}

		$date = self::parseListFilterDate((string)$value);
		if ($date === null)
		{
			// as SQL NULL of the legacy query: the comparison with an unparsable value is never true
			return $negative
				? Main\ORM\Query\Query::filter()->whereNull($path)
				: Main\ORM\Query\Query::filter()->whereExpr('1=0', [])
			;
		}

		// LIKE of a datetime column and a datetime is the equality
		return self::negateListCondition(
			$path,
			Main\ORM\Query\Query::filter()->where($path, self::LIST_OPERATORS[$operation] ?? '=', $date),
			$negative
		);
	}

	/**
	 * "x" or, for a negative key, "IS NULL OR NOT x".
	 */
	private static function negateListCondition(
		string $path,
		Main\ORM\Query\Filter\ConditionTree $condition,
		bool $negative
	): Main\ORM\Query\Filter\ConditionTree
	{
		if (!$negative)
		{
			return $condition;
		}

		return Main\ORM\Query\Query::filter()
			->logic(Main\ORM\Query\Filter\ConditionTree::LOGIC_OR)
			->whereNull($path)
			->where($condition->negative())
		;
	}

	private static function buildListQueryLanguageBranch(
		string $path,
		mixed $value
	): ?Main\ORM\Query\Filter\ConditionTree
	{
		$placeholder = '#FIELD#';
		$sql = (string)GetFilterQuery($placeholder, $value, 'Y');
		if (trim($sql) === '')
		{
			return null;
		}

		$fieldCount = substr_count($sql, $placeholder);
		if ($fieldCount === 0)
		{
			return Main\ORM\Query\Query::filter()->whereExpr('1=0', []);
		}

		return self::whereListExpr(
			str_replace(['%', $placeholder], ['%%', '%s'], $sql),
			array_fill(0, $fieldCount, $path)
		);
	}

	/**
	 * As ConditionTree::whereExpr, but the condition always stays in WHERE: the expression holds user values, and
	 * quotes in them must not lead the aggregate detection of ExpressionField to HAVING.
	 */
	private static function whereListExpr(string $expression, array $fields): Main\ORM\Query\Filter\ConditionTree
	{
		$name = 'BPT_FILTER_EXPR_' . (++self::$listExpressionCounter);
		$field = new class($name, $expression, $fields) extends Main\ORM\Fields\ExpressionField
		{
			public function isAggregated()
			{
				return false;
			}
		};
		$field->configureValueType(Main\ORM\Fields\BooleanField::class);

		return Main\ORM\Query\Query::filter()->where($field, 'expr', true);
	}

	/**
	 * Parses a filter value as CDatabase::CharToDateFunction did: the full site format, then the current time zone
	 * offset is subtracted from the naive time.
	 */
	private static function parseListFilterDate(string $value): ?Main\Type\DateTime
	{
		$naive = self::toNaiveServerTime($value);

		return $naive !== null ? new Main\Type\DateTime($naive, 'Y-m-d H:i:s') : null;
	}

	/**
	 * The time of the user in the full site format as the naive 'Y-m-d H:i:s' of the server, as
	 * CDatabase::CharToDateFunction computed it: the offset is subtracted by the calendar, without a time zone.
	 */
	private static function toNaiveServerTime(string $value): ?string
	{
		$culture = Main\Context::getCurrent()?->getCulture();
		$format = $culture !== null ? $culture->getFormatDatetime() : CLang::GetDateFormat('FULL');

		try
		{
			$date = new Main\Type\DateTime($value, Main\Type\Date::convertFormatToPhp($format));
		}
		catch (Main\ObjectException)
		{
			return null;
		}

		$naive = $date->format('Y-m-d H:i:s');
		$offset = CTimeZone::Enabled() ? (int)CTimeZone::GetOffset() : 0;
		if ($offset !== 0)
		{
			$naive = (new \DateTime($naive, new \DateTimeZone('UTC')))
				->modify(sprintf('%+d seconds', -$offset))
				->format('Y-m-d H:i:s')
			;
		}

		return $naive;
	}

	public static function isLastTaskForUserByActivity(string $activityName, int $userId, int $templateId, ?string $activity = null): bool
	{
		$previousTasks = static::getPreviousTasks($activityName, $userId, $templateId, $activity);
		$neededTask = static::getNeededTaskByActivityName($activityName, $previousTasks);

		foreach ($previousTasks as $task)
		{
			if (is_null($task['CREATED_DATE']) || is_null($neededTask['MODIFIED']))
			{
				continue;
			}

			$completedCreatedDiff = $task['CREATED_DATE']->getTimestamp() - $neededTask['MODIFIED']->getTimestamp();
			if ($completedCreatedDiff <= 2 && $completedCreatedDiff >= 0 && $task !== $neededTask)
			{
				return false;
			}
		}

		return true;
	}

	private static function getPreviousTasks(string $activityName, int $userId, int $templateId, ?string $activity = null): array
	{
		$filter = [
			'=ACTIVITY_NAME' => $activityName,
			'=TASK_USERS.USER_ID' => $userId,
			'=WORKFLOW_STATE.WORKFLOW_TEMPLATE_ID' => $templateId,
		];
		if ($activity)
		{
			$filter['=ACTIVITY'] = $activity;
		}
		$previousWorkflowIdSubquery =
			Bizproc\Workflow\Task\TaskTable::query()
				->setSelect(['WORKFLOW_ID'])
				->setFilter($filter)
				->whereNull('WORKFLOW_INSTANCE.ID')
				->setOrder(['TASK_USERS.TASK_ID' => 'DESC'])
				->setLimit(1)
				->getQuery()
		;

		$tasksQuery =
			Bizproc\Workflow\Task\TaskTable::query()
				->setSelect(['ID', 'CREATED_DATE', 'MODIFIED', 'ACTIVITY_NAME'])
				->setFilter([
					'=TASK_USERS.USER_ID' => $userId,
					'=WORKFLOW_ID' => new Main\DB\SqlExpression("($previousWorkflowIdSubquery)"),
				])
				// the legacy filter array widens != 0 of an integer column into a branch by IS NOT NULL,
				// and STATUS is declared NOT NULL DEFAULT 0
				->where('TASK_USERS.STATUS', '!=', CBPTaskUserStatus::Waiting)
				->setOrder(['MODIFIED' => 'ASC'])
		;

		return $tasksQuery->fetchAll();
	}

	private static function getNeededTaskByActivityName(string $activityName, array $previousTasks): ?array
	{
		foreach ($previousTasks as $task)
		{
			if ($task["ACTIVITY_NAME"] === $activityName)
			{
				return static::getLastCompletedParallelTask($task, $previousTasks);
			}
		}

		return null;
	}

	private static function getLastCompletedParallelTask(array $neededTask, array $previousTasks): array
	{
		foreach ($previousTasks as $task)
		{
			if (
				(!is_null($task['CREATED_DATE']) && !is_null($neededTask['CREATED_DATE']))
				&& $task['CREATED_DATE']->getTimestamp() - $neededTask['CREATED_DATE']->getTimestamp() <= 2
				&& $task['MODIFIED'] > $neededTask['MODIFIED']
			)
			{
				$neededTask = $task;
			}
		}

		return $neededTask;
	}

	private static function setSearchContent($status, $taskId, $taskData): void
	{
		try
		{
			switch ($status)
			{
				case CBPTaskChangedStatus::Add:
					Bizproc\Workflow\Task\TaskSearchContentTable::add([
						'TASK_ID' => $taskId,
						'WORKFLOW_ID' => $taskData['WORKFLOW_ID'],
						'SEARCH_CONTENT' => $taskData['NAME'] . ' ' . ($taskData['DESCRIPTION'] ?? ''),
					]);
					break;
				case CBPTaskChangedStatus::Update:
					if (!empty($taskData['NAME']) && !empty($taskData['DESCRIPTION']))
					{
						Bizproc\Workflow\Task\TaskSearchContentTable::update(
							$taskId,
							[
								'SEARCH_CONTENT' => $taskData['NAME'] . ' ' . $taskData['DESCRIPTION'],
							]
						);
					}
					break;
				case CBPTaskChangedStatus::Delete:
					Bizproc\Workflow\Task\TaskSearchContentTable::delete($taskId);
					break;
			}
		}
		catch (Main\DB\SqlQueryException $e)
		{
			//skip operation, empty search content
		}
	}

	private static function incrementUserTaskCounter(int $userId): void
	{
		$userCounters = new Bizproc\Workflow\WorkflowUserCounters($userId);
		$userCounters->incrementTask();
	}

	private static function decrementUserTaskCounter(int $userId): void
	{
		$userCounters = new Bizproc\Workflow\WorkflowUserCounters($userId);
		$userCounters->decrementTask();
	}
}

class CBPTaskResult extends CDBResult
{
	private static $classesList = [
		...Bizproc\BaseType\Value\UnserializeAllowedClasses::DATE_VALUES,
		Main\Web\Uri::class,
	];

	/**
	 * Fills the page of the result as the legacy navigation of CDBResult does, but with rows loaded by the callback.
	 *
	 * @param int $count Total number of rows (groups for a grouped query).
	 * @param array $navParams Legacy navigation parameters (nPageSize, iNumPage, bShowAll...).
	 * @param callable(int, ?int): array $loadPage Returns the rows by an offset and a limit (null - all rows).
	 * @param string $sql Query text without limit and offset for SubstitutionFunction.
	 */
	private function navigateRows(int $count, array $navParams, callable $loadPage, string $sql = ''): void
	{
		if (isset($navParams['SubstitutionFunction']))
		{
			$navParams['SubstitutionFunction']($this, $sql, $count, $navParams);

			return;
		}

		$descPageNumbering = $navParams['bDescPageNumbering'] ?? false;

		$this->InitNavStartVars($navParams);
		$this->NavRecordCount = $count;

		if ($this->NavShowAll)
		{
			$this->NavPageSize = $this->NavRecordCount;
		}

		$this->NavPageCount = ($this->NavPageSize > 0 ? floor($this->NavRecordCount / $this->NavPageSize) : 0);
		if ($descPageNumbering)
		{
			$makeweight = 0;
			if ($this->NavPageSize > 0)
			{
				$makeweight = ($this->NavRecordCount % $this->NavPageSize);
			}
			if ($this->NavPageCount == 0 && $makeweight > 0)
			{
				$this->NavPageCount = 1;
			}

			$this->calculatePageNumber($this->NavPageCount);
			$this->resetSessionNavVars();

			$firstRecord = 0;
			if ($this->NavPageNomer != $this->NavPageCount)
			{
				$firstRecord += $makeweight;
			}

			$firstRecord += ($this->NavPageCount - $this->NavPageNomer) * $this->NavPageSize;
			$lastRecord = $makeweight + ($this->NavPageCount - $this->NavPageNomer + 1) * $this->NavPageSize;
		}
		else
		{
			if ($this->NavPageSize > 0 && ($this->NavRecordCount % $this->NavPageSize > 0))
			{
				$this->NavPageCount++;
			}

			$this->calculatePageNumber(1, true, (bool)($navParams['checkOutOfRange'] ?? false));
			$this->resetSessionNavVars();
			if ($this->NavPageNomer === null)
			{
				return;
			}

			$firstRecord = $this->NavPageSize * ($this->NavPageNomer - 1);
			$lastRecord = $this->NavPageSize * $this->NavPageNomer;
		}

		$additionalRecords = (int)($navParams['iNavAddRecords'] ?? 0);

		$rows = $this->NavShowAll
			? $loadPage(0, null)
			: $loadPage((int)$firstRecord, (int)($lastRecord - $firstRecord + $additionalRecords))
		;

		$pageRows = [];
		$addRows = [];
		$pageSize = (int)($lastRecord - $firstRecord);
		foreach (array_values($rows) as $index => $row)
		{
			if ($pageSize > 0 && $index >= $pageSize)
			{
				$addRows[] = $row;
			}
			else
			{
				$pageRows[] = $row;
			}
		}

		$this->arResult = (!empty($pageRows) ? $pageRows : false);
		$this->arResultAdd = (!empty($addRows) ? $addRows : false);
		$this->nSelectedCount = $count;
		$this->bDescPageNumbering = $descPageNumbering;
		$this->bFromLimited = true;
	}

	/**
	 * The legacy copy of the navigated result carried neither the session keys nor the anchor.
	 */
	private function resetSessionNavVars(): void
	{
		$this->SESS_SIZEN = null;
		$this->SESS_PAGEN = null;
		$this->SESS_ALL = null;
		$this->add_anchor = '';
	}

	function fetch()
	{
		$res = parent::Fetch();

		if ($res)
		{
			if (!empty($res["PARAMETERS"]))
			{
				$res["PARAMETERS"] = unserialize($res["PARAMETERS"], ['allowed_classes' => self::$classesList]);
			}
		}

		return $res;
	}

	function getNext($bTextHtmlAuto=true, $use_tilda=true)
	{
		$res = parent::GetNext($bTextHtmlAuto, $use_tilda);

		if ($res)
		{
			if (!empty($res["DESCRIPTION"]))
			{
				$res["DESCRIPTION"] = CBPHelper::convertBBtoText($res["DESCRIPTION"]);
			}
		}

		return $res;
	}

	/**
	 * @deprecated
	 * @param $text
	 * @return array|string|string[]|null
	 */
	function convertBBCode($text)
	{
		$text = preg_replace(
			"'(?<=^|[\s.,;:!?\#\-\*\|\[\(\)\{\}]|\s)((http|https|news|ftp|aim|mailto)://[\.\-\_\:a-z0-9\@]([^\"\s\'\[\]\{\}])*)'is",
			"[url]\\1[/url]",
			$text
		);

		$text = preg_replace_callback("#\[img\](.+?)\[/img\]#i", array($this, "ConvertBCodeImageTag"), $text);

		$text = preg_replace_callback(
			"/\[url\]([^\]]+?)\[\/url\]/iu",
			array($this, "ConvertBCodeAnchorTag"),
			$text
		);
		$text = preg_replace_callback(
			"/\[url\s*=\s*([^\]]+?)\s*\](.*?)\[\/url\]/iu",
			array($this, "ConvertBCodeAnchorTag"),
			$text
		);

		$text = preg_replace(
			array(
				"/\[b\](.+?)\[\/b\]/isu",
				"/\[i\](.+?)\[\/i\]/isu",
				"/\[s\](.+?)\[\/s\]/isu",
				"/\[u\](.+?)\[\/u\]/isu",
			),
			array(
				"<b>\\1</b>",
				"<i>\\1</i>",
				"<s>\\1</s>",
				"<u>\\1</u>",
			),
			$text
		);

		return $text;
	}

	/**
	 * @deprecated
	 * @param string $url
	 * @return string
	 */
	function convertBCodeImageTag($url = "")
	{
		if (is_array($url))
			$url = $url[1];
		$url = trim($url);
		if ($url == '')
			return "";

		$extension = preg_replace("/^.*\.(\S+)$/u", "\\1", $url);
		$extension = mb_strtolower($extension);
		$extension = preg_quote($extension, "/");

		$bErrorIMG = False;

		if (preg_match("/[?&;]/u", $url))
			$bErrorIMG = True;
		if (!$bErrorIMG && !preg_match("/$extension(\||\$)/u", "gif|jpg|jpeg|png"))
			$bErrorIMG = True;
		if (!$bErrorIMG && !preg_match("/^((http|https|ftp)\:\/\/[-_:.a-z0-9@]+)*(\/[-_+\/=:.a-z0-9@%]+)$/iu", $url))
			$bErrorIMG = True;

		if ($bErrorIMG)
			return "[img]".$url."[/img]";

		return '<img src="'.$url.'" border="0" />';
	}

	/**
	 * @deprecated
	 * @param $url
	 * @param string $text
	 * @return string
	 */
	function convertBCodeAnchorTag($url, $text = '')
	{
		if (is_array($url))
		{
			$text = isset($url[2]) ? $url[2] : $url[1];
			$url = $url[1];
		}

		$result = "";

		if ($url === $text)
		{
			$arUrl = explode(", ", $url);
			$arText = $arUrl;
		}
		else
		{
			$arUrl = array($url);
			$arText = array($text);
		}

		for ($i = 0, $n = count($arUrl); $i < $n; $i++)
		{
			$url = $arUrl[$i];
			$text = $arText[$i];

			$text = str_replace("\\\"", "\"", $text);
			$end = "";

			if (preg_match("/([\.,\?]|&#33;)$/u", $url, $match))
			{
				$end = $match[1];
				$url = preg_replace("/([\.,\?]|&#33;)$/u", "", $url);
				$text = preg_replace("/([\.,\?]|&#33;)$/u", "", $text);
			}

			$url = preg_replace(
				array("/&amp;/u", "/javascript:/iu"),
				array("&", "java script&#58; "),
				$url
			);
			if (mb_substr($url, 0, 1) != "/" && !preg_match("/^(http|news|https|ftp|aim|mailto)\:\/\//iu", $url))
				$url = 'http://'.$url;
			if (!preg_match("/^((http|https|news|ftp|aim):\/\/[-_:.a-z0-9@]+)*([^\"\'])+$/iu", $url))
				return $text." (".$url.")".$end;

			$text = preg_replace(
				array("/&amp;/iu", "/javascript:/iu"),
				array("&", "javascript&#58; "),
				$text
			);

			if ($result !== "")
				$result .= ", ";

			$result .= "<a href=\"".$url."\" target='_blank'>".$text."</a>".$end;
		}

		return $result;
	}

}
