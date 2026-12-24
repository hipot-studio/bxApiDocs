<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * The start base, the return and the distance of a driver fixed when the run is issued. START_AT and END_AT are
 * seconds from midnight in TIME_ZONE, SOURCE is R for the roads or S for the straight line.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RouteFix_Query query()
 * @method static EO_RouteFix_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RouteFix_Result getById($id)
 * @method static EO_RouteFix_Result getList(array $parameters = [])
 * @method static EO_RouteFix_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_RouteFix_Collection wakeUpCollection($rows)
 */
class RouteFixTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_route_fix';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new StringField('PROFILE'))
				->configureSize(4)
				->configureDefaultValue('car')
			,
			(new IntegerField('DAY_TO'))
				->configureNullable()
			,
			(new StringField('TIME_ZONE'))
				->configureSize(64)
				->configureNullable()
			,
			(new IntegerField('RUN_ID'))
				->configureRequired(true)
			,
			(new IntegerField('DRIVER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('BASE_ID'))
				->configureNullable()
			,
			(new IntegerField('START_AT'))
				->configureNullable()
			,
			(new IntegerField('END_AT'))
				->configureRequired(true)
			,
			(new IntegerField('DISTANCE_M'))
				->configureNullable()
			,
			(new IntegerField('TRAVEL_SEC'))
				->configureRequired(true)
			,
			(new StringField('SOURCE'))
				->configureRequired(true)
				->configureSize(1)
			,
			(new IntegerField('ISSUE_ID'))
				->configureRequired(true)
			,
		];
	}
}
