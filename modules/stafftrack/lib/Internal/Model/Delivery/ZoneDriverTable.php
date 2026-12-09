<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * A driver of a delivery zone. SORT is the order the drivers were added in, which is also the queue a tie
 * between them goes by; the unique key on the pair holds one row per driver of a zone.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ZoneDriver_Query query()
 * @method static EO_ZoneDriver_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ZoneDriver_Result getById($id)
 * @method static EO_ZoneDriver_Result getList(array $parameters = [])
 * @method static EO_ZoneDriver_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ZoneDriver_Collection wakeUpCollection($rows)
 */
class ZoneDriverTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_zone_driver';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('ZONE_ID'))
				->configureRequired(true)
			,
			(new IntegerField('USER_ID'))
				->configureRequired(true)
			,
			(new IntegerField('SORT'))
				->configureRequired(true)
			,
		];
	}
}
