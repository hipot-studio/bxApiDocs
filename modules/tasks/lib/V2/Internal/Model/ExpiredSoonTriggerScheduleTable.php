<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Model;

use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;

/**
 * Moments the TaskExpiredSoonTrigger nodes of the portal are still waiting for, one row per task and node.
 *
 * The row is derived data: the settings live in the trigger registry of bizproc and the deadline lives in the
 * task, so neither the trigger code, nor a copy of the rules, nor a snapshot of the deadline is kept here.
 * There is no execution status and no history of firings either - a row that has fired is deleted.
 *
 * Class ExpiredSoonTriggerScheduleTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExpiredSoonTriggerSchedule_Query query()
 * @method static EO_ExpiredSoonTriggerSchedule_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExpiredSoonTriggerSchedule_Result getById($id)
 * @method static EO_ExpiredSoonTriggerSchedule_Result getList(array $parameters = [])
 * @method static EO_ExpiredSoonTriggerSchedule_Entity getEntity()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_ExpiredSoonTriggerSchedule createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_ExpiredSoonTriggerSchedule_Collection createCollection()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_ExpiredSoonTriggerSchedule wakeUpObject($row)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_ExpiredSoonTriggerSchedule_Collection wakeUpCollection($rows)
 */
class ExpiredSoonTriggerScheduleTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddInsertIgnoreTrait;

	/** The registry of bizproc allows a node name of this length, and the schedule addresses the node by it. */
	public const TRIGGER_NAME_MAX_LENGTH = 128;

	public static function getTableName(): string
	{
		return 'b_tasks_expired_soon_trigger_schedule';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new IntegerField('TASK_ID'))
				->configureRequired(),

			(new IntegerField('TEMPLATE_ID'))
				->configureRequired(),

			(new StringField('TRIGGER_NAME'))
				->configureRequired()
				->addValidator(new LengthValidator(1, self::TRIGGER_NAME_MAX_LENGTH)),

			(new DatetimeField('FIRE_AT'))
				->configureRequired(),
		];
	}

	/**
	 * One task fires one node of one template once per configured period, so a repeated write of the same
	 * triple is the same waiting moment and not a second one.
	 */
	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(
			static::getEntity(),
			['TASK_ID', 'TEMPLATE_ID', 'TRIGGER_NAME'],
		);
	}
}
