<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * The runs of a logistician on a date: one row per date and author, held by the unique key on the pair.
 * STATUS is draft or issued.
 *
 * No object class and no collection: the storage reads and writes flat arrays.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Run_Query query()
 * @method static EO_Run_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Run_Result getById($id)
 * @method static EO_Run_Result getList(array $parameters = [])
 * @method static EO_Run_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Run_Collection wakeUpCollection($rows)
 */
class RunTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_run';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new DateField('RUN_DATE'))
				->configureRequired(true)
			,
			(new IntegerField('AUTHOR_ID'))
				->configureRequired(true)
			,
			(new StringField('STATUS'))
				->configureRequired(true)
				->configureSize(16)
				->configureDefaultValue('draft')
			,
			(new DatetimeField('DATE_CREATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
		];
	}
}
