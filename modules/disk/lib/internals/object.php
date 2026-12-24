<?php
namespace Bitrix\Disk\Internals;

use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;
use Bitrix\Disk\Internal\Service\UploadCleanup\MarkerService;
use Bitrix\Main\Application;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\MysqlCommonConnection;
use Bitrix\Main\Entity;
use Bitrix\Main\Entity\Result;
use Bitrix\Main\Entity\UpdateResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Viewer\FilePreviewTable;

Loc::loadMessages(__FILE__);

/**
 * Class ObjectTable
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> NAME string(255) optional
 * <li> TYPE int optional
 * <li> CODE string(50) optional
 * <li> XML_ID string(50) optional
 * <li> STORAGE_ID int mandatory
 * <li> REAL_OBJECT_ID int optional
 * <li> PARENT_ID int optional
 * <li> CONTENT_PROVIDER string optional
 * <li> CREATE_TIME datetime mandatory
 * <li> UPDATE_TIME datetime optional
 * <li> SYNC_UPDATE_TIME datetime optional
 * <li> DELETE_TIME datetime optional
 * <li> CREATED_BY int mandatory
 * <li> UPDATED_BY int optional
 * <li> DELETED_BY int optional
 * <li> GLOBAL_CONTENT_VERSION int optional
 * <li> FILE_ID int optional
 * <li> SIZE int optional
 * <li> EXTERNAL_HASH string(255) optional
 * <li> ETAG string(255) optional
 * <li> DELETED_TYPE int optional
 * <li> TYPE_FILE int optional
 * <li> PREVIEW_ID int optional
 * <li> VIEW_ID int optional
 * <li> SEARCH_INDEX string optional
 * <li> UNIQUE_CODE string optional
 * <li> HAS_UPLOAD_CLEANUP_MARKER bool optional
 * <li> NAME_KEY string(64) optional
 * <li> ENCRYPTION_STATE int optional (null: not checked, see ContentEncryptionState)
 * </ul>
 *
 * @package Bitrix\Disk
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Object_Query query()
 * @method static EO_Object_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Object_Result getById($id)
 * @method static EO_Object_Result getList(array $parameters = [])
 * @method static EO_Object_Entity getEntity()
 * @method static \Bitrix\Disk\Internals\EO_Object createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internals\EO_Object_Collection createCollection()
 * @method static \Bitrix\Disk\Internals\EO_Object wakeUpObject($row)
 * @method static \Bitrix\Disk\Internals\EO_Object_Collection wakeUpCollection($rows)
 */

Loc::loadMessages(__FILE__);

class ObjectTable extends DataManager
{
	private const CLEANUP_MARKER_REVOKE_FIELDS = [
		'GLOBAL_CONTENT_VERSION',
		'FILE_ID',
		'SIZE',
		'ETAG',
		'NAME',
		'PARENT_ID',
		'STORAGE_ID',
		'DELETED_BY',
		'DELETED_TYPE',
	];

	const TYPE_FOLDER = 2;
	const TYPE_FILE   = 3;

	/** Subtree membership is checked by joining the path table. */
	const SUBTREE_CHECK_JOIN   = 'join';
	/** Subtree membership is checked by EXISTS over the path table, see self::getDescendants(). */
	const SUBTREE_CHECK_EXISTS = 'exists';

	private const FIELD_SUBTREE_CHECK = 'SUBTREE_CHECK';

	const DELETED_TYPE_NONE  = 0;
	const DELETED_TYPE_ROOT  = 3;
	const DELETED_TYPE_CHILD = 4;

	const EVENT_ON_BEFORE_MOVE = "OnBeforeMove";
	const EVENT_ON_MOVE        = "OnMove";
	const EVENT_ON_AFTER_MOVE  = "OnAfterMove";

	const EVENT_ON_BEFORE_UPDATE_ATTR_BY_FILTER = "OnBeforeUpdateAttrByFilter";
	const EVENT_ON_UPDATE_ATTR_BY_FILTER        = "OnUpdateAttrByFilter";
	const EVENT_ON_AFTER_UPDATE_ATTR_BY_FILTER  = "OnAfterUpdateAttrByFilter";

	public static function add(array $data)
	{
		if(isset($data['CREATED_BY']) && !isset($data['UPDATED_BY']))
		{
			$data['UPDATED_BY'] = $data['CREATED_BY'];
		}

		return parent::add($data);
	}

	public static function getTableName()
	{
		return 'b_disk_object';
	}

	public static function getMap()
	{
		return array(
			'ID' => array(
				'data_type' => 'integer',
				'primary' => true,
				'autocomplete' => true,
			),
			'NAME' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateName'),
				'title' => Loc::getMessage('DISK_OBJECT_ENTITY_NAME_FIELD'),
			),
			'TYPE' => array(
				'data_type' => 'enum',
				'values' => static::getListOfTypeValues(),
			),
			'CODE' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateCode'),
			),
			'XML_ID' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateXmlId'),
			),
			'STORAGE_ID' => array(
				'data_type' => 'integer',
				'required' => true,
			),
			'STORAGE' => array(
				'data_type' => '\Bitrix\Disk\Internals\StorageTable',
				'reference' => array(
					'=this.STORAGE_ID' => 'ref.ID'
				),
				'join_type' => 'INNER',
			),
			'REAL_OBJECT_ID' => array(
				'data_type' => 'integer',
			),
			'REAL_OBJECT' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectTable',
				'reference' => array(
					'=this.REAL_OBJECT_ID' => 'ref.ID'
				),
				'join_type' => 'INNER',
			),
			'LOCK' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectLockTable',
				'reference' => array(
					'=this.REAL_OBJECT_ID' => 'ref.OBJECT_ID'
				)
			),
			'TTL' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectTtlTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				)
			),
			'PARENT_ID' => array(
				'data_type' => 'integer',
			),
			'CONTENT_PROVIDER' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateContentProvider'),
			),
			'CREATE_TIME' => array(
				'data_type' => 'datetime',
				'required' => true,
				'default_value' => function() {
					return new DateTime();
				},
			),
			'UPDATE_TIME' => array(
				'data_type' => 'datetime',
				'default_value' => function() {
					return new DateTime();
				},
			),
			'SYNC_UPDATE_TIME' => array(
				'data_type' => 'datetime',
				'default_value' => function() {
					return new DateTime();
				},
			),
			'DELETE_TIME' => array(
				'data_type' => 'datetime',
			),
			'CREATED_BY' => array(
				'data_type' => 'integer',
			),
			'CREATE_USER' => array(
				'data_type' => 'Bitrix\Main\UserTable',
				'reference' => array(
					'=this.CREATED_BY' => 'ref.ID'
				),
			),
			'UPDATED_BY' => array(
				'data_type' => 'integer',
			),
			'UPDATE_USER' => array(
				'data_type' => 'Bitrix\Main\UserTable',
				'reference' => array(
					'=this.UPDATED_BY' => 'ref.ID'
				),
			),
			'DELETED_BY' => array(
				'data_type' => 'integer',
			),
			'DELETE_USER' => array(
				'data_type' => 'Bitrix\Main\UserTable',
				'reference' => array(
					'=this.DELETED_BY' => 'ref.ID'
				),
			),
			'GLOBAL_CONTENT_VERSION' => array(
				'data_type' => 'integer',
			),
			'FILE_ID' => array(
				'data_type' => 'integer',
			),
			'FILE_CONTENT' => array(
				'data_type' => Main\FileTable::class,
				'reference' => array(
					'=this.FILE_ID' => 'ref.ID'
				),
				'join_type' => 'LEFT',
			),
			'SIZE' => array(
				'data_type' => 'integer',
			),
			'EXTERNAL_HASH' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateExternalHash'),
			),
			'ETAG' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateEtag'),
			),
			'DELETED_TYPE' => array(
				'data_type' => 'enum',
				'values' => static::getListOfDeletedTypes(),
				'default_value' => self::DELETED_TYPE_NONE,
			),
			'TYPE_FILE' => array(
				'data_type' => 'enum',
				'values' => TypeFile::getListOfValues(),
			),
			'PATH_PARENT' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectPathTable',
				'reference' => array(
					'=this.ID' => 'ref.PARENT_ID'
				),
				'join_type' => 'INNER',
			),
			'PATH_CHILD' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectPathTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'INNER',
			),
			'RECENTLY_USED' => array(
				'data_type' => '\Bitrix\Disk\Internals\RecentlyUsedTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'INNER',
			),
			'PREVIEW' => array(
				'data_type' => FilePreviewTable::class,
				'reference' => array(
					'=this.FILE_ID' => 'ref.FILE_ID'
				),
				'join_type' => 'LEFT',
			),
			'PREVIEW_ID' => array(
				'data_type' => 'integer',
			),
			'VIEW_ID' => array(
				'data_type' => 'integer',
			),
			'SEARCH_INDEX' => array(
				'data_type' => 'string',
				'expression'  => [
					'%%TABLE_ALIAS.SEARCH_INDEX'
				],
			),
			'HEAD_INDEX' => array(
				'data_type' => '\Bitrix\Disk\Internals\Index\ObjectHeadIndexTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'INNER',
			),
			'EXTENDED_INDEX' => array(
				'data_type' => '\Bitrix\Disk\Internals\Index\ObjectExtendedIndexTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'INNER',
			),
			'OPTIONAL_EXTENDED_INDEX' => array(
				'data_type' => '\Bitrix\Disk\Internals\Index\ObjectExtendedIndexTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'LEFT',
			),
			'HAS_SEARCH_INDEX' => array(
				'data_type' => 'boolean',
				'expression'  => [
					'CASE WHEN %%TABLE_ALIAS.SEARCH_INDEX IS NOT NULL THEN TRUE ELSE FALSE END'
				],
			),
			'TRACKED_OBJECT' => array(
				'data_type' => '\Bitrix\Disk\Internals\TrackedObjectTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID'
				),
				'join_type' => 'INNER',
			),
			'UNIQUE_CODE' => array(
				'data_type' => 'string',
				'validation' => array(__CLASS__, 'validateUniqueCode'),
			),
			'UPLOAD_INTENT_TOKEN' => array(
				'data_type' => 'string',
			),
			'HAS_UPLOAD_CLEANUP_MARKER' => array(
				'data_type' => 'boolean',
				'values' => array(0, 1),
				'default_value' => 0,
			),
			'NAME_KEY' => array(
				'data_type' => 'string',
			),
			'ENCRYPTION_STATE' => array(
				'data_type' => 'integer',
			),
			'ALLOW_DOWNLOAD_ON_READ' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectOptionsTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID',
					'=ref.NAME' => ['?', ObjectOptionsTable::NAME_ALLOW_DOWNLOAD_ON_READ],
				),
				'join_type' => 'LEFT',
			),
			'ALLOW_MANAGE_PUBLIC_ACCESS_ON_READ' => array(
				'data_type' => '\Bitrix\Disk\Internals\ObjectOptionsTable',
				'reference' => array(
					'=this.ID' => 'ref.OBJECT_ID',
					'=ref.NAME' => ['?', ObjectOptionsTable::NAME_ALLOW_MANAGE_PUBLIC_ACCESS_ON_READ],
				),
				'join_type' => 'LEFT',
			),
		);
	}

	public static function getListOfTypeValues()
	{
		return array(self::TYPE_FILE, self::TYPE_FOLDER);
	}

	public static function getListOfDeletedTypes()
	{
		return array(self::DELETED_TYPE_NONE, self::DELETED_TYPE_CHILD, self::DELETED_TYPE_ROOT);
	}

	public static function validateName()
	{
		return array(
			new Entity\Validator\Length(null, 255),
			new CallableValidator(function($value, $primary, array $row, Entity\Field $field){
				if($value && !Path::validateFilename($value))
				{
					return Loc::getMessage(
						"DISK_OBJECT_ENTITY_ERROR_FIELD_NAME_HAS_INVALID_CHARS",
						array("#FIELD#" => $field->getTitle())
					);
				}

				return true;
			}),
		);
	}

	public static function validateCode()
	{
		return array(
			new Entity\Validator\Length(null, 50),
		);
	}

	public static function validateUniqueCode(): array
	{
		return [
			new Entity\Validator\Unique,
			new Entity\Validator\Length(UniqueCode::DEFAULT_LENGTH, UniqueCode::DEFAULT_LENGTH),
		];
	}

	public static function validateXmlId()
	{
		return array(
			new Entity\Validator\Length(null, 50),
		);
	}

	public static function validateExternalHash()
	{
		return array(
			new Entity\Validator\Length(null, 255),
		);
	}

	public static function validateEtag()
	{
		return array(
			new Entity\Validator\Length(null, 255),
		);
	}

	public static function validateContentProvider()
	{
		return array(
			new Entity\Validator\Length(null, 10),
		);
	}

	public static function checkFields(Result $result, $primary, array $data)
	{
		if($result instanceof Entity\UpdateResult)
		{
			if(isset($data['STORAGE_ID']))
			{
				$field = static::getEntity()->getField('STORAGE_ID');
				$result->addError(new Entity\FieldError(
					$field,
					Loc::getMessage("DISK_OBJECT_ENTITY_ERROR_UPDATE_STORAGE_ID", array("#FIELD#" => $field->getTitle()))
				));
			}
			if(isset($data['PARENT_ID']))
			{
				$field = static::getEntity()->getField('PARENT_ID');
				$result->addError(new Entity\FieldError(
					$field,
					Loc::getMessage("DISK_OBJECT_ENTITY_ERROR_UPDATE_PARENT_ID", array("#FIELD#" => $field->getTitle()))
				));
			}
		}

		parent::checkFields($result, $primary, $data);
	}

	public static function onBeforeAdd(Entity\Event $event)
	{
		$result = new Entity\EventResult();
		$data = $event->getParameter('fields');
		if (isset($data['NAME']))
		{
			$result->modifyFields(['NAME_KEY' => ObjectNameKey::of((string)$data['NAME'])]);
		}

		return $result;
	}

	public static function onAfterAdd(Entity\Event $event)
	{
		$fields = $event->getParameter('fields');
		$fields['ID'] = $event->getParameter('id');

		if($fields['ID'] && empty($fields['REAL_OBJECT_ID']))
		{
			static::update($fields['ID'], array('REAL_OBJECT_ID' => $fields['ID']));
		}

		if(!empty($fields['PARENT_ID']))
		{
			ObjectPathTable::appendTo($fields['ID'], $fields['PARENT_ID']);
		}
		else
		{
			ObjectPathTable::addAsRoot($fields['ID']);
		}
	}

	public static function onBeforeUpdate(Entity\Event $event)
	{
		$result = new Entity\EventResult();
		/** @var array $data */
		$data = $event->getParameter('fields');
		if(isset($data['UPDATE_TIME']))
		{
			$result->modifyFields(array('SYNC_UPDATE_TIME' => new DateTime()));
		}
		if (isset($data['NAME']))
		{
			$result->modifyFields($result->getModified() + ['NAME_KEY' => ObjectNameKey::of((string)$data['NAME'])]);
		}

		/** @var EO_Object $object */
		$object = $event->getParameter('object');
		$isSetUniqueCodeField = isset(static::getMap()['UNIQUE_CODE']);
		if ($isSetUniqueCodeField && $object->remindActual('UNIQUE_CODE') !== null)
		{
			$result->unsetField('UNIQUE_CODE');
		}

		if (array_intersect(array_keys($data), self::CLEANUP_MARKER_REVOKE_FIELDS))
		{
			$primary = $event->getParameter('id');
			$objectId = is_array($primary) ? (int)($primary['ID'] ?? 0) : (int)$primary;
			$hasMarker = array_key_exists('HAS_UPLOAD_CLEANUP_MARKER', $data)
				? (bool)$data['HAS_UPLOAD_CLEANUP_MARKER']
				: $object->remindActual('HAS_UPLOAD_CLEANUP_MARKER')
			;
			$markerService = new MarkerService();
			if (
				$objectId > 0
				&& !$markerService->revokeBeforeUse($objectId, $hasMarker === null ? null : (bool)$hasMarker)
			)
			{
				$result->addError(new Entity\EntityError(MarkerService::ERROR_FILE_IS_BEING_REMOVED));
			}
			elseif ($objectId > 0 && $hasMarker !== null)
			{
				// modifyFields() replaces the whole set, so the sync mark raised above has to be carried along
				$result->modifyFields($result->getModified() + [
					'HAS_UPLOAD_CLEANUP_MARKER' => $markerService->markerPresenceHint($objectId, (bool)$hasMarker) ? 1 : 0,
				]);
			}
		}

		return $result;
	}

	public static function delete($primary)
	{
		$deleteResult = parent::delete($primary);
		if ($deleteResult->isSuccess())
		{
			ObjectPathTable::deleteByObject($primary);
			UnifiedLinkAccessRepository::deleteByObjectId((int)$primary);
			ObjectOptionsTable::deleteByFilter(['=OBJECT_ID' => $primary]);
		}

		return $deleteResult;
	}

	/**
	 * Move object from node to another node.
	 * Use this method instead update.
	 * If the target node already holds an object with the same name (UX_DISK_OBJECT_PARENT_NAME_KEY),
	 * returns a failed result with the error code ObjectNameService::ERROR_NON_UNIQUE_NAME.
	 * Rows whose NAME_KEY is not filled yet are not guarded by the database.
	 * @param $primary
	 * @param $newParentId
	 * @return \Bitrix\Main\Entity\UpdateResult
	 */
	public static function move($primary, $newParentId, ?bool $hasUploadCleanupMarker = null)
	{
		$newParentId = (int)$newParentId;
		// check primary
		static::normalizePrimary($primary);
		static::validatePrimary($primary);

		$data = array(
			'PARENT_ID' => $newParentId,
		);
		$entity = static::getEntity();
		$result = new UpdateResult();
		$objectId = (int)($primary['ID'] ?? 0);
		if (
			$objectId > 0
			&& !(new MarkerService())->revokeBeforeUse($objectId, $hasUploadCleanupMarker)
		)
		{
			$result->addError(new Entity\EntityError(MarkerService::ERROR_FILE_IS_BEING_REMOVED));

			return $result;
		}

		$event = new Entity\Event($entity, self::EVENT_ON_BEFORE_MOVE, array("id"=>$primary, "fields"=>$data));
		$event->send();
		$event->getErrors($result);
		$data = $event->mergeFields($data);

		// check data
//		static::checkFields($result, $primary, $data);

		if(!$result->isSuccess(true))
		{
			return $result;
		}

		$event = new Entity\Event($entity, self::EVENT_ON_MOVE, array("id"=>$primary, "fields"=>$data));
		$event->send();

		// save data
		$connection = Main\Application::getConnection();
		$helper = $connection->getSqlHelper();

		$tableName = static::getEntity()->getDBTableName();
		$update = $helper->prepareUpdate($tableName, array('PARENT_ID' => $newParentId));

		$id = array();
		foreach ($primary as $k => $v)
		{
			$id[] = $helper->prepareAssignment($tableName, $k, $v);
		}
		$where = implode(' AND ', $id);

		$sql = "UPDATE ".$tableName." SET ".$update[0]." WHERE ".$where;
		try
		{
			$connection->queryExecute($sql, $update[1]);
		}
		catch (DuplicateEntryException)
		{
			$result = new UpdateResult();
			$result->addError(new Entity\EntityError(
				Loc::getMessage('DISK_OBJECT_ENTITY_ERROR_MOVE_NON_UNIQUE_NAME'),
				ObjectNameService::ERROR_NON_UNIQUE_NAME
			));

			return $result;
		}

		// affected rows must be read before ObjectPathTable::moveTo() runs its own queries on this connection
		$result = new UpdateResult();
		$result->setAffectedRowsCount($connection);
		$result->setData(array('PARENT_ID' => $newParentId));

		// the object and the path tree are written by two statements without a transaction, so there is a window
		// where a listing already shows the new parent while rights are still resolved through the old one.
		// The path tree goes last on purpose: a failed update above must leave no garbage in it.
		ObjectPathTable::moveTo($primary['ID'], $newParentId);

		$event = new Entity\Event($entity, self::EVENT_ON_AFTER_MOVE, array("id"=>$primary, "fields"=>$data));
		$event->send();

		return $result;
	}

	public static function updateSyncTime($objectId, DateTime $dateTime)
	{
		$objectId = (int)$objectId;

		$connection = Application::getInstance()->getConnection();
		$table = static::getTableName();
		$tablePath = ObjectPathTable::getTableName();

		$helper = $connection->getSqlHelper();
		$update = $helper->prepareUpdate($table, ['SYNC_UPDATE_TIME' => $dateTime,]);

		if ($connection instanceof MysqlCommonConnection)
		{
			$sql = "
				UPDATE {$table} obj
				INNER JOIN {$tablePath} p ON p.OBJECT_ID = obj.ID
				SET {$update[0]}
				WHERE p.PARENT_ID = {$objectId}
			";
		}
		else
		{
			$sql = "
				UPDATE {$table} AS obj
				SET {$update[0]}
				FROM {$tablePath} p
				WHERE obj.ID = p.OBJECT_ID
				  AND p.PARENT_ID = {$objectId};";
		}

		$connection->queryExecute($sql, $update[1]);
	}

	/**
	 * Usage: only if you want to update "unnormalized" attributes (symlink object)
	 * @param array $attributes
	 * @param array $filter
	 * @return \Bitrix\Main\Entity\Result
	 * @internal
	 */
	public static function updateAttributesByFilter(array $attributes, array $filter)
	{
		$entity = static::getEntity();
		$result = new Result();

		$event = new Entity\Event($entity, self::EVENT_ON_BEFORE_UPDATE_ATTR_BY_FILTER, array(
			'fields' => $attributes,
			'filter' => $filter
		));
		$event->send();
		$event->getErrors($result);
		$attributes = $event->mergeFields($attributes);

		//static::checkFields($result, null, $attributes);
		if(!$result->isSuccess(true))
		{
			return $result;
		}

		$event = new Entity\Event($entity, self::EVENT_ON_UPDATE_ATTR_BY_FILTER, array(
			'fields' => $attributes,
			'filter' => $filter
		));
		$event->send();

		$connection = Main\Application::getConnection();
		$helper = $connection->getSqlHelper();

		if (isset($attributes['NAME']))
		{
			$attributes['NAME_KEY'] = ObjectNameKey::of((string)$attributes['NAME']);
		}

		$tableName = static::getEntity()->getDBTableName();
		$update = $helper->prepareUpdate($tableName, $attributes);

		$filterAttributes = array();
		foreach ($filter as $k => $v)
		{
			$filterAttributes[] = $helper->prepareAssignment($tableName, $k, $v);
		}
		$where = implode(' AND ', $filterAttributes);

		$sql = "UPDATE ".$tableName." SET ".$update[0]." WHERE ".$where;
		$connection->queryExecute($sql, $update[1]);

		$event = new Entity\Event($entity, self::EVENT_ON_AFTER_UPDATE_ATTR_BY_FILTER, array(
			'fields' => $attributes,
			'filter' => $filter
		));
		$event->send();

		return $result;
	}

	/**
	 * Get all descendants by this folder.
	 * @param       $objectId
	 * @param array $parameters Key "subtree_check" selects how membership in the subtree is checked:
	 *                          self::SUBTREE_CHECK_JOIN (default) or self::SUBTREE_CHECK_EXISTS.
	 *                          With self::SUBTREE_CHECK_EXISTS fields of the path table are not
	 *                          available in select, filter and order.
	 * @return Main\DB\ArrayResult|Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Exception
	 */
	public static function getDescendants($objectId, $parameters = array())
	{
		if(!isset($parameters['filter']))
		{
			$parameters['filter'] = array();
		}
		if(!isset($parameters['select']))
		{
			$parameters['select'] = array('*');
		}

		$subtreeCheck = $parameters['subtree_check'] ?? self::SUBTREE_CHECK_JOIN;
		unset($parameters['subtree_check']);

		if ($subtreeCheck === self::SUBTREE_CHECK_EXISTS)
		{
			$parameters = static::addSubtreeCheckByExists($parameters, (int)$objectId);
		}
		else
		{
			$parameters['filter']['PATH_CHILD.PARENT_ID'] = $objectId;
			$parameters['filter']['!PATH_CHILD.OBJECT_ID'] = $objectId;
		}

		return static::getList($parameters);
	}

	/**
	 * Adds the subtree condition of self::SUBTREE_CHECK_EXISTS to the parameters of getDescendants().
	 * A caller that has conditions of its own to place after it adds the condition itself; getDescendants()
	 * then finds it in the filter and leaves it where the caller put it.
	 *
	 * The filter of the caller has to be a conjunction: the subtree condition and the exclusion of the
	 * container are written into its top level, and under "LOGIC" => "OR" they would become alternatives
	 * of it instead, leaving the answer with the whole table but the container.
	 *
	 * @throws Main\ArgumentException When the filter of the caller is not a conjunction.
	 */
	public static function addSubtreeCheckByExists(array $parameters, int $objectId): array
	{
		$parameters['filter'] ??= array();
		if (isset($parameters['filter']['LOGIC']) && $parameters['filter']['LOGIC'] !== 'AND')
		{
			throw new Main\ArgumentException(
				'Subtree check by exists requires a conjunctive filter',
				'parameters[filter][LOGIC]'
			);
		}

		if (array_key_exists('=' . self::FIELD_SUBTREE_CHECK, $parameters['filter']))
		{
			return $parameters;
		}

		$parameters['runtime'] ??= array();
		$parameters['runtime'][] = static::buildSubtreeCheckField($objectId);
		$parameters['filter']['=' . self::FIELD_SUBTREE_CHECK] = true;
		// the container is left out by a block of its own: the "!=ID" key belongs to the caller
		$parameters['filter'][] = array('!=ID' => $objectId);

		return $parameters;
	}

	/**
	 * Membership in the subtree as a per row EXISTS instead of a join with the path table.
	 * Keeps the object table leading in the plan: rows are narrowed by its own indexes and only the
	 * survivors are probed against the tree by the unique key of the path table.
	 */
	private static function buildSubtreeCheckField(int $objectId): Entity\ExpressionField
	{
		$pathTable = ObjectPathTable::getTableName();

		return new Entity\ExpressionField(
			self::FIELD_SUBTREE_CHECK,
			"CASE WHEN EXISTS(
				SELECT 1 FROM {$pathTable} path
				WHERE path.OBJECT_ID = %s AND path.PARENT_ID = {$objectId}
			) THEN 1 ELSE 0 END",
			array('ID'),
			array('data_type' => 'boolean')
		);
	}

	/**
	 * Get all ancestors by this folder.
	 * @param       $objectId
	 * @param array $parameters
	 * @return Main\DB\ArrayResult|Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Exception
	 */
	public static function getAncestors($objectId, $parameters = array())
	{
		if(!isset($parameters['filter']))
		{
			$parameters['filter'] = array();
		}
		if(!isset($parameters['select']))
		{
			$parameters['select'] = array('*');
		}

		$parameters['filter']['PATH_PARENT.OBJECT_ID'] = $objectId;
		$parameters['filter']['!PATH_PARENT.PARENT_ID'] = $objectId;

		return static::getList($parameters);
	}

	/**
	 * Get direct children.
	 * @param       $objectId
	 * @param array $parameters
	 * @return Main\DB\ArrayResult|Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Exception
	 */
	public static function getChildren($objectId, $parameters = array())
	{
		if(!isset($parameters['filter']))
		{
			$parameters['filter'] = array();
		}
		if(!isset($parameters['select']))
		{
			$parameters['select'] = array('*');
		}

		$parameters['filter']['PARENT_ID'] = $objectId;

		return static::getList($parameters);
	}

	/**
	 * Get all ancestors by this folder.
	 * @param       $objectId
	 * @param array $parameters
	 * @return Main\DB\ArrayResult|Main\DB\Result
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public static function getParents($objectId, $parameters = array())
	{
		return static::getAncestors($objectId, $parameters);
	}

	/**
	 * @param $primary
	 * @param DateTime $dateTime
	 *
	 * @return Main\ORM\Data\UpdateResult
	 */
	public static function changeSyncDateTime($primary, DateTime $dateTime)
	{
		return static::update($primary, ['SYNC_UPDATE_TIME' => $dateTime]);
	}
}
