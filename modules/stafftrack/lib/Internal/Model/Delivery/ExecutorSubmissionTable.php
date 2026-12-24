<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Model\Delivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DateField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class ExecutorSubmissionTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExecutorSubmission_Query query()
 * @method static EO_ExecutorSubmission_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExecutorSubmission_Result getById($id)
 * @method static EO_ExecutorSubmission_Result getList(array $parameters = [])
 * @method static EO_ExecutorSubmission_Entity getEntity()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission createObject($setDefaultValues = true)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection createCollection()
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission wakeUpObject($row)
 * @method static \Bitrix\StaffTrack\Internal\Model\Delivery\EO_ExecutorSubmission_Collection wakeUpCollection($rows)
 */
final class ExecutorSubmissionTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_stafftrack_delivery_exec_submission';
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
			(new IntegerField('RUN_ID'))
				->configureRequired(true)
			,
			(new IntegerField('STOP_ID'))
				->configureRequired(true)
			,
			(new DateField('PLAN_DATE'))
				->configureRequired(true)
			,
			(new IntegerField('CHECK_IN_ID'))
				->configureRequired(true)
			,
			(new DatetimeField('SUBMITTED_AT'))
				->configureRequired(true)
			,
			(new StringField('INITIAL_STATUS'))
				->configureSize(16)
				->configureRequired(true)
			,
			(new StringField('EXECUTOR_STATUS'))
				->configureSize(16)
				->configureRequired(true)
			,
			(new StringField('EXECUTOR_REASON'))
				->configureSize(255)
				->configureNullable()
			,
			(new StringField('EXECUTOR_REASON_TEXT'))
				->configureSize(255)
				->configureNullable()
			,
			(new IntegerField('EXECUTOR_REVISION'))
				->configureRequired(true)
				->configureDefaultValue(1)
			,
		];
	}
}
