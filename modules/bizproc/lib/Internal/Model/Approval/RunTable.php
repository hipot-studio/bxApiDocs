<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * The state of the review of an approval task by the automation, per task and performer: queued while the task
 * waits for the automation, then the outcome of a review that gave no decision. An automatic decision has no row:
 * its mark lives in b_bp_approval_auto_decision.
 *
 * Fields:
 * <ul>
 * <li> TASK_ID int mandatory
 * <li> USER_ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> STATUS string(16) mandatory - QUEUED, NO_MATCH, MANUAL or LEFT
 * <li> MODIFIED datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Run_Query query()
 * @method static EO_Run_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Run_Result getById($id)
 * @method static EO_Run_Result getList(array $parameters = [])
 * @method static EO_Run_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Run createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Run_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Run wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_Run_Collection wakeUpCollection($rows)
 */
class RunTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use AddMergeTrait;
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_run';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TASK_ID'))
				->configurePrimary(),
			(new IntegerField('USER_ID'))
				->configurePrimary(),
			(new StringField('WORKFLOW_ID'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 32)),
			(new StringField('STATUS'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 16)),
			(new DatetimeField('MODIFIED'))
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
