<?php

namespace Bitrix\Mail;

use Bitrix\Mail\Helper\Message\MessageInternalDateHandler;
use Bitrix\Mail\Helper\MessageEventManager;
use Bitrix\Mail\Internal\Service\Label\LabelCountersService;
use Bitrix\Mail\Internal\Service\Message\ClassifyPendingService;
use Bitrix\Mail\Internal\Service\Message\Conversation\ConversationBackfill;
use Bitrix\Mail\Internal\Service\SourceGeneration\GenerationScope;
use Bitrix\Mail\Internals\MailMessageMarkTable;
use Bitrix\Mail\Internals\MessageUploadQueueTable;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Entity;
use Bitrix\Main\EventManager;
use Bitrix\Main\Localization;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

Localization\Loc::loadMessages(__FILE__);

/**
 * Class MailMessageUidTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_MailMessageUid_Query query()
 * @method static EO_MailMessageUid_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_MailMessageUid_Result getById($id)
 * @method static EO_MailMessageUid_Result getList(array $parameters = [])
 * @method static EO_MailMessageUid_Entity getEntity()
 * @method static \Bitrix\Mail\EO_MailMessageUid createObject($setDefaultValues = true)
 * @method static \Bitrix\Mail\EO_MailMessageUid_Collection createCollection()
 * @method static \Bitrix\Mail\EO_MailMessageUid wakeUpObject($row)
 * @method static \Bitrix\Mail\EO_MailMessageUid_Collection wakeUpCollection($rows)
 */
class MailMessageUidTable extends Entity\DataManager
{
	public const OLD = 'Y';
	public const RECENT = 'N';
	public const DOWNLOADED = 'D';
	public const MOVING = 'M';
	public const REMOTE = 'R';
	public const LOST = 'L';

	public const EXCLUDED_COUNTER_STATUSES = [
		self::LOST,
		self::MOVING,
		self::REMOTE,
		self::OLD,
	];

	public const HIDDEN_STATUSES = [
		self::LOST,
		self::MOVING,
		self::REMOTE,
	];

	private const REMAINING_MESSAGES_PORTION = 1000;
	/**
	 * Rows a placement mutation refreshes the dates for at once; beyond them the mailbox loses readiness and
	 * the pass refreshes it. The refresh itself goes in portions of {@see ConversationBackfill::finishPlacementMutation}.
	 */
	private const ACTIVITY_REFRESH_LIMIT = 5000;
	private const UNSIGNED_INT_FIELDS = ['DIR_UIDV', 'MSG_UID'];
	/** Marks the pair a mutation moves a row to, next to the pair the row is read with. */
	private const JOINED_ROW = '~JOINED';
	private const ACTIVITY_FIELDS = [
		'DIR_MD5',
		'INTERNALDATE',
		'IS_OLD',
		'DELETE_TIME',
		'MESSAGE_ID',
		'GENERATION_ID',
	];

	public static function getFilePath()
	{
		return __FILE__;
	}

	public static function getTableName()
	{
		return 'b_mail_message_uid';
	}

	public static function add(array $data)
	{
		$activityMutation = self::beginActivityMutation(self::withActivityMutationValues([], $data));
		$mutationCompleted = false;
		try
		{
			$result = parent::add(self::keepUnsignedIntValues($data));
			$mutationCompleted = true;

			return $result;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	public static function update($primary, array $data)
	{
		$activityMutation = self::activityFieldsChanged($data)
			? self::beginActivityMutation(self::withActivityMutationValues(
				self::selectActivityMutationRows(
					self::primaryFilter($primary),
					!array_key_exists('MESSAGE_ID', $data),
				),
				$data,
			))
			: null;
		$mutationCompleted = false;
		try
		{
			$result = parent::update($primary, self::keepUnsignedIntValues($data));
			$mutationCompleted = true;

			return $result;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**
	 * Links the placement to the letter only while the placement is still free. Two passes may save the
	 * same letter at once, and the one that comes second must not take the placement over from the first.
	 *
	 * @return bool True when this call linked the placement.
	 */
	public static function linkMessage(string $id, int $mailboxId, int $messageId): bool
	{
		$connection = static::getEntity()->getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$activityMutation = self::beginActivityMutation([['MAILBOX_ID' => $mailboxId, 'MESSAGE_ID' => $messageId]]);
		$mutationCompleted = false;
		try
		{
			$connection->queryExecute(sprintf(
				'UPDATE %s SET MESSAGE_ID = %u WHERE ID = \'%s\' AND MAILBOX_ID = %u AND MESSAGE_ID = 0',
				$sqlHelper->quote(static::getTableName()),
				$messageId,
				$sqlHelper->forSql($id),
				$mailboxId,
			));
			// Read before the mutation is finished: the projection runs queries of its own
			$linked = $connection->getAffectedRowsCount() === 1;
			$mutationCompleted = true;

			return $linked;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	public static function delete($primary)
	{
		$activityMutation = self::beginActivityMutation(
			self::selectActivityMutationRows(self::primaryFilter($primary), true),
		);
		$mutationCompleted = false;
		try
		{
			$result = parent::delete($primary);
			$mutationCompleted = true;

			return $result;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**
	 * @param array $filter
	 * @param array $fields
	 * @param  array $eventData - optional, for compatibility reasons, should have the following structure:
	 * [ ['HEADER_MD5' => .., 'MESSAGE_ID' => .., 'MAILBOX_USER_ID' => ..], [..]]
	 * @param bool $sendEvent Whether to register and dispatch the modification event.
	 * @return \Bitrix\Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 * @throws \Bitrix\Main\ObjectException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function updateList(array $filter, array $fields, array $eventData = [], bool $sendEvent = true)
	{
		$activityMutation = self::activityFieldsChanged($fields)
			? self::beginActivityMutation(self::withActivityMutationValues(
				self::selectActivityMutationRows($filter, !array_key_exists('MESSAGE_ID', $fields)),
				$fields,
			))
			: null;
		$mutationCompleted = false;
		try
		{
			$entity = static::getEntity();
			$connection = $entity->getConnection();

			$result = $connection->query(sprintf(
				"UPDATE %s SET %s WHERE %s",
				$connection->getSqlHelper()->quote($entity->getDbTableName()),
				$connection->getSqlHelper()->prepareUpdate(
					$entity->getDbTableName(),
					self::keepUnsignedIntValues($fields),
				)[0],
				Entity\Query::buildFilterSql($entity, $filter)
			));
			if ($sendEvent)
			{
				$eventManager = EventManager::getInstance();
				$eventKey = $eventManager->addEventHandler(
					'mail',
					'onMailMessageModified',
					array(MessageEventManager::class, 'onMailMessageModified')
				);

				$event = new \Bitrix\Main\Event('mail', 'onMailMessageModified', array(
					'MAIL_FIELDS_DATA' => $eventData,
					'UPDATED_FIELDS_VALUES' => $fields,
					'UPDATED_BY_FILTER' => $filter,
				));
				$event->send();
				EventManager::getInstance()->removeEventHandler('mail', 'onMailMessageModified', $eventKey);
			}
			$mutationCompleted = true;

			return $result;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**
	 * @param array $filter
	 * @param array $messages
	 * @param int|false $limit
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function deleteList(array $filter, array $messages = [], $limit = false, bool $sendEvent = true): bool
	{
		$eventName = MessageEventManager::EVENT_DELETE_MESSAGES;

		$messages = static::selectMessagesToBeDeleted(
			MessageEventManager::getRequiredFieldNamesForEvent($eventName),
			$filter,
			$messages,
			$limit
		);

		if (empty($messages))
		{
			return false;
		}
		// The rows without a letter change no date, so they are not counted against the limit
		$activityMutation = self::beginActivityMutation(array_values(array_filter(
			$messages,
			static fn(array $message): bool => (int)($message['MESSAGE_ID'] ?? 0) > 0,
		)));
		$mutationCompleted = false;
		try
		{
			$entity = static::getEntity();
			$connection = $entity->getConnection();

			$portionLimit = 200;

			$messagesCount = count($messages);

			for ($i = 0; $i < $messagesCount; $i=$i+$portionLimit)
			{
				$portion = array_slice($messages, $i, $portionLimit);
				$primaryFilter = ['LOGIC' => 'OR'];
				foreach ($portion as $message)
				{
					$primaryFilter[] = [
						'=ID' => $message['ID'],
						'=MAILBOX_ID' => $message['MAILBOX_ID'],
					];
				}

				$query = sprintf(
					' FROM %s WHERE (%s)',
					$connection->getSqlHelper()->quote($entity->getDbTableName()),
					Entity\Query::buildFilterSql($entity, $primaryFilter),
				);

				self::insertIntoDeleteMessagesQueue($connection, $query);

				$connection->query(sprintf('DELETE %s', $query));
			}

			$remainingRows = static::selectRemainingUidRows($messages);

			static::removeMessageMarksAndPendingFlags($messages, $filter, $remainingRows);

			static::cleanupDeletedMessageLabels($messages, $filter, $remainingRows);

			/*
				A message has left the mailbox only when no uid row of it survives: the same letter
				may sit in another folder or in a retained source generation. Repeating the filter
				cannot answer that - it names the rows just deleted, not the message.
			*/
			$remains = array_column($remainingRows, 'MESSAGE_ID');

			if ($sendEvent)
			{
				//Checking that the values were actually deleted:
				$deletedMessages = array_filter(
					$messages,
					function ($item) use ($remains) {
						return !in_array($item['MESSAGE_ID'], $remains);
					}
				);

				$eventManager = EventManager::getInstance();
				$eventKey = $eventManager->addEventHandler(
					'mail',
					'onMailMessageDeleted',
					array(MessageEventManager::class, 'onMailMessageDeleted')
				);
				$event = new \Bitrix\Main\Event('mail', 'onMailMessageDeleted', array(
					'MAIL_FIELDS_DATA' => $deletedMessages,
					'DELETED_BY_FILTER' => $filter,
				));
				$event->send();
				EventManager::getInstance()->removeEventHandler('mail', 'onMailMessageDeleted', $eventKey);
			}
			$mutationCompleted = true;

			return true;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**
	 * A binding goes away with the last uid row of the message in that mailbox, as marks do.
	 */
	private static function cleanupDeletedMessageLabels(array $messages, array $filter, array $remainingRows): void
	{
		$deletedMessages = static::groupDeletedMessageIdsByMailbox(
			$messages,
			$remainingRows,
			$filter
		);

		$countersService = new LabelCountersService();

		foreach ($deletedMessages as $mailboxId => $messageIds)
		{
			$countersService->handleMessagesDeleted($mailboxId, $messageIds);
		}

		$affectedMessages = static::groupDeletedMessageIdsByMailbox($messages, [], $filter);
		foreach ($affectedMessages as $mailboxId => $messageIds)
		{
			$survivorIds = array_values(array_diff($messageIds, $deletedMessages[$mailboxId] ?? []));
			$countersService->recalculateForMessages($mailboxId, $survivorIds);
		}
	}

	/**
	 * Lives here and not in an onMailMessageDeleted handler: the deletion may be asked to keep silent,
	 * and the marks have to go anyway. The classify pending flag goes with the marks: process state of a
	 * letter that no longer exists. Best effort: a broken cleanup must not break the deletion itself.
	 */
	private static function removeMessageMarksAndPendingFlags(array $messages, array $filter, array $remainingRows): void
	{
		try
		{
			$deletedMessages = static::groupDeletedMessageIdsByMailbox(
				$messages,
				$remainingRows,
				$filter
			);

			$pendingService = new ClassifyPendingService();

			foreach ($deletedMessages as $mailboxId => $messageIds)
			{
				MailMessageMarkTable::deleteByMessages($mailboxId, $messageIds);
				$pendingService->clearMany($mailboxId, $messageIds);
			}
		}
		catch (\Throwable)
		{
		}
	}

	/**
	 * A message keeps its marks while any of its uid rows in the same mailbox survives - the same letter may
	 * sit in another folder. Mailbox id is not taken for granted in the deleted rows: a caller reaching this
	 * helper on its own may describe the letters without them, and then the filter is the source.
	 *
	 * @return array<int, int[]> Mailbox id => ids of messages that are gone.
	 */
	protected static function groupDeletedMessageIdsByMailbox(array $messages, array $remainingRows, array $filter): array
	{
		// A non-scalar filter value would cast to 1 and point the cleanup at a foreign mailbox
		$rawFilterMailboxId = $filter['=MAILBOX_ID'] ?? $filter['MAILBOX_ID'] ?? 0;
		$filterMailboxId = is_numeric($rawFilterMailboxId) ? (int)$rawFilterMailboxId : 0;
		$remaining = [];

		foreach ($remainingRows as $remainingRow)
		{
			if (is_array($remainingRow))
			{
				$remaining[(int)($remainingRow['MAILBOX_ID'] ?? 0)][(int)($remainingRow['MESSAGE_ID'] ?? 0)] = true;
			}
		}

		$grouped = [];

		foreach ($messages as $message)
		{
			if (!is_array($message))
			{
				continue;
			}

			$mailboxId = (int)($message['MAILBOX_ID'] ?? $filterMailboxId);
			$messageId = (int)($message['MESSAGE_ID'] ?? 0);

			if ($mailboxId <= 0 || $messageId <= 0 || isset($remaining[$mailboxId][$messageId]))
			{
				continue;
			}

			$grouped[$mailboxId][$messageId] = $messageId;
		}

		return array_map('array_values', $grouped);
	}

	/**
	 * @return array Uid rows that survived the deletion: MESSAGE_ID and MAILBOX_ID of each.
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private static function selectRemainingUidRows(array $messages): array
	{
		$messageIds = [];

		foreach ($messages as $message)
		{
			$messageId = is_array($message) ? (int)($message['MESSAGE_ID'] ?? 0) : 0;

			if ($messageId > 0)
			{
				$messageIds[$messageId] = $messageId;
			}
		}

		$remaining = [];

		foreach (array_chunk($messageIds, self::REMAINING_MESSAGES_PORTION) as $portion)
		{
			$rows = static::getList([
				'select' => [
					'MESSAGE_ID',
					'MAILBOX_ID',
				],
				'filter' => [
					'@MESSAGE_ID' => $portion,
				],
			])->fetchAll();

			$remaining = array_merge($remaining, $rows);
		}

		return $remaining;
	}

	public static function getLocalUID(int $mailboxId, string $dirPath, string $dirUIDv, string $order, ?GenerationScope $scope = null): int
	{
		$additionalFilter = [];

		if (\Bitrix\Mail\Helper\LicenseManager::getSyncOldLimit() > 0)
		{
			$additionalFilter = [
				'>INTERNALDATE' => \Bitrix\Main\Type\Date::createFromTimestamp(strtotime(sprintf('-%u days', \Bitrix\Mail\Helper\LicenseManager::getSyncOldLimit()))),
			];
		}

		$filter = array_merge([
			'=MAILBOX_ID' => $mailboxId,
			'=DIR_MD5' => md5($dirPath),
			'=DIR_UIDV' => $dirUIDv,
			'>MSG_UID' => 0,
			'=IS_OLD' => 'N',
			'!=MESSAGE_ID' => 0,
			'==DELETE_TIME' => 0,
		], $additionalFilter);

		// The same physical coordinates may exist in several generations
		if ($scope !== null)
		{
			$filter = $scope->apply($filter);
		}

		$row = self::getRow(
			[
				'select' => [
					'MSG_UID'
				],
				'filter' => $filter,
				'order' => [
					'MSG_UID' => $order,
				],
			]
		);

		if (!isset($row['MSG_UID']))
		{
			return 0;
		}

		return (int)$row['MSG_UID'];
	}

	public static function getLastLocalUID(int $mailboxId, string $dirPath, string $dirUIDv, ?GenerationScope $scope = null): int
	{
		return self::getLocalUID($mailboxId, $dirPath, $dirUIDv, 'DESC', $scope);
	}

	public static function getFirstLocalUID(int $mailboxId, string $dirPath, string $dirUIDv, ?GenerationScope $scope = null): int
	{
		return self::getLocalUID($mailboxId, $dirPath, $dirUIDv, 'ASC', $scope);
	}

	public static function getMessage(
		int $mailboxId,
		$select,
		int $id = null,
		int $uid = null,
	): array|null
	{
		if (!is_null($id))
		{
			$filter = [
				'=MESSAGE_ID' => $id,
				'=MAILBOX_ID' => $mailboxId,
			];
		}
		else if(!is_null($uid))
		{
			$filter = [
				'=MSG_UID' => $uid,
				'=MAILBOX_ID' => $mailboxId,
			];
		}
		else
		{
			return null;
		}

		return self::getRow(
			[
				'select' => $select,
				// The placement a message is read through is one of the generation serving the
				// mailbox now: a retained one names the coordinates of a source it has left
				'filter' => GenerationScope::forMailbox($mailboxId)->apply($filter),
			]
		);
	}

	/**
	 * Insert into delete queue table
	 *
	 * @param Connection $connection DB Connection
	 * @param string $query Query from and where
	 *
	 * @return void
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 */
	private static function insertIntoDeleteMessagesQueue(Connection $connection, string $query): void
	{
		$sqlHelper = $connection->getSqlHelper();
		$messageDeleteTableName = $sqlHelper->quote(Internals\MessageDeleteQueueTable::getTableName());
		// The queue row inherits the generation of the uid row it replaces
		$insertFields = ' (ID, MAILBOX_ID, MESSAGE_ID, GENERATION_ID) ';
		$fromSelect = sprintf('(SELECT ID, MAILBOX_ID, MESSAGE_ID, GENERATION_ID %s)', $query);
		$insertQuery = $sqlHelper->getInsertIgnore($messageDeleteTableName, $insertFields, $fromSelect);
		$connection->query($insertQuery);
	}

	public static function getPresetRemoveFilters()
	{
		return [
			'==DELETE_TIME' => 0,
		];
	}

	/**
	 * @param array $filter
	 * @return \Bitrix\Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function deleteListSoft(array $filter)
	{
		$entity = static::getEntity();
		$connection = $entity->getConnection();
		$filter = array_merge($filter , static::getPresetRemoveFilters());
		$activityMutation = self::beginActivityMutation(self::selectActivityMutationRows($filter, true));
		$mutationCompleted = false;
		try
		{
			//mark selected messages for deletion if there are no messages in the download queue
			$query = sprintf(
				'UPDATE %s SET %s WHERE %s AND NOT EXISTS (SELECT 1 FROM %s WHERE %s)',
				$connection->getSqlHelper()->quote($entity->getDbTableName()),
				$connection->getSqlHelper()->prepareUpdate($entity->getDbTableName(), [
					'DELETE_TIME' => time(),
				])[0],
				Entity\Query::buildFilterSql(
					$entity,
					$filter
				),
				$connection->getSqlHelper()->quote(Internals\MessageUploadQueueTable::getTableName()),
				Entity\Query::buildFilterSql(
					$entity,
					[
						'=ID' => new \Bitrix\Main\DB\SqlExpression('?#', 'ID'),
						'=MAILBOX_ID' => new \Bitrix\Main\DB\SqlExpression('?#', 'MAILBOX_ID'),
					]
				)
			);

			$result = $connection->query($query);
			$count = $connection->getAffectedRowsCount();
			$result->setCount($count > 0 ? $count : 0);
			$mutationCompleted = true;

			return $result;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**@
	 * @param $fields
	 * @param $filter
	 * @param array $eventData
	 * @param int|false $limit
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private static function selectMessagesToBeDeleted($fields, $filter, array $eventData, $limit = false): array
	{
		$result = array();

		$primary = array('ID', 'MAILBOX_ID');

		$eventData = array_values($eventData);

		if (empty($eventData))
		{
			$select = $fields;
		}
		elseif (array_diff($primary, array_intersect($primary, ...array_map('array_keys', $eventData))))
		{
			/*
				The caller knows the letters but not the rows that hold them: the primary key
				has to be read from the table. Checked before the event fields are complete -
				otherwise ready event data would be returned as the rows to delete, and a
				deletion by an empty list of ids would report success without deleting anything.
			*/
			$select = $fields;
		}
		else
		{
			$select = array_diff($fields, array_intersect($fields, ...array_map('array_keys', $eventData)));

			if (empty($select))
			{
				return $eventData;
			}

			foreach ($eventData as $item)
			{
				$key = sprintf('%u:%s', $item['MAILBOX_ID'], $item['ID']);
				$result[$key] = $item;
			}
		}

		$select = array_unique(array_merge($primary, $select));

		$mailsFilter = $filter;
		$mailsFilter['==IS_IN_QUEUE'] = false;
		$queueSubquery = MessageUploadQueueTable::query();
		$queueSubquery->addFilter('=ID', new \Bitrix\Main\DB\SqlExpression('%s'));
		$queueSubquery->addFilter('=MAILBOX_ID', new \Bitrix\Main\DB\SqlExpression('%s'));
		$emailsForDeleteQuery = MailMessageUidTable::query()
			->registerRuntimeField(new Entity\ExpressionField(
				'IS_IN_QUEUE',
				sprintf('EXISTS(%s)', $queueSubquery->getQuery()),
				['ID', 'MAILBOX_ID']
			))
			->setFilter($mailsFilter);

		if($limit !== false)
		{
			$emailsForDeleteQuery->setOrder([
				'ID' => 'ASC',
				'MAILBOX_ID' => 'ASC',
			]);
			$emailsForDeleteQuery->setLimit($limit);
		}

		foreach ($select as $index => $selectingField)
		{
			if (strncmp('MAILBOX_', $selectingField, 8) === 0 && !MailMessageUidTable::getEntity()->hasField($selectingField))
			{
				$emailsForDeleteQuery->addSelect('MAILBOX.'.mb_substr($selectingField, 8), $selectingField);
				continue;
			}
			$emailsForDeleteQuery->addSelect($selectingField);
		}

		$res = $emailsForDeleteQuery->exec();
		while ($item = $res->fetch())
		{
			$key = sprintf('%u:%s', $item['MAILBOX_ID'], $item['ID']);
			$result[$key] = array_merge((array) $result[$key], $item);
		}

		return array_values($result);
	}

	/**
	 * Merge data. Insert-update.
	 *
	 * @param array $insert Insert fields.
	 * @param array $update Update fields.
	 * @return void
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\Db\SqlQueryException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function mergeData(array $insert, array $update)
	{
		$primaryFilter = [];
		foreach (static::getEntity()->getPrimaryArray() as $primaryField)
		{
			if (array_key_exists($primaryField, $insert))
			{
				$primaryFilter['=' . $primaryField] = $insert[$primaryField];
			}
		}
		$activityMutation = null;
		if (self::activityFieldsChanged($insert + $update))
		{
			$storedRows = self::selectActivityMutationRows($primaryFilter);
			// A row that is there takes the update fields only: the insert ones do not reach it
			$activityMutation = self::beginActivityMutation(self::withActivityMutationValues(
				$storedRows,
				$storedRows === [] ? $insert : $update,
			));
		}
		$mutationCompleted = false;
		try
		{
			$entity = static::getEntity();
			$connection = $entity->getConnection();
			$helper = $connection->getSqlHelper();

			$sql = $helper->prepareMerge(
				$entity->getDBTableName(),
				$entity->getPrimaryArray(),
				self::keepUnsignedIntValues($insert),
				self::keepUnsignedIntValues($update),
			);

			$sql = current($sql);
			if($sql <> '')
			{
				$connection->queryExecute($sql);
				$entity->cleanCache();
			}
			$mutationCompleted = true;
		}
		finally
		{
			self::finishActivityMutation($activityMutation, $mutationCompleted);
		}
	}

	/**
	 * The SQL helpers take the column types from the table description, where an unsigned int is a 4-byte
	 * integer, and clamp a value above 2147483647 to it - the raw writes and the ORM add and update alike.
	 * An expression is passed as it is.
	 */
	private static function keepUnsignedIntValues(array $fields): array
	{
		foreach (self::UNSIGNED_INT_FIELDS as $fieldName)
		{
			if (isset($fields[$fieldName]) && is_numeric($fields[$fieldName]))
			{
				$fields[$fieldName] = new SqlExpression('?i', $fields[$fieldName]);
			}
		}

		return $fields;
	}

	private static function activityFieldsChanged(array $fields): bool
	{
		return array_intersect(self::ACTIVITY_FIELDS, array_keys($fields)) !== [];
	}

	/**
	 * The primary key as a filter that compares it: a key passed as it is would be searched by LIKE over the
	 * whole mailbox.
	 */
	private static function primaryFilter($primary): array
	{
		static::normalizePrimary($primary);
		static::validatePrimary($primary);

		$filter = [];
		foreach ($primary as $field => $value)
		{
			$filter['=' . $field] = $value;
		}

		return $filter;
	}

	/**
	 * @param bool $downloadedOnly a mutation that keeps the letters of the rows changes no date of the rows
	 *     without a letter, so they are not read, nor counted against the limit
	 * @return array<int, array{MAILBOX_ID: int, MESSAGE_ID: int}>
	 */
	private static function selectActivityMutationRows(array $filter, bool $downloadedOnly = false): array
	{
		if ($filter === [])
		{
			return [];
		}
		if ($downloadedOnly)
		{
			$filter = [$filter, '>MESSAGE_ID' => 0];
		}

		return static::getList([
			'select' => ['MAILBOX_ID', 'MESSAGE_ID'],
			'filter' => $filter,
			'limit' => self::ACTIVITY_REFRESH_LIMIT + 1,
		])->fetchAll();
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function withActivityMutationValues(array $rows, array $fields): array
	{
		if ($rows === [])
		{
			return isset($fields['MAILBOX_ID'], $fields['MESSAGE_ID'])
				? [['MAILBOX_ID' => $fields['MAILBOX_ID'], 'MESSAGE_ID' => $fields['MESSAGE_ID']]]
				: [];
		}

		$movedRows = [];
		foreach ($rows as $row)
		{
			$movedRow = $row;
			foreach (['MAILBOX_ID', 'MESSAGE_ID'] as $field)
			{
				if (array_key_exists($field, $fields))
				{
					$movedRow[$field] = $fields[$field];
				}
			}
			if (
				(int)$movedRow['MAILBOX_ID'] !== (int)$row['MAILBOX_ID']
				|| (int)$movedRow['MESSAGE_ID'] !== (int)$row['MESSAGE_ID']
			)
			{
				// The conversation the row leaves loses a date and the one it joins gets one: both are refreshed
				$movedRow[self::JOINED_ROW] = true;
				$movedRows[] = $movedRow;
			}
		}

		return array_merge($rows, $movedRows);
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @return array{backfill: ConversationBackfill, claims: array<int, string|null>, messages: array<int, int[]>,
	 *     complete: bool}|null
	 */
	private static function beginActivityMutation(array $rows): ?array
	{
		if ($rows === [])
		{
			return null;
		}

		$messages = [];
		foreach ($rows as $row)
		{
			$mailboxId = (int)($row['MAILBOX_ID'] ?? 0);
			$messageId = (int)($row['MESSAGE_ID'] ?? 0);
			if ($mailboxId > 0 && $messageId > 0)
			{
				$messages[$mailboxId][$messageId] = $messageId;
			}
		}
		if ($messages === [])
		{
			return null;
		}

		$backfill = new ConversationBackfill();
		$claims = [];
		foreach (array_keys($messages) as $mailboxId)
		{
			$claims[$mailboxId] = $backfill->beginPlacementMutation($mailboxId);
		}

		return [
			'backfill' => $backfill,
			'claims' => $claims,
			'messages' => array_map('array_values', $messages),
			'complete' => count(array_filter(
				$rows,
				static fn(array $row): bool => empty($row[self::JOINED_ROW]),
			)) <= self::ACTIVITY_REFRESH_LIMIT,
		];
	}

	private static function finishActivityMutation(?array $context, bool $mutationCompleted = true): void
	{
		if ($context === null)
		{
			return;
		}

		foreach ($context['messages'] as $mailboxId => $messageIds)
		{
			$context['backfill']->finishPlacementMutation(
				(int)$mailboxId,
				$messageIds,
				$context['claims'][$mailboxId] ?? null,
				$context['complete'] && $mutationCompleted,
			);
		}
	}

	public static function getMap()
	{
		return array(
			'ID' => array(
				'data_type' => 'string',
				'primary'   => true,
			),
			'MAILBOX_ID' => array(
				'data_type' => 'integer',
				'primary'   => true,
			),
			'DIR_MD5' => array(
				'data_type' => 'string',
			),
			'DIR_UIDV' => array(
				'data_type' => 'integer',
				'size' => 8,
			),
			'MSG_UID' => array(
				'data_type' => 'integer',
				'size' => 8,
			),
			'INTERNALDATE' => array(
				'data_type' => 'datetime',
			),
			'HEADER_MD5' => array(
				'data_type' => 'string',
			),
			'IS_SEEN' => array(
				'data_type' => 'enum',
				'values'    => array('Y', 'N', 'S', 'U'),
			),
			'IS_OLD' => array(
				'data_type' => 'enum',
				'values'    => [
					self::OLD,
					self::RECENT,
					self::DOWNLOADED,
					self::MOVING,
					self::REMOTE,
					self::LOST,
				],
			),
			'SESSION_ID' => array(
				'data_type' => 'string',
				'required'  => true,
			),
			'TIMESTAMP_X' => array(
				'data_type' => 'datetime',
			),
			'DATE_INSERT' => array(
				'data_type' => 'datetime',
				'required'  => true,
			),
			'MESSAGE_ID' => array(
				'data_type' => 'integer',
				'required'  => true,
			),
			'MAILBOX' => array(
				'data_type' => 'Bitrix\Mail\Mailbox',
				'reference' => array('=this.MAILBOX_ID' => 'ref.ID'),
			),
			'MESSAGE' => array(
				'data_type' => 'Bitrix\Mail\MailMessage',
				'reference' => array('=this.MESSAGE_ID' => 'ref.ID'),
			),
			'DELETE_TIME' => array(
				'data_type' => 'integer',
				'default' => 0,
			),
			'GENERATION_ID' => array(
				'data_type' => 'integer',
				'default_value' => 0,
			),
			new Reference(
				'MESSAGE_TABLE',
				MailMessageTable::class,
				Join::on('this.MESSAGE_ID', 'ref.ID')
					->whereColumn('this.MAILBOX_ID', 'ref.MAILBOX_ID')
			),
		);
	}
	/**
	 * @param Entity\Event $event
	 * @return Entity\EventResult
	 */
	public static function onAfterUpdate(Entity\Event $event)
	{
		$result = new Entity\EventResult;
		$parameters = $event->getParameters();

		if (!$parameters['primary'] || !is_set($parameters['fields']['IS_OLD']))
		{
			return $result;
		}

		$message = self::getByPrimary($parameters['primary'], [
			'select' => [
				'MAILBOX_ID',
				'DIR_MD5',
				'INTERNALDATE',
				'IS_OLD',
				'DELETE_TIME',
				'MESSAGE_ID',
			],
		])->fetch();

		if (!$message)
		{
			return $result;
		}

		if (self::shouldInvalidateStartDateCacheOnUpdate($message))
		{
			$updateResult = MessageInternalDateHandler::clearStartInternalDate(
				(int)$message['MAILBOX_ID'],
				$message['DIR_MD5'],
			);
			if (!$updateResult->isSuccess())
			{
				$result->setErrors($updateResult->getErrors());
			}
		}

		return $result;
	}

	/**
	 * The write-path invalidation once the read path took over recalculation. The cache is read without a
	 * side effect - this handler never recalculates. A counted letter strictly below the stored minimum, a
	 * folder cached empty, or a letter no later than the minimum leaving the counted set makes the cache wrong.
	 * The comparison for a counted letter is strict because equality does not change the minimum. Reverse of the
	 * move path
	 * ({@see MessageEventManager::checkForNeedClearCache}), where the letter leaves the folder and equality
	 * does move the minimum.
	 *
	 * @param array<string, mixed> $message
	 */
	private static function shouldInvalidateStartDateCacheOnUpdate(array $message): bool
	{
		if (
			!isset($message['DELETE_TIME']) || (int)$message['DELETE_TIME'] !== 0
			|| !isset($message['MESSAGE_ID']) || (int)$message['MESSAGE_ID'] <= 0
			|| !isset($message['INTERNALDATE']) || $message['INTERNALDATE'] === null
			|| !isset($message['IS_OLD'])
		)
		{
			return false;
		}

		$cache = MessageInternalDateHandler::getCachedStartInternalDateForDir(
			(int)$message['MAILBOX_ID'],
			(string)$message['DIR_MD5'],
		);

		if ($cache === null)
		{
			return false;
		}

		if (MessageInternalDateHandler::isCountableMessageRow($message))
		{
			return $cache->value === null || $message['INTERNALDATE'] < $cache->value;
		}

		return in_array($message['IS_OLD'], self::EXCLUDED_COUNTER_STATUSES, true)
			&& $cache->value !== null
			&& $message['INTERNALDATE'] <= $cache->value
		;
	}

}
