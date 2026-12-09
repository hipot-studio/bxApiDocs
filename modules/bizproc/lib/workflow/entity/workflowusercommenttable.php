<?php

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Main\Application;
use Bitrix\Main\Entity\ExpressionField;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\Type\DateTime;

/**
 * Class WorkflowUserCommentTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowUserComment_Query query()
 * @method static EO_WorkflowUserComment_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowUserComment_Result getById($id)
 * @method static EO_WorkflowUserComment_Result getList(array $parameters = [])
 * @method static EO_WorkflowUserComment_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUserComment createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUserComment_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUserComment wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowUserComment_Collection wakeUpCollection($rows)
 */
class WorkflowUserCommentTable extends DataManager
{
	use DeleteByFilterTrait;
	public const COMMENT_TYPE_DEFAULT = 0;

	public const COMMENT_TYPE_SYSTEM = 1;

	public static function getTableName()
	{
		return 'b_bp_workflow_user_comment';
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
			(new IntegerField('UNREAD_CNT'))
				->configureNullable(false)
			,
			(new IntegerField('LAST_TYPE'))
				->configureNullable(false)
				->configureDefaultValue(0)
			,
			(new DatetimeField('MODIFIED'))
				->configureNullable(false)
			,
			new Reference(
				'WORKFLOW_USER',
				WorkflowUserTable::class,
				[
					'=this.WORKFLOW_ID' => 'ref.WORKFLOW_ID',
					'=this.USER_ID' => 'ref.USER_ID',
				],
			),
		];
	}

	/**
	 * Reached only while the chat of a process is unavailable: a portal that holds the discussion in a chat
	 * counts the unread from the chat itself, and the storage below is frozen to what it already holds.
	 */
	public static function incrementUnreadCounter(
		string $workflowId,
		array $userIds,
		int $commentType = self::COMMENT_TYPE_DEFAULT
	): void
	{
		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$modified = new DateTime();

		$tableName = static::getTableName();

		$insert = [
			'WORKFLOW_ID' => $workflowId,
			'UNREAD_CNT' => 1,
			'MODIFIED' => $modified,
			'LAST_TYPE' => $commentType,
		];
		$update = [
			'UNREAD_CNT' => new \Bitrix\Main\DB\SqlExpression('?#.?# + ?i', $tableName, 'UNREAD_CNT', 1),
			'MODIFIED' => $modified,
			'LAST_TYPE' => $commentType,
		];

		$primary = [
			'WORKFLOW_ID',
			'USER_ID',
		];

		foreach ($userIds as $userId)
		{
			$insert['USER_ID'] = $userId;

			$queries = $sqlHelper->prepareMerge($tableName, $primary, $insert, $update);

			foreach ($queries as $query)
			{
				$connection->queryExecute($query);
			}
		}
	}

	/**
	 * The counterpart of incrementUnreadCounter() and reached in the same one state. It takes the unread off
	 * by the date the row was last modified, so a comment deleted while its neighbours share that date takes
	 * their unread off with it - the behaviour of the old mechanism, kept whole where the old mechanism runs.
	 */
	public static function decrementUnreadCounterByDate(string $workflowId, DateTime $modified): array
	{
		$rows = static::getList([
			'filter' => [
				'=WORKFLOW_ID' => $workflowId,
				'=MODIFIED' => $modified,
			],
			'select' => ['USER_ID', 'UNREAD_CNT'],
		])->fetchAll();

		foreach ($rows as $row)
		{
			$key = [
				'WORKFLOW_ID' => $workflowId,
				'USER_ID' => $row['USER_ID'],
			];
			if ($row['UNREAD_CNT'] <= 1)
			{
				static::delete($key);

				continue;
			}

			static::update($key, [
				'UNREAD_CNT' => new \Bitrix\Main\DB\SqlExpression('?# - ?i', 'UNREAD_CNT', 1),
			]);
		}

		return array_map(
			static fn ($row) => (int)$row['USER_ID'],
			$rows,
		);
	}

	public static function verifyUserUnread(int $userId): void
	{
		$query = static::query()
			->setSelect(['WORKFLOW_ID'])
			->where('USER_ID', $userId)
			->whereNull('WORKFLOW_USER.USER_ID')
		;
		$workflowIds = array_column($query->fetchAll(), 'WORKFLOW_ID');

		if (!$workflowIds)
		{
			return;
		}

		static::deleteByFilter([
			'=USER_ID' => $userId,
			'@WORKFLOW_ID' => $workflowIds,
		]);
	}

	/**
	 * The same sum for a whole list of users, taken in one query. A user the storage holds nothing for is
	 * in the answer all the same, with a zero.
	 *
	 * @param array<int, int> $userIds
	 * @return array<int, int> user => unread left in the old storage
	 */
	public static function getCountUsersUnread(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($id) => $id > 0)));
		if (!$userIds)
		{
			return [];
		}

		$rows = static::query()
			->whereIn('USER_ID', $userIds)
			->setSelect(['USER_ID', new ExpressionField('SUM', 'SUM(%s)', 'UNREAD_CNT')])
			->setGroup(['USER_ID'])
			->fetchAll()
		;

		$unread = array_fill_keys($userIds, 0);
		foreach ($rows as $row)
		{
			$unread[(int)$row['USER_ID']] = (int)$row['SUM'];
		}

		return $unread;
	}

	public static function getCountUserUnread(int $userId): int
	{
		$row = static::query()
			->where('USER_ID', $userId)
			->setSelect([new ExpressionField('SUM', 'SUM(%s)', 'UNREAD_CNT')])
			->fetch()
		;

		return (int)($row['SUM'] ?? 0);
	}

	public static function deleteByWorkflow(string $workflowId): void
	{
		static::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);
	}

	public static function deleteUsersByWorkflow(array $userIds, string $workflowId): void
	{
		if (empty($userIds))
		{
			return;
		}

		static::deleteByFilter([
			'@USER_ID' => $userIds,
			'=WORKFLOW_ID' => $workflowId,
		]);
	}
}
