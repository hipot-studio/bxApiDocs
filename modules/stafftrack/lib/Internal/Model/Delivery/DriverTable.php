<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Driver_Query query()
 * @method static EO_Driver_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Driver_Result getById($id)
 * @method static EO_Driver_Result getList(array $parameters = [])
 * @method static EO_Driver_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Driver_Collection wakeUpCollection($rows)
 */
class DriverTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_driver';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('USER_ID'))
				->configureRequired(true)
			,
			(new StringField('COLOR'))
				->configureRequired(true)
				->configureSize(16)
			,
		];
	}
}
