<?php

namespace Bitrix\Bizproc;

use Bitrix\Bizproc\Workflow\Template\DeleteByFilterAndCountTrait;
use Bitrix\Main;
use Bitrix\Main\ORM\Query\Query;

/**
 * Class SchedulerEventTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_SchedulerEvent_Query query()
 * @method static EO_SchedulerEvent_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_SchedulerEvent_Result getById($id)
 * @method static EO_SchedulerEvent_Result getList(array $parameters = [])
 * @method static EO_SchedulerEvent_Entity getEntity()
 * @method static \Bitrix\Bizproc\EO_SchedulerEvent createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\EO_SchedulerEvent_Collection createCollection()
 * @method static \Bitrix\Bizproc\EO_SchedulerEvent wakeUpObject($row)
 * @method static \Bitrix\Bizproc\EO_SchedulerEvent_Collection wakeUpCollection($rows)
 */
class SchedulerEventTable extends Main\Entity\DataManager
{
	use DeleteByFilterAndCountTrait;

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_bp_scheduler_event';
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		return array(
			'ID' => array(
				'data_type' => 'integer',
				'primary' => true,
				'autocomplete' => true,
			),
			'WORKFLOW_ID' => array(
				'data_type' => 'string'
			),
			'HANDLER' => array(
				'data_type' => 'string'
			),
			'EVENT_MODULE' => array(
				'data_type' => 'string'
			),
			'EVENT_TYPE' => array(
				'data_type' => 'string'
			),
			'ENTITY_ID' => array(
				'data_type' => 'string'
			),
			'EVENT_PARAMETERS' => array(
				'data_type' => 'text',
				'serialized' => true
			)
		);
	}

	public static function deleteBySubscription($workflowId, $handler, $eventModule, $eventType, $entityId = null)
	{
		$filter = Query::filter()
			->where('WORKFLOW_ID', (string)$workflowId)
			->where('HANDLER', (string)$handler)
			->where('EVENT_MODULE', (string)$eventModule)
			->where('EVENT_TYPE', (string)$eventType)
		;

		if ($entityId !== null)
		{
			$filter->where('ENTITY_ID', (string)$entityId);
		}

		static::deleteByFilterAndCount($filter);
	}

	public static function deleteByWorkflow($workflowId)
	{
		static::deleteByFilterAndCount(Query::filter()->where('WORKFLOW_ID', (string)$workflowId));
	}

	public static function isSubscribed($workflowId, $handler, $eventModule, $eventType, $entityId = null)
	{
		$filter = array(
			'=WORKFLOW_ID' => (string)$workflowId,
			'=HANDLER' => (string)$handler,
			'=EVENT_MODULE' => (string)$eventModule,
			'=EVENT_TYPE' => (string)$eventType
		);

		if ($entityId !== null)
			$filter['=ENTITY_ID'] = (string)$entityId;

		$row = static::getList(array(
			'select' => array('ID'),
			'filter' => $filter
		))->fetch();

		return (is_array($row));
	}

	public static function hasSubscriptions($eventModule, $eventType)
	{
		$filter = array(
			'=EVENT_MODULE' => $eventModule,
			'=EVENT_TYPE' => $eventType
		);

		$row = static::getList(array(
			'select' => array('ID'),
			'filter' => $filter,
			'limit' => 1
		))->fetch();

		return (is_array($row));
	}
}
