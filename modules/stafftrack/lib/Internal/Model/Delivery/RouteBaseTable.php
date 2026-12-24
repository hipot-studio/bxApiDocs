<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * The bases of an issued route as they were at the issue: KIND is start, gate or finish, SORT orders the rows,
 * PLAN_AT is seconds from midnight. A later change of the base does not touch these rows.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RouteBase_Query query()
 * @method static EO_RouteBase_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RouteBase_Result getById($id)
 * @method static EO_RouteBase_Result getList(array $parameters = [])
 * @method static EO_RouteBase_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteBase_Collection wakeUpCollection($rows)
 */
class RouteBaseTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_route_base';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('RUN_ID'))
				->configureRequired(true)
			,
			(new IntegerField('DRIVER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('ISSUE_ID'))
				->configureRequired(true)
			,
			(new StringField('KIND'))
				->configureRequired(true)
				->configureSize(8)
			,
			(new IntegerField('SORT'))
				->configureRequired(true)
			,
			(new IntegerField('BEFORE_STOP_ID'))
				->configureNullable()
			,
			(new IntegerField('BASE_ID'))
				->configureRequired(true)
			,
			(new StringField('MODE'))
				->configureRequired(true)
				->configureSize(1)
			,
			(new StringField('TITLE'))
				->configureRequired(true)
				->configureSize(255)
			,
			(new TextField('ADDRESS'))
				->configureNullable()
			,
			(new FloatField('LATITUDE'))
				->configureRequired(true)
			,
			(new FloatField('LONGITUDE'))
				->configureRequired(true)
			,
			(new IntegerField('PLAN_AT'))
				->configureNullable()
			,
		];
	}
}
