<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class ExecutorCorrectionTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExecutorCorrection_Query query()
 * @method static EO_ExecutorCorrection_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExecutorCorrection_Result getById($id)
 * @method static EO_ExecutorCorrection_Result getList(array $parameters = [])
 * @method static EO_ExecutorCorrection_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorCorrection_Collection wakeUpCollection($rows)
 */
final class ExecutorCorrectionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_exec_correction';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary(true)
				->configureAutocomplete(true)
			,
			(new IntegerField('ACTOR_ID'))
				->configureRequired(true)
			,
			(new StringField('REQUEST_ID'))
				->configureSize(64)
				->configureRequired(true)
			,
			(new StringField('REQUEST_HASH'))
				->configureSize(64)
				->configureRequired(true)
			,
			(new IntegerField('VISIT_ID'))
				->configureRequired(true)
			,
			(new StringField('PREVIOUS_STATUS'))
				->configureSize(16)
				->configureRequired(true)
			,
			(new StringField('PREVIOUS_REASON'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('PREVIOUS_REASON_TEXT'))
				->configureSize(255)
				->configureNullable()
			,
			(new IntegerField('EXECUTOR_REVISION'))
				->configureRequired(true)
			,
			(new DatetimeField('CORRECTED_AT'))
				->configureRequired(true)
			,
		];
	}
}
