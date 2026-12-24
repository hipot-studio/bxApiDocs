<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

/**
 * A calculation of the order of the stops of a driver, its outcome and its undo. STATUS is running, applied,
 * no_better, failed, changed or undone.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Optimization_Query query()
 * @method static EO_Optimization_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Optimization_Result getById($id)
 * @method static EO_Optimization_Result getList(array $parameters = [])
 * @method static EO_Optimization_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Optimization_Collection wakeUpCollection($rows)
 */
class OptimizationTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_optimization';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new DateField('RUN_DATE'))
				->configureRequired(true)
			,
			(new IntegerField('DRIVER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('AUTHOR_ID'))
				->configureRequired(true)
			,
			(new DatetimeField('STARTED_AT'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new StringField('STATUS'))
				->configureRequired(true)
				->configureSize(16)
			,
			(new StringField('FINGERPRINT'))
				->configureRequired(true)
				->configureSize(64)
			,
			(new TextField('PREV_ORDER'))
				->configureNullable()
			,
			(new TextField('NEW_ORDER'))
				->configureNullable()
			,
			(new StringField('APPLIED_FINGERPRINT'))
				->configureSize(64)
				->configureNullable()
			,
			(new TextField('SUMMARY'))
				->configureNullable()
			,
		];
	}
}
