<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Class ExecutorPlanTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExecutorPlan_Query query()
 * @method static EO_ExecutorPlan_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExecutorPlan_Result getById($id)
 * @method static EO_ExecutorPlan_Result getList(array $parameters = [])
 * @method static EO_ExecutorPlan_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorPlan_Collection wakeUpCollection($rows)
 */
final class ExecutorPlanTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_exec_plan';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('VISIT_ID'))
				->configureRequired(true)
			,
			(new IntegerField('STOP_ID'))
				->configureRequired(true)
			,
			(new IntegerField('RUN_ID'))
				->configureRequired(true)
			,
			(new IntegerField('DRIVER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('ISSUER_ID'))
				->configureRequired(true)
			,
			(new DateField('PLAN_DATE'))
				->configureRequired(true)
			,
			(new DatetimeField('ISSUED_AT'))
				->configureRequired(true)
			,
			(new DatetimeField('FIRST_ISSUED_AT'))
				->configureRequired(true)
			,
		];
	}
}
