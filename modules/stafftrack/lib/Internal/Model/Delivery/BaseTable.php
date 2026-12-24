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
 * A base: an office or warehouse the drivers of its zones start from. MODE is N (the plan ignores the base),
 * S (drivers start from it) or F (they start from it and finish at it).
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Base_Query query()
 * @method static EO_Base_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Base_Result getById($id)
 * @method static EO_Base_Result getList(array $parameters = [])
 * @method static EO_Base_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Base_Collection wakeUpCollection($rows)
 */
class BaseTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_base';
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
			(new TextField('ADDRESS'))
				->configureNullable()
			,
			(new FloatField('LATITUDE'))
				->configureRequired(true)
			,
			(new FloatField('LONGITUDE'))
				->configureRequired(true)
			,
			(new StringField('MODE'))
				->configureRequired(true)
				->configureSize(1)
				->configureDefaultValue('S')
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
		];
	}
}
