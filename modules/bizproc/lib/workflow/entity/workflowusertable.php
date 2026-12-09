<?php

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Bizproc\Integration\Im\ChatMemberSync;
use Bitrix\Bizproc\Internal\Service\WorkflowState\TasksPresence;
use Bitrix\Bizproc\Workflow\Task\TaskSearchContentTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;
use Bitrix\Bizproc\Integration\Push\WorkflowPush;

/**
 * Class WorkflowUserTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowUser_Query query()
 * @method static EO_WorkflowUser_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowUser_Result getById($id)
 * @method static EO_WorkflowUser_Result getList(array $parameters = [])
 * @method static EO_WorkflowUser_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUser createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUser_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUser wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUser_Collection wakeUpCollection($rows)
 */
class WorkflowUserTable extends DataManager
{
	use \Bitrix\Main\ORM\Data\Internal\MergeTrait;
	use \Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
	use \Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
	use \Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;

	public const WORKFLOW_STATUS_ACTIVE = 0;
	public const WORKFLOW_STATUS_COMPLETED = 1;

	public const TASK_STATUS_NONE = 0;
	public const TASK_STATUS_COMPLETED = 1;
	public const TASK_STATUS_ACTIVE = 2;

	private const MERGE_CHUNK_SIZE = 500;
	private const CONVERT_PAGE_SIZE = 500;

	private static array $touchedAuthors = [];


	public static function getTableName()
	{
		return 'b_bp_workflow_user';
	}

	public static function getMap()
	{
		return [
			(new IntegerField('USER_ID'))
				->configurePrimary()
			,
			(new StringField('WORKFLOW_ID'))
				->configureSize(32)
				->configurePrimary()
			,
			(new IntegerField('IS_AUTHOR'))
				->configureNullable(false)
			,
			(new IntegerField('WORKFLOW_STATUS'))
				->configureNullable(false)
			,
			(new IntegerField('TASK_STATUS'))
				->configureNullable(false)
			,
			(new DatetimeField('MODIFIED'))
				->configureNullable(false)
			,
			(new Reference(
				'FILTER',
				WorkflowFilterTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.WORKFLOW_ID')
			))
				->configureJoinType(Join::TYPE_INNER)
			,
			(new Reference(
				'COMMENTS',
				WorkflowUserCommentTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.WORKFLOW_ID')
					->whereColumn('this.USER_ID', 'ref.USER_ID')
			)),
			(new Reference('WORKFLOW_STATE',
				WorkflowStateTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.ID')
			)),
			(new Reference(
				'SEARCH_CONTENT',
				TaskSearchContentTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.WORKFLOW_ID')
			))
				->configureJoinType(Join::TYPE_INNER)
			,
		];
	}

	/**
	 * @internal
	 * @param \CBPWorkflow $workflow
	 * @param int $status
	 * @return bool
	 */
	public static function syncOnWorkflowUpdated(\CBPWorkflow $workflow, int $status): bool
	{
		$workflowId = $workflow->getInstanceId();
		$writtenInPass = TasksPresence::takeWrittenInPass($workflowId);
		$observerIds = static::getObserverIds($workflow);
		$hasTasks = TasksPresence::hasTasks(
			$workflowId,
			$workflow->getRootActivity(),
			$workflow->isNew(),
			$status,
			!empty($observerIds),
		);

		if ($hasTasks === false)
		{
			if (
				!$observerIds
				&& !static::isLiveFeedProcess($workflow->getDocumentId())
				&& !static::hasAuthorRowToComplete($workflow, $status)
			)
			{
				return false;
			}

			$users = static::getTaskUsers($workflowId, withTasks: false);
		}
		else
		{
			$users = static::getTaskUsers($workflowId);
			$hasUsers = !empty($users) || static::hasStoredUsers($workflowId);

			if (!$hasUsers && !$observerIds && !static::isLiveFeedProcess($workflow->getDocumentId()))
			{
				return false;
			}
		}

		$users = static::withObservers($users, $observerIds);

		$authorId = $workflow->getStartedBy();
		$workflowStatus = \CBPWorkflowStatus::isFinished($status)
			? static::WORKFLOW_STATUS_COMPLETED
			: static::WORKFLOW_STATUS_ACTIVE
		;

		if ($authorId)
		{
			$users[$authorId]['IS_AUTHOR'] ??= 1;
		}

		foreach ($users as $id => $user)
		{
			$users[$id]['WORKFLOW_STATUS'] = $workflowStatus;
			$users[$id]['IS_AUTHOR'] ??= 0;
		}

		static::syncUsers($workflowId, $users, $writtenInPass);

		return true;
	}

	public static function syncOnTaskUpdated(string $workflowId): array
	{
		$users = static::withObservers(
			static::getTaskUsers($workflowId),
			WorkflowObserverTable::getUserIds($workflowId),
		);

		return static::syncUsers($workflowId, $users);
	}

	/**
	 * Marks the rows of a workflow that will not run any more, as its instance is gone, as of a finished process.
	 *
	 * @internal
	 */
	public static function completeWorkflow(string $workflowId): void
	{
		$userIds = array_column(
			static::getList([
				'select' => ['USER_ID'],
				'filter' => [
					'=WORKFLOW_ID' => $workflowId,
					'=WORKFLOW_STATUS' => static::WORKFLOW_STATUS_ACTIVE,
				],
			])->fetchAll(),
			'USER_ID',
		);

		static::updateOnSync(
			$workflowId,
			array_fill_keys(
				array_map('intval', $userIds),
				['WORKFLOW_STATUS' => static::WORKFLOW_STATUS_COMPLETED],
			),
		);
	}

	/**
	 * Syncs the participant row of one user after his observation of the process changed. The rows of the others
	 * are not touched; the stored row of the author is never touched unless he is an executor or an observer.
	 *
	 * @internal
	 */
	public static function syncObserver(string $workflowId, int $userId): void
	{
		$state = WorkflowStateTable::query()
			->setSelect(['STARTED_BY', 'INSTANCE_ID' => 'INSTANCE.ID'])
			->where('ID', $workflowId)
			->setLimit(1)
			->fetch()
		;
		if (!$state)
		{
			return;
		}

		$authorId = (int)$state['STARTED_BY'];
		$stored = static::getStoredUser($workflowId, $userId);
		$taskStatus = \CBPTaskService::getWorkflowUsers($workflowId)[$userId] ?? null;

		if ($taskStatus !== null)
		{
			$desired = [
				'TASK_STATUS' => $taskStatus === \CBPTaskUserStatus::Waiting
					? static::TASK_STATUS_ACTIVE
					: static::TASK_STATUS_COMPLETED
				,
			];
		}
		elseif (in_array($userId, WorkflowObserverTable::getUserIds($workflowId), true))
		{
			$desired = ['TASK_STATUS' => static::TASK_STATUS_NONE];
		}
		elseif ($userId === $authorId && $stored !== null)
		{
			return;
		}
		else
		{
			$desired = null;
		}

		if ($desired === null)
		{
			if ($stored !== null)
			{
				self::deleteOnSync($workflowId, [$userId => $stored]);
				ChatMemberSync::apply($workflowId, [], [], [$userId]);
			}

			return;
		}

		$desired['IS_AUTHOR'] = $userId === $authorId ? 1 : 0;
		$desired['WORKFLOW_STATUS'] = $state['INSTANCE_ID'] === null && !self::isRunningInThisHit($workflowId)
			? static::WORKFLOW_STATUS_COMPLETED
			: static::WORKFLOW_STATUS_ACTIVE
		;

		if ($stored === null)
		{
			self::addOnSync($workflowId, [$userId => $desired]);
			ChatMemberSync::apply($workflowId, [$userId], [], []);
		}
		elseif (!static::isEqualUser($desired, $stored))
		{
			static::update(
				['USER_ID' => $userId, 'WORKFLOW_ID' => $workflowId],
				[...$desired, 'MODIFIED' => new DateTime()],
			);
			WorkflowPush::pushUpdated($workflowId, [$userId]);
		}
	}

	public static function getUserIdsByWorkflowId(string $workflowId): array
	{
		$result = static::getList([
			'select' => ['USER_ID'],
			'filter' => ['=WORKFLOW_ID' => $workflowId],
		])->fetchAll();

		$ids = array_column($result, 'USER_ID');
		return array_map(
			static fn($id) => (int)$id,
			$ids,
		);
	}

	public static function touchWorkflowUsers(string $workflowId, array $userIds): void
	{
		static::updateOnSync(
			$workflowId,
			array_fill_keys($userIds, [/* MODIFIED = new DateTime() */])
		);
	}

	public static function touchAuthor(string $workflowId): void
	{
		if ($workflowId === '' || isset(static::$touchedAuthors[$workflowId]))
		{
			return;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$sql = (new SqlExpression(
			'UPDATE ?# SET ?# = ' . $sqlHelper->getCurrentDateTimeFunction()
			. ' WHERE ?# = ?s AND ?# = ?i AND ?# = ?i',
			static::getTableName(),
			'MODIFIED',
			'WORKFLOW_ID',
			$workflowId,
			'IS_AUTHOR',
			1,
			'WORKFLOW_STATUS',
			static::WORKFLOW_STATUS_ACTIVE,
		))->compile();

		$connection->queryExecute($sql);

		static::$touchedAuthors[$workflowId] = true;
	}

	/**
	 * A workflow in its first hit has a state but no instance row until its first save.
	 */
	private static function isRunningInThisHit(string $workflowId): bool
	{
		$runtime = \CBPRuntime::getRuntime();

		return $runtime->hasWorkflow($workflowId) && !$runtime->getWorkflow($workflowId)->isFinished();
	}

	/**
	 * @return list<int> observers of the workflow; a workflow created in this process gets none without a query
	 *   unless observers were added to it in this process
	 */
	private static function getObserverIds(\CBPWorkflow $workflow): array
	{
		$workflowId = $workflow->getInstanceId();
		if ($workflow->isNew() && !WorkflowObserverTable::wasAddedInPass($workflowId))
		{
			return [];
		}

		return WorkflowObserverTable::getUserIds($workflowId);
	}

	/**
	 * Whether the finished workflow without tasks keeps an active row of the author, the one left by its removed
	 * observers. A workflow created in this process gets the answer without a query unless observers were added to
	 * it in this process.
	 */
	private static function hasAuthorRowToComplete(\CBPWorkflow $workflow, int $status): bool
	{
		$workflowId = $workflow->getInstanceId();
		if (
			!\CBPWorkflowStatus::isFinished($status)
			|| ($workflow->isNew() && !WorkflowObserverTable::wasAddedInPass($workflowId))
		)
		{
			return false;
		}

		$row = static::query()
			->setSelect(['USER_ID'])
			->where('WORKFLOW_ID', $workflowId)
			->where('IS_AUTHOR', 1)
			->where('WORKFLOW_STATUS', static::WORKFLOW_STATUS_ACTIVE)
			->setLimit(1)
			->fetch()
		;

		return (bool)$row;
	}

	/**
	 * Adds the observers without a task to the participants; a participant of a task keeps his row as it is.
	 *
	 * @param list<int> $observerIds
	 */
	private static function withObservers(array $users, array $observerIds): array
	{
		foreach ($observerIds as $userId)
		{
			$users[$userId] ??= ['TASK_STATUS' => static::TASK_STATUS_NONE];
		}

		return $users;
	}

	private static function isLiveFeedProcess(array $documentId): bool
	{
		return ($documentId[0] ?? '') === 'lists' && ($documentId[1] ?? '') === 'BizprocDocument';
	}

	private static function getTaskUsers(string $workflowId, bool $withTasks = true): array
	{
		$taskUsers = $withTasks ? \CBPTaskService::getWorkflowUsers($workflowId) : [];
		$users = [];

		foreach ($taskUsers as $id => $taskStatus)
		{
			$users[$id] = [
				'TASK_STATUS' => $taskStatus === \CBPTaskUserStatus::Waiting
					? static::TASK_STATUS_ACTIVE
					: static::TASK_STATUS_COMPLETED
				,
			];
		}

		$authorId = static::getAuthorId($workflowId);
		if ($authorId && !isset($users[$authorId]))
		{
			$users[$authorId] = [
				'TASK_STATUS' => static::TASK_STATUS_NONE,
			];
		}

		return $users;
	}

	/**
	 * @param list<int> $writtenInPass users whose rows were written in this process when their task was created
	 */
	private static function syncUsers(string $workflowId, array $users, array $writtenInPass = []): array
	{
		$stored = static::getStoredUsers($workflowId);

		$toDelete = array_diff_key($stored, $users);
		$toAdd = array_diff_key($users, $stored);
		$toUpdate = array_intersect_key($users, $stored);

		self::deleteOnSync($workflowId, $toDelete);
		self::addOnSync($workflowId, $toAdd);
		self::updateOnSync($workflowId, $toUpdate, $stored, $writtenInPass);

		ChatMemberSync::apply(
			$workflowId,
			array_keys($toAdd),
			array_keys($toUpdate),
			array_keys($toDelete),
		);

		return [array_keys($toAdd), array_keys($toUpdate), array_keys($toDelete)];
	}

	private static function getAuthorId(string $workflowId): int
	{
		$result = static::getList([
			'select' => ['USER_ID'],
			'filter' => [
				'=WORKFLOW_ID' => $workflowId,
				'=IS_AUTHOR' => 1,
			],
		])->fetch();

		return (int)($result['USER_ID'] ?? 0);
	}

	private static function deleteOnSync(string $workflowId, array $toDelete): void
	{
		if (!$toDelete)
		{
			return;
		}

		$deleted = array_keys($toDelete);
		foreach ($deleted as $userId)
		{
			static::delete([
				'USER_ID' => $userId,
				'WORKFLOW_ID' => $workflowId,
			]);
		}

		WorkflowUserCommentTable::deleteUsersByWorkflow($deleted, $workflowId);
		WorkflowPush::pushDeleted($workflowId, $deleted);
	}

	private static function addOnSync(string $workflowId, array $toAdd): void
	{
		if (!$toAdd)
		{
			return;
		}

		foreach ($toAdd as $userId => $user)
		{
			$update = [
				'IS_AUTHOR' => $user['IS_AUTHOR'] ?? 0,
				'WORKFLOW_STATUS' => $user['WORKFLOW_STATUS'] ?? static::WORKFLOW_STATUS_ACTIVE,
				'TASK_STATUS' => $user['TASK_STATUS'] ?? static::TASK_STATUS_NONE,
				'MODIFIED' => new DateTime(),
			];

			static::merge(
				[
					'USER_ID' => $userId,
					'WORKFLOW_ID' => $workflowId,
					...$update,
				],
				$update,
			);
		}

		WorkflowPush::pushAdded($workflowId, array_keys($toAdd));
	}

	private static function updateOnSync(
		string $workflowId,
		array $toUpdate,
		?array $stored = null,
		array $writtenInPass = [],
	): void
	{
		if (!$toUpdate)
		{
			return;
		}

		$modified = new DateTime();
		$writtenInPass = array_flip($writtenInPass);

		foreach ($toUpdate as $userId => $user)
		{
			if (
				isset($stored[$userId])
				&& ($user['TASK_STATUS'] !== static::TASK_STATUS_ACTIVE || isset($writtenInPass[$userId]))
				&& static::isEqualUser($user, $stored[$userId])
			)
			{
				unset($toUpdate[$userId]);
				continue;
			}

			$user['MODIFIED'] ??= $modified;

			static::update(
				[
					'USER_ID' => $userId,
					'WORKFLOW_ID' => $workflowId,
				],
				$user
			);
		}

		WorkflowPush::pushUpdated($workflowId, array_keys($toUpdate));
	}

	private static function isEqualUser(array $userA, array $userB): bool
	{
		return (
			($userA['IS_AUTHOR'] ?? null) === ($userB['IS_AUTHOR'] ?? null)
			&& ($userA['WORKFLOW_STATUS'] ?? null) === ($userB['WORKFLOW_STATUS'] ?? null)
			&& ($userA['TASK_STATUS'] ?? null) === ($userB['TASK_STATUS'] ?? null)
		);
	}

	private static function getStoredUsers(string $workflowId): array
	{
		$result = static::getList([
			'select' => ['USER_ID', 'IS_AUTHOR', 'WORKFLOW_STATUS', 'TASK_STATUS'],
			'filter' => ['=WORKFLOW_ID' => $workflowId],
		]);

		$users = [];

		while ($row = $result->fetch())
		{
			$users[(int)$row['USER_ID']] = [
				'IS_AUTHOR' => (int)$row['IS_AUTHOR'],
				'WORKFLOW_STATUS' => (int)$row['WORKFLOW_STATUS'],
				'TASK_STATUS' => (int)$row['TASK_STATUS'],
			];
		}

		return $users;
	}

	private static function getStoredUser(string $workflowId, int $userId): ?array
	{
		$row = static::getList([
			'select' => ['IS_AUTHOR', 'WORKFLOW_STATUS', 'TASK_STATUS'],
			'filter' => [
				'=WORKFLOW_ID' => $workflowId,
				'=USER_ID' => $userId,
			],
			'limit' => 1,
		])->fetch();

		if (!$row)
		{
			return null;
		}

		return [
			'IS_AUTHOR' => (int)$row['IS_AUTHOR'],
			'WORKFLOW_STATUS' => (int)$row['WORKFLOW_STATUS'],
			'TASK_STATUS' => (int)$row['TASK_STATUS'],
		];
	}

	private static function hasStoredUsers(string $workflowId): bool
	{
		return static::getCount(['=WORKFLOW_ID' => $workflowId]) > 0;
	}

	public static function deleteByWorkflow(string $workflowId): array
	{
		$stored = static::getStoredUsers($workflowId);
		self::deleteOnSync($workflowId, $stored);

		return array_keys($stored);
	}

	public static function onDocumentDelete(array $docId): void
	{
		$stateIds = WorkflowStateTable::getIdsByDocument($docId, 1000);

		if (!$stateIds)
		{
			return;
		}

		WorkflowObserverTable::deleteByWorkflowIds(array_map('strval', $stateIds));
		static::deleteByFilter(['@WORKFLOW_ID' => $stateIds]);
	}

	public static function convertUserProcesses(int $userId): void
	{
		static::deleteByFilter(['=USER_ID' => $userId]);

		$lastStateId = null;
		do
		{
			[$rows, $lastStateId] = static::getAuthoredLiveFeedRows($userId, $lastStateId);
			static::mergeUserRows($userId, $rows);
		}
		while ($lastStateId !== null);

		$lastTaskId = 0;
		do
		{
			[$rows, $lastTaskId] = static::getActiveTaskRows($userId, $lastTaskId);
			static::mergeUserRows($userId, $rows);
		}
		while ($lastTaskId !== null);

		$lastObservedId = null;
		do
		{
			[$rows, $lastObservedId] = static::getObservedRows($userId, $lastObservedId);
			static::mergeUserRows($userId, $rows);
		}
		while ($lastObservedId !== null);

		//convert other tasks
		\Bitrix\Bizproc\Worker\Task\UserToWorkflowStepper::bindUser($userId);
	}

	/**
	 * Writes the rows of the user in batches. A row of a new process takes the defaults for the fields
	 * it does not carry, a row of a stored process keeps the stored values of those fields.
	 * A row carrying TASK_STATUS over a stored row that came from tasks (stored TASK_STATUS is not NONE)
	 * is collapsed with it: an active task outweighs a completed one, the latest date wins.
	 *
	 * @internal
	 * @param array<string, array> $rows fields by workflow id, MODIFIED is required
	 */
	public static function mergeUserRows(int $userId, array $rows): void
	{
		$defaults = [
			'IS_AUTHOR' => 0,
			'WORKFLOW_STATUS' => static::WORKFLOW_STATUS_ACTIVE,
			'TASK_STATUS' => static::TASK_STATUS_NONE,
		];

		foreach (array_chunk($rows, self::MERGE_CHUNK_SIZE, true) as $chunk)
		{
			$workflowIds = array_map('strval', array_keys($chunk));
			$stored = static::getStoredRowsOfUser($userId, $workflowIds);

			$toMerge = [];
			foreach ($chunk as $workflowId => $row)
			{
				$workflowId = (string)$workflowId;
				$storedRow = $stored[$workflowId] ?? [];

				if (
					isset($row['TASK_STATUS'])
					&& ($storedRow['TASK_STATUS'] ?? static::TASK_STATUS_NONE) !== static::TASK_STATUS_NONE
				)
				{
					$row['TASK_STATUS'] = max($row['TASK_STATUS'], $storedRow['TASK_STATUS']);
					$row['MODIFIED'] = static::getLaterDate($storedRow['MODIFIED'], $row['MODIFIED']);
				}

				$toMerge[] = [
					...$defaults,
					...$storedRow,
					...$row,
					'USER_ID' => $userId,
					'WORKFLOW_ID' => $workflowId,
				];
			}

			static::addMergeMulti($toMerge, true);
		}
	}

	/**
	 * @internal
	 */
	public static function getLaterDate(?DateTime $first, DateTime $second): DateTime
	{
		return ($first && $first->getTimestamp() >= $second->getTimestamp()) ? $first : $second;
	}

	/**
	 * @return array{0: array<string, array>, 1: ?string} a page of author rows by workflow id and the id
	 *     to continue after, null on the last page
	 */
	private static function getAuthoredLiveFeedRows(int $userId, ?string $afterId): array
	{
		$query = WorkflowStateTable::query()
			->setSelect(['ID', 'MODIFIED', 'INSTANCE_ID' => 'INSTANCE.ID'])
			->where('STARTED_BY', $userId)
			->where('MODULE_ID', 'lists')
			->where('ENTITY', 'BizprocDocument')
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::CONVERT_PAGE_SIZE)
		;
		if ($afterId !== null)
		{
			$query->where('ID', '>', $afterId);
		}

		$result = $query->exec();

		$rows = [];
		$lastId = null;
		while ($state = $result->fetch())
		{
			$lastId = (string)$state['ID'];
			$rows[$lastId] = [
				'IS_AUTHOR' => 1,
				'WORKFLOW_STATUS' => $state['INSTANCE_ID'] === null
					? static::WORKFLOW_STATUS_COMPLETED
					: static::WORKFLOW_STATUS_ACTIVE
				,
				'MODIFIED' => $state['MODIFIED'] instanceof DateTime ? $state['MODIFIED'] : new DateTime(),
			];
		}

		return [$rows, count($rows) < self::CONVERT_PAGE_SIZE ? null : $lastId];
	}

	/**
	 * @return array{0: array<string, array>, 1: ?int} a page of active task rows by workflow id, with the latest
	 *     date of the active tasks of the page, and the id to continue after, null on the last page
	 */
	private static function getActiveTaskRows(int $userId, int $afterId): array
	{
		$query = TaskUserTable::query()
			->setSelect(['ID', 'DATE_UPDATE', 'WORKFLOW_ID' => 'USER_TASKS.WORKFLOW_ID'])
			->where('USER_ID', $userId)
			->where('STATUS', \CBPTaskUserStatus::Waiting)
			->setOrder(['ID' => 'ASC'])
			->setLimit(self::CONVERT_PAGE_SIZE)
		;
		if ($afterId > 0)
		{
			$query->where('ID', '>', $afterId);
		}

		$result = $query->exec();

		$rows = [];
		$count = 0;
		$lastId = $afterId;
		while ($task = $result->fetch())
		{
			$count++;
			$lastId = (int)$task['ID'];

			$workflowId = (string)$task['WORKFLOW_ID'];
			if ($workflowId === '')
			{
				continue;
			}

			$date = $task['DATE_UPDATE'] instanceof DateTime ? $task['DATE_UPDATE'] : new DateTime();
			$rows[$workflowId] = [
				'TASK_STATUS' => static::TASK_STATUS_ACTIVE,
				'MODIFIED' => static::getLaterDate($rows[$workflowId]['MODIFIED'] ?? null, $date),
			];
		}

		return [$rows, $count < self::CONVERT_PAGE_SIZE ? null : $lastId];
	}

	/**
	 * @return array{0: array<string, array>, 1: ?string} a page of observation rows by workflow id and the id
	 *     to continue after, null on the last page
	 */
	private static function getObservedRows(int $userId, ?string $afterWorkflowId): array
	{
		$query = WorkflowObserverTable::query()
			->setSelect([
				'WORKFLOW_ID',
				'STARTED_BY' => 'STATE.STARTED_BY',
				'MODIFIED' => 'STATE.MODIFIED',
				'INSTANCE_ID' => 'STATE.INSTANCE.ID',
			])
			->registerRuntimeField(
				(new Reference(
					'STATE',
					WorkflowStateTable::class,
					Join::on('this.WORKFLOW_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER)
			)
			->where('USER_ID', $userId)
			->setOrder(['WORKFLOW_ID' => 'ASC'])
			->setLimit(self::CONVERT_PAGE_SIZE)
		;
		if ($afterWorkflowId !== null)
		{
			$query->where('WORKFLOW_ID', '>', $afterWorkflowId);
		}

		$result = $query->exec();

		$rows = [];
		$lastId = null;
		while ($observed = $result->fetch())
		{
			$lastId = (string)$observed['WORKFLOW_ID'];
			$rows[$lastId] = [
				'TASK_STATUS' => static::TASK_STATUS_NONE,
				'IS_AUTHOR' => (int)$observed['STARTED_BY'] === $userId ? 1 : 0,
				'WORKFLOW_STATUS' => $observed['INSTANCE_ID'] === null
					? static::WORKFLOW_STATUS_COMPLETED
					: static::WORKFLOW_STATUS_ACTIVE
				,
				'MODIFIED' => $observed['MODIFIED'] instanceof DateTime ? $observed['MODIFIED'] : new DateTime(),
			];
		}

		return [$rows, count($rows) < self::CONVERT_PAGE_SIZE ? null : $lastId];
	}

	private static function getStoredRowsOfUser(int $userId, array $workflowIds): array
	{
		$result = static::getList([
			'select' => ['WORKFLOW_ID', 'IS_AUTHOR', 'WORKFLOW_STATUS', 'TASK_STATUS', 'MODIFIED'],
			'filter' => [
				'=USER_ID' => $userId,
				'@WORKFLOW_ID' => $workflowIds,
			],
		]);

		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[(string)$row['WORKFLOW_ID']] = [
				'IS_AUTHOR' => (int)$row['IS_AUTHOR'],
				'WORKFLOW_STATUS' => (int)$row['WORKFLOW_STATUS'],
				'TASK_STATUS' => (int)$row['TASK_STATUS'],
				'MODIFIED' => $row['MODIFIED'] instanceof DateTime ? $row['MODIFIED'] : null,
			];
		}

		return $rows;
	}
}
