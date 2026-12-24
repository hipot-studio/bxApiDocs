<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Sheet_Query query()
 * @method static EO_Sheet_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Sheet_Result getById($id)
 * @method static EO_Sheet_Result getList(array $parameters = [])
 * @method static EO_Sheet_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Sheet_Collection wakeUpCollection($rows)
 */
class SheetTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_sheet';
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
			(new IntegerField('PRINTED_BY'))
				->configureRequired(true)
			,
			(new DatetimeField('PRINTED_AT'))
				->configureRequired(true)
			,
			(new DatetimeField('LEFT_AT'))
			,
		];
	}
}
