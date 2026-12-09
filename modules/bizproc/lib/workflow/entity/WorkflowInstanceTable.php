<?php

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Main;
use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
 * Class WorkflowInstanceTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowInstance_Query query()
 * @method static EO_WorkflowInstance_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowInstance_Result getById($id)
 * @method static EO_WorkflowInstance_Result getList(array $parameters = [])
 * @method static EO_WorkflowInstance_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowInstance createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowInstance_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowInstance wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowInstance_Collection wakeUpCollection($rows)
 */
class WorkflowInstanceTable extends Entity\DataManager
{
	use Main\ORM\Data\Internal\DeleteByFilterTrait;
	const LOCKED_TIME_INTERVAL = 300;

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_bp_workflow_instance';
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		return array(
			'ID' => array(
				'data_type' => 'string',
				'primary' => true,
			),
			'MODULE_ID' => array(
				'data_type' => 'string'
			),
			'ENTITY' => array(
				'data_type' => 'string'
			),
			'DOCUMENT_ID' => array(
				'data_type' => 'string'
			),
			'WORKFLOW_TEMPLATE_ID' => array(
				'data_type' => 'integer'
			),
			'WORKFLOW' => array(
				'data_type' => 'string'
			),
			'WORKFLOW_RO' => array(
				'data_type' => 'string'
			),
			'STARTED' => array(
				'data_type' => 'datetime'
			),
			'STARTED_BY' => array(
				'data_type' => 'integer'
			),
			'STARTED_USER' => array(
				'data_type' => '\Bitrix\Main\UserTable',
				'reference' => array(
					'=this.STARTED_BY' => 'ref.ID'
				),
				'join_type' => 'LEFT',
			),
			'STARTED_EVENT_TYPE' => array(
				'data_type' => 'integer'
			),
			'STATUS' => array(
				'data_type' => 'integer'
			),
			'MODIFIED' => array(
				'data_type' => 'datetime'
			),
			'OWNER_ID' => array(
				'data_type' => 'string'
			),
			'OWNED_UNTIL' => array(
				'data_type' => 'datetime'
			),
			'STATE' => array(
				'data_type' => '\Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable',
				'reference' => array(
					'=this.ID' => 'ref.ID'
				),
				'join_type' => 'LEFT',
			),
			'TEMPLATE' => array(
				'data_type' => '\Bitrix\Bizproc\WorkflowTemplateTable',
				'reference' => array(
					'=this.WORKFLOW_TEMPLATE_ID' => 'ref.ID'
				),
				'join_type' => 'LEFT'
			),
		);
	}

	public static function exists(string $workflowId)
	{
		return static::getCount(['=ID' => $workflowId]) > 0;
	}

	public static function getIdsByDocument(array $documentId)
	{
		$documentId = \CBPHelper::ParseDocumentId($documentId);
		$rows = static::getList([
			'select' => ['ID'],
			'filter' => [
				'=MODULE_ID' => $documentId[0],
				'=ENTITY' => $documentId[1],
				'=DOCUMENT_ID' => $documentId[2]
			]
		])->fetchAll();

		return array_column($rows, 'ID');
	}

	public static function countByDocument(array $documentId): int
	{
		$documentId = \CBPHelper::ParseDocumentId($documentId);
		$cnt = static::getCount([
			'=MODULE_ID' => $documentId[0],
			'=ENTITY' => $documentId[1],
			'=DOCUMENT_ID' => $documentId[2]
		]);

		return $cnt;
	}

	public static function getIdsByTemplateId(int ...$tplIds)
	{
		$filterKeyPrefix = count($tplIds) < 2 ? '=' : '@';
		if (count($tplIds) < 2)
		{
			$tplIds = reset($tplIds);
		}

		$rows = static::getList([
			'select' => ['ID'],
			'filter' => [
				$filterKeyPrefix.'WORKFLOW_TEMPLATE_ID' => $tplIds,
			]
		])->fetchAll();

		return array_column($rows, 'ID');
	}

	public static function mergeByDocument($paramFirstDocumentId, $paramSecondDocumentId)
	{
		$firstDocumentId = \CBPHelper::parseDocumentId($paramFirstDocumentId);
		$secondDocumentId = \CBPHelper::parseDocumentId($paramSecondDocumentId);

		$filter = Query::filter()
			->where('DOCUMENT_ID', (string)$secondDocumentId[2])
			->where('ENTITY', (string)$secondDocumentId[1])
			->where('MODULE_ID', (string)$secondDocumentId[0])
		;

		static::updateByFilter($filter, [
			'DOCUMENT_ID' => (string)$firstDocumentId[2],
			'ENTITY' => (string)$firstDocumentId[1],
			'MODULE_ID' => (string)$firstDocumentId[0],
		]);

		return true;
	}

	public static function migrateDocumentType($paramOldType, $paramNewType, $workflowTemplateIds)
	{
		$oldType = \CBPHelper::parseDocumentId($paramOldType);
		$newType = \CBPHelper::parseDocumentId($paramNewType);

		$templateIds = array_map('intval', $workflowTemplateIds);
		if (empty($templateIds))
		{
			return true;
		}

		$filter = Query::filter()
			->where('ENTITY', (string)$newType[1])
			->where('MODULE_ID', (string)$newType[0])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
		;

		static::updateByFilter($filter, [
			'ENTITY' => (string)$oldType[1],
			'MODULE_ID' => (string)$oldType[0],
		]);

		return true;
	}

	public static function isDebugWorkflow(string $workflowId)
	{
		$row = static::getList([
			'select' => ['STARTED_EVENT_TYPE'],
			'filter' => [
				'=ID' => $workflowId,
			]
		])->fetch();

		return $row && (int)$row['STARTED_EVENT_TYPE'] === \CBPDocumentEventType::Debug;
	}

	/**
	 * Conditional UPDATE of the instance rows matching an ORM filter, without ORM events.
	 * Does not clean the entity cache, as the former raw SQL.
	 *
	 * @internal Write of an instance row goes through CBPWorkflowPersister.
	 *
	 * @param array|ConditionTree $filter Rows to update; an empty filter is refused.
	 * @param array $data Values of scalar fields of the map.
	 * @return int Count of the affected rows.
	 * @throws Main\ArgumentException
	 */
	public static function updateByFilter(array|ConditionTree $filter, array $data): int
	{
		$entity = static::getEntity();

		$where = (string)Query::buildFilterSql($entity, $filter);
		if (trim($where) === '')
		{
			throw new Main\ArgumentException('Updating by empty filter is not allowed.', 'filter');
		}

		if (empty($data))
		{
			throw new Main\ArgumentException('Nothing to update.', 'data');
		}

		$dataToDb = [];
		foreach ($data as $fieldName => $value)
		{
			$field = $entity->hasField($fieldName) ? $entity->getField($fieldName) : null;
			if (!($field instanceof ScalarField))
			{
				throw new Main\ArgumentException("Field {$fieldName} is not a scalar field of the entity.", 'data');
			}

			$dataToDb[$fieldName] = $field->modifyValueBeforeSave($value, $data);
		}

		$connection = $entity->getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = $entity->getDBTableName();

		$update = $helper->prepareUpdate($tableName, static::replaceFieldName($dataToDb));
		$connection->queryExecute(
			'UPDATE ' . $helper->quote($tableName) . ' SET ' . $update[0] . ' WHERE ' . $where,
			$update[1]
		);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * Conditional DELETE of the instance rows matching an ORM filter, without ORM events.
	 * Cleans the entity cache after the count is taken.
	 *
	 * @internal Write of an instance row goes through CBPWorkflowPersister.
	 *
	 * @param array|ConditionTree $filter Rows to remove; an empty filter is refused.
	 * @return int Count of the removed rows.
	 * @throws Main\ArgumentException
	 */
	public static function deleteByFilterAndCount(array|ConditionTree $filter): int
	{
		$entity = static::getEntity();

		$where = (string)Query::buildFilterSql($entity, $filter);
		if (trim($where) === '')
		{
			throw new Main\ArgumentException('Deleting by empty filter is not allowed.', 'filter');
		}

		$connection = $entity->getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = $entity->getDBTableName();

		$connection->queryExecute('DELETE FROM ' . $helper->quote($tableName) . ' WHERE ' . $where);
		$count = $connection->getAffectedRowsCount();

		static::cleanCache();

		return $count;
	}

	/**
	 * @internal Write of an instance row goes through CBPWorkflowPersister.
	 *
	 * @param array $data Entity data.
	 * @return Main\ORM\Data\AddResult
	 */
	public static function add(array $data)
	{
		return parent::add($data);
	}

	/**
	 * @internal Write of an instance row goes through CBPWorkflowPersister.
	 *
	 * @param mixed $primary Primary key.
	 * @param array $data Entity data.
	 * @return Main\ORM\Data\UpdateResult
	 */
	public static function update($primary, array $data)
	{
		return parent::update($primary, $data);
	}
}
