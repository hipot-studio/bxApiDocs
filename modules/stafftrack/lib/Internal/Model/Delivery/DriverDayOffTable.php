<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\Type\DateTime;

/**
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_DriverDayOff_Query query()
 * @method static EO_DriverDayOff_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_DriverDayOff_Result getById($id)
 * @method static EO_DriverDayOff_Result getList(array $parameters = [])
 * @method static EO_DriverDayOff_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_DriverDayOff_Collection wakeUpCollection($rows)
 */
class DriverDayOffTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_driver_day_off';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new DateField('DELIVERY_DATE'))
				->configureRequired(true)
			,
			(new IntegerField('DRIVER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
		];
	}
}
