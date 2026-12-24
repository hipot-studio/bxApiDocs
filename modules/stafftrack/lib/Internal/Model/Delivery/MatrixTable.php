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
 * The travel matrix of a date. PLACES is JSON [{key, lat, lon, snap}], SECONDS and METERS are JSON of the
 * values between the places.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Matrix_Query query()
 * @method static EO_Matrix_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Matrix_Result getById($id)
 * @method static EO_Matrix_Result getList(array $parameters = [])
 * @method static EO_Matrix_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_Matrix_Collection wakeUpCollection($rows)
 */
class MatrixTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_matrix';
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
			(new TextField('PLACES'))
				->configureRequired(true)
			,
			(new TextField('SECONDS'))
				->configureRequired(true)
			,
			(new TextField('METERS'))
				->configureRequired(true)
			,
			(new StringField('STATUS'))
				->configureRequired(true)
				->configureSize(16)
			,
			(new DatetimeField('RETRY_UNTIL'))
				->configureNullable()
			,
			(new DatetimeField('DATE_UPDATE'))
				->configureRequired(true)
				->configureDefaultValue(static fn() => new DateTime())
			,
		];
	}
}
