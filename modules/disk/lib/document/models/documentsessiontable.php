<?php

namespace Bitrix\Disk\Document\Models;

use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\OpenDebtCarrier;
use Bitrix\Disk\Internal\Service\UploadCleanup\MarkerService;
use Bitrix\Disk\Internals\DataManager;
use Bitrix\Disk\Internals\Entity\Query;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Entity\BooleanField;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\EntityError;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Class DocumentSessionTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_DocumentSession_Query query()
 * @method static EO_DocumentSession_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_DocumentSession_Result getById($id)
 * @method static EO_DocumentSession_Result getList(array $parameters = [])
 * @method static EO_DocumentSession_Entity getEntity()
 * @method static \Bitrix\Disk\Document\Models\EO_DocumentSession createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Document\Models\EO_DocumentSession_Collection createCollection()
 * @method static \Bitrix\Disk\Document\Models\EO_DocumentSession wakeUpObject($row)
 * @method static \Bitrix\Disk\Document\Models\EO_DocumentSession_Collection wakeUpCollection($rows)
 */
final class DocumentSessionTable extends DataManager
{
	public const TYPE_VIEW = 0;
	public const TYPE_EDIT = 2;

	public const STATUS_BROKEN = -1;
	public const STATUS_ACTIVE = 0;
	public const STATUS_NON_ACTIVE = 2;
	/**
	 * The editing was taken away from the user. The session is kept only for the final callback of the editor
	 * server to find it, so neither the status setters nor the deactivations by key write over this status.
	 */
	public const STATUS_TERMINATED = -2;
	/**
	 * A session ended locally after a revoke of rights while the document server has not taken its drop yet.
	 * The record is kept only for a repeated drop to find it: nothing else treats it as a session any more.
	 */
	public const STATUS_DROP_PENDING = 3;
	/**
	 * A session ended by the pass of the trash while the document server has not taken its drop yet. It waits for
	 * the repeated drop as {@see self::STATUS_DROP_PENDING} does, but does not close the key to the save: the people
	 * of a file in the trash keep their rights. The final save of the key is bound to such an editing session, and
	 * once its drop is taken it goes back to terminated.
	 */
	public const STATUS_DROP_PENDING_KEEPS_SAVE = 4;
	/** The statuses of a session waiting for a repeated drop. */
	public const DROP_PENDING_STATUSES = [self::STATUS_DROP_PENDING, self::STATUS_DROP_PENDING_KEEPS_SAVE];
	/** The statuses of an ended session: no status setter or deactivation writes over them. */
	public const TERMINAL_STATUSES = [
		self::STATUS_TERMINATED,
		self::STATUS_DROP_PENDING,
		self::STATUS_DROP_PENDING_KEEPS_SAVE,
	];

	public const EXTERNAL_HASH_LENGTH = 128;

	private const DELETE_CHUNK_SIZE = 500;
	private const CONTEXT_READ_CHUNK_SIZE = 100;

	public static function onBeforeAdd(Event $event): EventResult
	{
		$result = new EventResult();
		$fields = $event->getParameter('fields');
		$objectId = (int)($fields['OBJECT_ID'] ?? 0);
		if ($objectId > 0 && !(new MarkerService())->revokeBeforeUse($objectId))
		{
			$result->addError(new EntityError(MarkerService::ERROR_FILE_IS_BEING_REMOVED));
		}

		return $result;
	}

	/**
	 * Returns DB table name for entity.
	 *
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_disk_document_session';
	}

	/**
	 * Returns entity map definition.
	 *
	 * @return array
	 */
	public static function getMap()
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new StringField('SERVICE'))
				->configureSize(50)
			,
			new IntegerField('OBJECT_ID'),
			new IntegerField('VERSION_ID'),
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new IntegerField('OWNER_ID'))
				->configureRequired()
			,
			(new BooleanField('IS_EXCLUSIVE'))
				->configureDefaultValue(0)
				->configureStorageValues(0, 1),
			(new StringField('EXTERNAL_HASH'))
				->configureRequired()
				->configureSize(self::EXTERNAL_HASH_LENGTH)
				->configureDefaultValue(function() {
					return self::generateDocumentKey();
				})
			,
			(new DatetimeField('CREATE_TIME'))
				->configureRequired()
				->configureDefaultValue(function() {
					return new DateTime();
				})
			,
			(new IntegerField('TYPE'))
				->configureDefaultValue(self::TYPE_VIEW)
			,
			(new IntegerField('STATUS'))
				->configureDefaultValue(self::STATUS_ACTIVE)
			,
			new IntegerField('EXTERNAL_LINK_ID'),
			new TextField('CONTEXT'),
			new DatetimeField('DROP_ATTEMPT_TIME'),
			new TextField('GUESTS_TO_KICK'),
		];
	}

	public static function generateDocumentKey(): string
	{
		$randomLength = self::EXTERNAL_HASH_LENGTH;
		$cloudRegistrationData = (new OnlyOffice\Configuration)->getCloudRegistrationData();
		if ($cloudRegistrationData)
		{
			$prefixLength = strlen($cloudRegistrationData['clientId']) + 1;
			$randomPart = Random::getString($randomLength - $prefixLength, true);

			return "{$cloudRegistrationData['clientId']}.{$randomPart}";
		}

		return Random::getString($randomLength, true);
	}

	public static function onAfterAdd(Event $event)
	{
		parent::onAfterAdd($event);

		$fields = $event->getParameter('fields');
		self::tryToAddInfo($fields);
	}

	public static function tryToAddInfo(array $fields): ?AddResult
	{
		$infoFields = DocumentInfoTable::createObject()
			->setExternalHash($fields['EXTERNAL_HASH'])
			->setObjectId($fields['OBJECT_ID'])
			->setVersionId($fields['VERSION_ID'])
			->setOwnerId($fields['OWNER_ID'])
			->collectValues()
		;
		$result = new AddResult();
		DocumentInfoTable::checkFields($result, null, $infoFields);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$connection = DocumentInfoTable::getEntity()->getConnection();
		$sql = $connection->getSqlHelper()->prepareMerge(
			DocumentInfoTable::getTableName(),
			['EXTERNAL_HASH'],
			$infoFields,
			['EXTERNAL_HASH' => $infoFields['EXTERNAL_HASH']],
		);
		$connection->queryExecute($sql[0]);
		DocumentInfoTable::cleanCache();

		$info = DocumentInfoTable::getById($infoFields['EXTERNAL_HASH'])->fetch();
		if (!$info)
		{
			return null;
		}

		$result->setPrimary(['EXTERNAL_HASH' => $info['EXTERNAL_HASH']]);
		$result->setData($info);

		return $result;
	}

	/**
	 * A Vibeoffice row that carries an unresolved open attempt is deleted only logically: it stays as an
	 * inactive tombstone, the durable carrier of the attempt. The carrier is checked and deleted under the
	 * row lock the registry takes before it changes the attempt, so a send admitted meanwhile is not lost.
	 * Registry rows are not locked here: their writers take them in either order with the session row, under
	 * the document lock only. The settled rows of a deleted carrier age out by the maintenance.
	 */
	public static function delete($primary)
	{
		$id = (int)(is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
		$row = $id > 0 ? static::query()->setSelect(['SERVICE'])->where('ID', $id)->setLimit(1)->fetch() : null;
		if (($row['SERVICE'] ?? null) !== DocumentService::Vibeoffice->value)
		{
			return parent::delete($primary);
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			if (OpenDebtCarrier::filterProtectedRows(self::lockVibeofficeRows([$id])) !== [])
			{
				self::deactivateByIds([$id]);
				$result = new DeleteResult();
			}
			else
			{
				$result = parent::delete($primary);
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			self::rollbackKeepingCause($connection);

			throw $exception;
		}

		return $result;
	}

	public static function deleteBatch(array $filter)
	{
		if (
			$filter === []
			|| (array_key_exists('SERVICE', $filter) && $filter['SERVICE'] !== DocumentService::Vibeoffice->value)
		)
		{
			parent::deleteBatch($filter);

			return;
		}
		$where = [];
		foreach ($filter as $key => $value)
		{
			$where['=' . $key] = $value;
		}
		$where['=SERVICE'] = DocumentService::Vibeoffice->value;
		$vibeofficeIds = array_map('intval', array_column(static::getList([
			'select' => ['ID'],
			'filter' => $where,
		])->fetchAll(), 'ID'));
		if ($vibeofficeIds === [])
		{
			parent::deleteBatch($filter);

			return;
		}
		sort($vibeofficeIds);

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			// One small portion of contexts is held at a time; the row locks stay until the commit.
			foreach (array_chunk($vibeofficeIds, self::DELETE_CHUNK_SIZE) as $chunk)
			{
				$lockedIds = [];
				$protected = [];
				foreach (array_chunk($chunk, self::CONTEXT_READ_CHUNK_SIZE) as $portion)
				{
					$locked = self::lockVibeofficeRows($portion);
					array_push($protected, ...OpenDebtCarrier::filterProtectedRows($locked));
					array_push($lockedIds, ...array_map('intval', array_column($locked, 'ID')));
					unset($locked);
				}
				self::deactivateByIds($protected);
				$deletable = array_values(array_diff($lockedIds, $protected));
				if ($deletable !== [])
				{
					$connection->queryExecute(
						'DELETE FROM ' . $connection->getSqlHelper()->quote(static::getTableName())
						. ' WHERE ID IN (' . implode(', ', $deletable) . ')'
					);
				}
			}
			self::deleteOtherServicesBatch($filter);
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			self::rollbackKeepingCause($connection);

			throw $exception;
		}
	}

	/**
	 * Locks the Vibeoffice rows among the given IDs in the order of their keys and reads their CONTEXT.
	 *
	 * @param int[] $ids
	 * @return array[]
	 */
	private static function lockVibeofficeRows(array $ids): array
	{
		$ids = array_values(array_unique($ids));
		sort($ids);
		$rows = [];
		foreach (array_chunk($ids, self::DELETE_CHUNK_SIZE) as $chunk)
		{
			array_push($rows, ...DocumentStateRepository::fetchAllForUpdate(static::query()
				->setSelect(['ID', 'CONTEXT'])
				->whereIn('ID', $chunk)
				->where('SERVICE', DocumentService::Vibeoffice->value)
				->setOrder(['ID' => 'ASC'])
				->setLimit(count($chunk))));
		}

		return $rows;
	}

	/** A failed statement may have rolled the whole transaction back already: its error is the one to keep. */
	private static function rollbackKeepingCause(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable)
		{
		}
	}

	/** The rows of the filter that are not Vibeoffice ones, in one statement. */
	private static function deleteOtherServicesBatch(array $filter): void
	{
		$tableName = static::getTableName();
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$where = [];
		foreach ($filter as $key => $value)
		{
			$where[] = $helper->prepareAssignment($tableName, $key, $value);
		}
		$service = $helper->quote('SERVICE');
		$where[] = "({$service} IS NULL OR {$service} <> '"
			. $helper->forSql(DocumentService::Vibeoffice->value) . "')";

		$connection->queryExecute('DELETE FROM ' . $helper->quote($tableName) . ' WHERE ' . implode(' AND ', $where));
	}

	public static function deleteByService(DocumentService $service): void
	{
		static::deleteBatch([
			'SERVICE' => $service->value,
		]);
	}

	/**
	 * Writes the status of the session unless it is ended (terminated or waiting for its drop): a copy of the session
	 * read before the end must not resume it. The condition is checked by the database.
	 *
	 * @return int|null the status the session has after the write, null for a session which is gone.
	 */
	public static function changeStatusUnlessTerminal(int $id, int $status): ?int
	{
		parent::updateBatch(
			[
				'STATUS' => $status,
			],
			[
				'=ID' => $id,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);

		if (Application::getConnection()->getAffectedRowsCount() > 0)
		{
			return $status;
		}

		// MySQL does not count a row which already holds the value.
		$row = static::getRow([
			'select' => ['STATUS'],
			'filter' => ['=ID' => $id],
		]);

		return $row ? (int)$row['STATUS'] : null;
	}

	public static function deactivateByHash(string $hash): void
	{
		parent::updateBatch(
			[
				'STATUS' => self::STATUS_NON_ACTIVE,
			],
			[
				'=EXTERNAL_HASH' => $hash,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);
	}

	/**
	 * Marks the session terminated unless it has been ended already.
	 *
	 * @return bool true when this call changed the row
	 */
	public static function terminateUnlessEnded(int $id): bool
	{
		parent::updateBatch(
			[
				'STATUS' => self::STATUS_TERMINATED,
			],
			[
				'=ID' => $id,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * Marks the terminated session as waiting for a repeated drop. No other status turns into it.
	 *
	 * @param bool $keepsFinalSave the editor keeps the right to save, see self::STATUS_DROP_PENDING_KEEPS_SAVE
	 * @return bool true when this call changed the row
	 */
	public static function markDropPendingIfTerminated(int $id, bool $keepsFinalSave = false): bool
	{
		parent::updateBatch(
			[
				'STATUS' => $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING,
			],
			[
				'=ID' => $id,
				'=STATUS' => self::STATUS_TERMINATED,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * Adds the record with its own id unless a record of the id is there or its file is gone, the file being removed
	 * refusing it as any new session, see onBeforeAdd().
	 *
	 * The row of the file is locked for the check and the insert, as the deletion of the file locks it before it
	 * takes the sessions, see File::delete(): the record comes either before the deletion, which takes it then, or
	 * after it, when the file is gone, so no record outlives its file. The lock is waited for a second at most, see
	 * lockObjectRow().
	 *
	 * @return bool|null true when the record was added, false when it is not to be added, null when the lock of the
	 *     file was not given in time
	 */
	public static function addUnlessPresent(array $fields): ?bool
	{
		$id = (int)($fields['ID'] ?? 0);
		$objectId = (int)($fields['OBJECT_ID'] ?? 0);
		if ($id <= 0 || $objectId <= 0)
		{
			return false;
		}

		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$hasObject = static::lockObjectRow($objectId);
			$isAdded = $hasObject === true && static::addIfAbsent($fields);
			if ($isAdded)
			{
				$connection->commitTransaction();
			}
			else
			{
				$connection->rollbackTransaction();
			}

			return $hasObject === null ? null : $isAdded;
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	/**
	 * Adds the record with its own id unless a record of the id is there or its file is gone, without the lock of
	 * the row of the file, for a record the lock of whose file was not given, see addUnlessPresent(). A deletion of
	 * the file holding the lock may have taken the sessions of the file already, so the caller has the file checked
	 * under its lock later, see {@see \Bitrix\Disk\Infrastructure\Agent\RestoredSessionCheckAgent}. The insert
	 * waits for a lock a second at most as well: on MySQL the deletion of the sessions of the file holds the gap of
	 * their index, and then the file is going.
	 *
	 * @return bool true when the record was added
	 */
	public static function addUnlessPresentWithoutLock(array $fields): bool
	{
		$id = (int)($fields['ID'] ?? 0);
		$objectId = (int)($fields['OBJECT_ID'] ?? 0);
		if ($id <= 0 || $objectId <= 0 || ObjectTable::getCount(['=ID' => $objectId]) === 0)
		{
			return false;
		}

		$connection = Application::getConnection();
		$giveWaitBack = static::waitForLocksASecondAtMost($connection, inTransaction: false);
		try
		{
			return static::addIfAbsent($fields);
		}
		finally
		{
			$giveWaitBack();
		}
	}

	/**
	 * Locks the row of the object for the transaction open on the connection, the lock waited for a second at most:
	 * the lock is asked for by a pass bounded in time or by an agent which asks again later.
	 *
	 * @return bool|null true when the row is locked, false when there is no row of the object, null when the lock
	 *     was not given in time
	 */
	public static function lockObjectRow(int $objectId): ?bool
	{
		$connection = Application::getConnection();
		$giveWaitBack = static::waitForLocksASecondAtMost($connection, inTransaction: true);
		try
		{
			return (bool)$connection->query(
				'SELECT ID FROM ' . ObjectTable::getTableName() . " WHERE ID = {$objectId} FOR UPDATE",
			)->fetch();
		}
		catch (SqlQueryException)
		{
			return null;
		}
		finally
		{
			$giveWaitBack();
		}
	}

	/**
	 * @return bool true when the record was added; a record of the id added meanwhile refuses it
	 */
	private static function addIfAbsent(array $fields): bool
	{
		try
		{
			return static::getCount(['=ID' => (int)$fields['ID']]) === 0 && static::add($fields)->isSuccess();
		}
		catch (SqlQueryException)
		{
			return false;
		}
	}

	/**
	 * Makes a statement of the connection wait for a lock a second at most, see SqlDeadlineScope of Vibeoffice.
	 * PostgreSQL bounds it for the open transaction only: a statement failed there leaves the transaction able to
	 * do nothing but end, and its end gives the wait back.
	 *
	 * @return \Closure gives the connection the wait it had back
	 */
	private static function waitForLocksASecondAtMost(Connection $connection, bool $inTransaction): \Closure
	{
		if ($connection->getType() === 'pgsql' && $inTransaction)
		{
			$connection->queryExecute("SET LOCAL lock_timeout = '1000ms'");

			return static fn() => null;
		}
		if ($connection->getType() === 'pgsql')
		{
			$previous = (string)array_values($connection->query('SHOW lock_timeout')->fetch())[0];
			$connection->queryExecute("SET lock_timeout = '1000ms'");

			return static fn() => $connection->queryExecute(
				"SET lock_timeout = '" . $connection->getSqlHelper()->forSql($previous) . "'",
			);
		}

		$previous = (int)$connection->queryScalar('SELECT @@SESSION.innodb_lock_wait_timeout');
		$connection->queryExecute('SET SESSION innodb_lock_wait_timeout = 1');

		return static fn() => $connection->queryExecute("SET SESSION innodb_lock_wait_timeout = {$previous}");
	}

	/**
	 * Takes away the terminated OnlyOffice sessions among the given ones with one statement. A session which has
	 * changed its status since it was read stays: a terminated one is never taken by its key or person alone, as a
	 * pass of the trash may have terminated another session of them meanwhile, its drop still on the way.
	 *
	 * @param int[] $ids
	 */
	public static function deleteTerminatedOnlyOfficeByIds(array $ids): void
	{
		if ($ids === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();
		$query = new Query(static::getEntity());
		$query->setFilter([
			'@ID' => array_map('intval', $ids),
			'=STATUS' => self::STATUS_TERMINATED,
			'=SERVICE' => DocumentService::OnlyOffice->value,
		]);
		$query->getQuery();
		$alias = $sqlHelper->quote($query->getInitAlias()) . '.';
		$where = str_replace($alias, '', $query->getWhere());

		$connection->queryExecute('DELETE FROM ' . $sqlHelper->quote(static::getTableName()) . ' WHERE ' . $where);
	}

	/**
	 * Marks a session waiting for its drop whose editor keeps the right to save as terminated once the drop has been
	 * taken. A session waiting for its drop after a revoke of rights is not turned.
	 */
	public static function markTerminatedIfDropPending(int $id): bool
	{
		parent::updateBatch(
			[
				'STATUS' => self::STATUS_TERMINATED,
			],
			[
				'=ID' => $id,
				'=STATUS' => self::STATUS_DROP_PENDING_KEEPS_SAVE,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * Turns a session the pass of the trash left waiting for its drop into one waiting after a revoke of rights,
	 * which closes the key to the save: its file is back from the trash and its person has lost the right, or its
	 * public link is revoked.
	 */
	public static function markRevokedIfDropPendingKeepsSave(int $id): bool
	{
		parent::updateBatch(
			[
				'STATUS' => self::STATUS_DROP_PENDING,
			],
			[
				'=ID' => $id,
				'=STATUS' => self::STATUS_DROP_PENDING_KEEPS_SAVE,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * The files of a portion whose sessions wait for the repeated drop of the pass of the trash: the restore of a
	 * folder asks once for the portion, and only those files ask again in their own restore.
	 *
	 * @param int[] $objectIds
	 * @return array<int, true> ids of the files
	 */
	public static function findObjectsWithDropPendingKeepingSave(array $objectIds): array
	{
		if ($objectIds === [])
		{
			return [];
		}

		$found = [];
		$rows = static::getList([
			'select' => ['OBJECT_ID'],
			'filter' => [
				'@OBJECT_ID' => array_values($objectIds),
				'=STATUS' => self::STATUS_DROP_PENDING_KEEPS_SAVE,
			],
			'group' => ['OBJECT_ID'],
		]);
		while ($row = $rows->fetch())
		{
			$found[(int)$row['OBJECT_ID']] = true;
		}

		return $found;
	}

	/**
	 * Gives the sessions of a file back from the trash which wait for the repeated drop of the pass of the trash back
	 * to their editors: the server did not take the drop, so the editor is still open, and a drop of a live document
	 * is nobody's business any more. The save of the key finds them first as active, and a revoke of rights goes over
	 * them as over any live session. A session whose document the server has closed for sure - the final callback
	 * saved it or found no changes while the drop waited, and the deactivation leaves an ended row alone - is only
	 * closed: an opening must not get its key. A save the server may still hold under the key keeps it active.
	 */
	public static function reactivateDropPendingKeepingSave(int $objectId): void
	{
		$hashesById = array_column(static::getList([
			'select' => ['ID', 'EXTERNAL_HASH'],
			'filter' => [
				'=OBJECT_ID' => $objectId,
				'=STATUS' => self::STATUS_DROP_PENDING_KEEPS_SAVE,
			],
		])->fetchAll(), 'EXTERNAL_HASH', 'ID');
		if ($hashesById === [])
		{
			return;
		}

		$closedHashes = array_column(DocumentInfoTable::getList([
			'select' => ['EXTERNAL_HASH'],
			'filter' => [
				'@EXTERNAL_HASH' => array_values(array_unique($hashesById)),
				'@CONTENT_STATUS' => [
					DocumentInfoTable::CONTENT_STATUS_SAVED,
					DocumentInfoTable::CONTENT_STATUS_NO_CHANGES,
				],
			],
		])->fetchAll(), 'EXTERNAL_HASH', 'EXTERNAL_HASH');

		$idsByStatus = [];
		foreach ($hashesById as $id => $hash)
		{
			$status = isset($closedHashes[$hash]) ? self::STATUS_NON_ACTIVE : self::STATUS_ACTIVE;
			$idsByStatus[$status][] = (int)$id;
		}
		foreach ($idsByStatus as $status => $ids)
		{
			parent::updateBatch(
				[
					'STATUS' => $status,
				],
				[
					'@ID' => $ids,
					'=STATUS' => self::STATUS_DROP_PENDING_KEEPS_SAVE,
				]
			);
		}
	}

	/**
	 * Marks a session as waiting for its drop unless it has already ended.
	 *
	 * @param bool $keepsFinalSave the key stays open to the save, see self::STATUS_DROP_PENDING_KEEPS_SAVE
	 */
	public static function markDropPendingUnlessEnded(int $id, bool $keepsFinalSave = false): bool
	{
		parent::updateBatch(
			[
				'STATUS' => $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING,
			],
			[
				'=ID' => $id,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * Marks an active session of a board as waiting for its kick. A board session closed meanwhile is left as it is:
	 * the user has left the board, so no kick is needed for it.
	 *
	 * @param bool $keepsFinalSave the board keeps its save while waiting, see self::STATUS_DROP_PENDING_KEEPS_SAVE
	 */
	public static function markDropPendingIfActive(int $id, bool $keepsFinalSave = false): bool
	{
		parent::updateBatch(
			[
				'STATUS' => $keepsFinalSave ? self::STATUS_DROP_PENDING_KEEPS_SAVE : self::STATUS_DROP_PENDING,
			],
			[
				'=ID' => $id,
				'=STATUS' => self::STATUS_ACTIVE,
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0;
	}

	/**
	 * Ends the sessions of a board waiting for their kick once the board service has taken it. A board has no final
	 * save bound to the session, so nothing is kept for it: the session is inactive, as an ended one of a board was
	 * before the repeats of the kick.
	 *
	 * @param int[] $sessionIds
	 */
	public static function markNonActiveIfDropPending(array $sessionIds): void
	{
		if ($sessionIds === [])
		{
			return;
		}

		parent::updateBatch(
			[
				'STATUS' => self::STATUS_NON_ACTIVE,
			],
			[
				'@ID' => $sessionIds,
				'@STATUS' => self::DROP_PENDING_STATUSES,
			]
		);
	}

	/**
	 * Notes the kick the service did not take of sessions waiting for it, so that the next round tries the sessions
	 * not tried yet, or tried longer ago, first. CREATE_TIME is left as it is: it is when the session began, and the
	 * deferred save of a board checks the formats against it.
	 *
	 * @param int[] $sessionIds
	 */
	/**
	 * Keeps the guests read from the board service for a repeated kick of the guest sessions waiting for it, in the
	 * rows of those sessions: a list read again may run out of the time of the pass again.
	 *
	 * @param int[] $sessionIds
	 * @param string[] $guestIds
	 */
	public static function keepGuestsToKick(array $sessionIds, array $guestIds): void
	{
		if ($sessionIds === [])
		{
			return;
		}

		parent::updateBatch(
			[
				'GUESTS_TO_KICK' => Json::encode(array_values($guestIds)),
			],
			[
				'@ID' => $sessionIds,
				'@STATUS' => self::DROP_PENDING_STATUSES,
			]
		);
	}

	public static function markDropAttempted(array $sessionIds): void
	{
		if ($sessionIds === [])
		{
			return;
		}

		parent::updateBatch(
			[
				'DROP_ATTEMPT_TIME' => new DateTime(),
			],
			[
				'@ID' => $sessionIds,
				'@STATUS' => self::DROP_PENDING_STATUSES,
			]
		);
	}

	/**
	 * Puts a session waiting for its drop at the end of the queue of such sessions, which goes by CREATE_TIME: the
	 * time a session began means nothing to it any more, and the drop which keeps failing must not stand in the way
	 * of the others each round. A session whose revoke is in flight keeps its mark, see markDropRevokeInFlight().
	 */
	public static function postponeDropPending(int $sessionId): void
	{
		$now = new DateTime();
		parent::updateBatch(
			[
				'CREATE_TIME' => $now,
			],
			[
				'=ID' => $sessionId,
				'@STATUS' => self::DROP_PENDING_STATUSES,
				'<=CREATE_TIME' => $now,
			]
		);
	}

	/**
	 * Tells the opens of the key and user of a waiting session that its repeated revoke is being sent, for the given
	 * seconds at most: CREATE_TIME, which only orders the queue of the waiting sessions, is put in the future. A mark
	 * still in force is not taken over: one revoke of the session is in flight at a time. The end of the revoke deletes
	 * the session or gives the mark up, see endDropRevokeInFlight().
	 *
	 * @return DateTime|null the mark, null for a session gone, no longer waiting or with a revoke in flight already
	 */
	public static function markDropRevokeInFlight(int $sessionId, int $seconds): ?DateTime
	{
		$now = time();
		$mark = DateTime::createFromTimestamp($now + $seconds);
		parent::updateBatch(
			[
				'CREATE_TIME' => $mark,
			],
			[
				'=ID' => $sessionId,
				'@STATUS' => self::DROP_PENDING_STATUSES,
				'<=CREATE_TIME' => DateTime::createFromTimestamp($now),
			]
		);

		return Application::getConnection()->getAffectedRowsCount() > 0 ? $mark : null;
	}

	/**
	 * Gives up the mark of a revoke which failed and puts the session at the end of the queue; a mark of another
	 * revoke is not touched.
	 */
	public static function endDropRevokeInFlight(int $sessionId, DateTime $mark): void
	{
		parent::updateBatch(
			[
				'CREATE_TIME' => new DateTime(),
			],
			[
				'=ID' => $sessionId,
				'@STATUS' => self::DROP_PENDING_STATUSES,
				'=CREATE_TIME' => $mark,
			]
		);
	}

	/**
	 * The waiting sessions of the object and user whose repeated revoke is being sent, see markDropRevokeInFlight().
	 *
	 * @return array[] rows of the table
	 */
	public static function findDropRevokesInFlight(int $objectId, int $userId): array
	{
		return static::query()
			->setSelect(['*'])
			->where('SERVICE', DocumentService::Vibeoffice->value)
			->where('OBJECT_ID', $objectId)
			->where('USER_ID', $userId)
			->whereIn('STATUS', self::DROP_PENDING_STATUSES)
			->where('CREATE_TIME', '>', new DateTime())
			->fetchAll()
		;
	}

	public static function deactivateByIds(array $sessionIds): void
	{
		if ($sessionIds === [])
		{
			return;
		}

		parent::updateBatch(
			[
				'STATUS' => self::STATUS_NON_ACTIVE,
			],
			[
				'@ID' => $sessionIds,
			]
		);
	}

	/**
	 * The same for a whole portion of keys, asked of the database once.
	 *
	 * @param string[] $hashes
	 */
	public static function deactivateByHashes(array $hashes): void
	{
		if (empty($hashes))
		{
			return;
		}

		parent::updateBatch(
			[
				'STATUS' => self::STATUS_NON_ACTIVE,
			],
			[
				'@EXTERNAL_HASH' => $hashes,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);
	}

	public static function markAsBrokenByHash(string $hash): void
	{
		parent::updateBatch(
			[
				'STATUS' => self::STATUS_BROKEN,
			],
			[
				'=EXTERNAL_HASH' => $hash,
				'!@STATUS' => self::TERMINAL_STATUSES,
			]
		);
	}
}
