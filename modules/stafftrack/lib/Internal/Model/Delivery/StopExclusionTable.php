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
 * @method static EO_StopExclusion_Query query()
 * @method static EO_StopExclusion_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_StopExclusion_Result getById($id)
 * @method static EO_StopExclusion_Result getList(array $parameters = [])
 * @method static EO_StopExclusion_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_StopExclusion_Collection wakeUpCollection($rows)
 */
class StopExclusionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_stop_exclusion';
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
			(new DateField('DELIVERY_DATE'))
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
