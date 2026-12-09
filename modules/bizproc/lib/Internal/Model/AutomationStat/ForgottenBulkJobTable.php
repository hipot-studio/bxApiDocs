<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\AutomationStat;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Class ForgottenBulkJobTable
 *
 * A bulk action an administrator started over the selected forgotten workflows of one template: one row
 * per job. ITEMS holds the outcome of every workflow of the job as JSON, {workflowId: pending|processed|failed},
 * and is rewritten right after each workflow is handled, so a repeated step sees what was already done.
 * The rows are short-lived and are dropped by MODIFIED in any status.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ForgottenBulkJob_Query query()
 * @method static EO_ForgottenBulkJob_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ForgottenBulkJob_Result getById($id)
 * @method static EO_ForgottenBulkJob_Result getList(array $parameters = [])
 * @method static EO_ForgottenBulkJob_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_ForgottenBulkJob createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_ForgottenBulkJob_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_ForgottenBulkJob wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\AutomationStat\EO_ForgottenBulkJob_Collection wakeUpCollection($rows)
 */
final class ForgottenBulkJobTable extends DataManager
{
	use DeleteByFilterTrait;

	public const OPERATION_STOP = 'stop';
	public const OPERATION_DELEGATE = 'delegate';

	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';

	public const ITEM_PENDING = 'pending';
	public const ITEM_PROCESSED = 'processed';
	public const ITEM_FAILED = 'failed';

	public static function getTableName(): string
	{
		return 'b_bp_forgotten_bulk_job';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureRequired()
			,
			(new StringField('OPERATION'))
				->configureRequired()
				->configureSize(16)
			,
			(new IntegerField('TO_USER_ID'))
				->configureNullable()
			,
			(new ArrayField('ITEMS'))
				->configureSerializationJson()
				->configureRequired()
			,
			(new StringField('STATUS'))
				->configureRequired()
				->configureSize(16)
			,
			(new DatetimeField('CREATED'))
				->configureRequired()
			,
			(new DatetimeField('MODIFIED'))
				->configureRequired()
			,
		];
	}
}
