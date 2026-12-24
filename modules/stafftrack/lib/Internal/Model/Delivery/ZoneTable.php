<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

/**
 * A delivery zone: its contours as JSON and the box of all of them, which a point is checked against
 * before the contours themselves.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Zone_Query query()
 * @method static EO_Zone_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Zone_Result getById($id)
 * @method static EO_Zone_Result getList(array $parameters = [])
 * @method static EO_Zone_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Zone_Collection wakeUpCollection($rows)
 */
class ZoneTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_zone';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new StringField('TITLE'))
				->configureRequired(true)
				->configureSize(255)
			,
			(new StringField('COLOR'))
				->configureRequired(true)
				->configureSize(16)
			,
			// JSON of the contours: [[[lat, lon], ...], ...].
			(new TextField('PARTS'))
				->configureRequired(true)
			,
			(new FloatField('MIN_LAT'))
				->configureRequired(true)
			,
			(new FloatField('MAX_LAT'))
				->configureRequired(true)
			,
			(new FloatField('MIN_LON'))
				->configureRequired(true)
			,
			(new FloatField('MAX_LON'))
				->configureRequired(true)
			,
			(new IntegerField('CREATED_BY'))
				->configureRequired(true)
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
			(new DatetimeField('DATE_UPDATE'))
				->configureNullable()
			,
			// The base the drivers of the zone start from.
			(new IntegerField('BASE_ID'))
				->configureNullable()
			,
		];
	}
}
