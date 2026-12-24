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
 * The geometry of the road between two places of a date, as an encoded polyline.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Leg_Query query()
 * @method static EO_Leg_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Leg_Result getById($id)
 * @method static EO_Leg_Result getList(array $parameters = [])
 * @method static EO_Leg_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Leg_Collection wakeUpCollection($rows)
 */
class LegTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_leg';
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
			(new DateField('RUN_DATE'))
				->configureRequired(true)
			,
			(new StringField('FROM_KEY'))
				->configureRequired(true)
				->configureSize(32)
			,
			(new StringField('TO_KEY'))
				->configureRequired(true)
				->configureSize(32)
			,
			(new TextField('POLYLINE'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
		];
	}
}
