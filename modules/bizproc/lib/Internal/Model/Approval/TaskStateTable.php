<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Bizproc\Workflow\Template\DeleteByFilterAndCountTrait;
use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * The state of a run of the approval rules interrupted on an AI condition.
 *
 * The row is keyed by the task and not by its performer: the budget of the calls to the model belongs to
 * the task and is shared by every performer of it. It appears on the first question asked and not on
 * every task of the queue, so a run that meets no AI condition costs no row at all.
 *
 * PERFORMERS holds the performers the run has not passed yet, the first of them being PENDING_USER_ID;
 * ANSWERS holds the verdicts by the fingerprint of the question they answer, and an answer carrying no
 * verdict is stored as a null of its own - a dropped key would read as a question never asked and the
 * next stage would ask it again. The position in the chain of the rules is deliberately absent: a
 * resumed run walks the chain anew, because a pointer into it would not survive an edit of the set.
 *
 * Fields:
 * <ul>
 * <li> TASK_ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> PERFORMERS array optional
 * <li> PENDING_USER_ID int mandatory
 * <li> ANSWERS array optional
 * <li> AI_CALLS int optional default 0
 * <li> EXPECTED_HASH string(64) optional - the hash of the job of the queue of the module ai
 * <li> PENDING_FINGERPRINT string(64) optional - the print of the question that hash was sent with
 * <li> WAIT_UNTIL datetime optional - the deadline of the watchdog of the interrupted run
 * <li> MODIFIED datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TaskState_Query query()
 * @method static EO_TaskState_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TaskState_Result getById($id)
 * @method static EO_TaskState_Result getList(array $parameters = [])
 * @method static EO_TaskState_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskState createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskState_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskState wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskState_Collection wakeUpCollection($rows)
 */
class TaskStateTable extends DataManager
{
	use ORM\Data\Internal\DeleteByFilterTrait;
	// the right to continue a run is taken by a write that matched its guard, never by a read before it
	use UpdateByFilterTrait;
	// a release counts the rows it took, so a release that had nothing to take is told apart
	use DeleteByFilterAndCountTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_task_state';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TASK_ID'))
				->configurePrimary(),
			(new StringField('WORKFLOW_ID'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 32)),
			(new ArrayField('PERFORMERS'))
				->configureSerializationJson()
				->configureNullable(),
			(new IntegerField('PENDING_USER_ID'))
				->configureRequired(),
			(new ArrayField('ANSWERS'))
				->configureSerializationJson()
				->configureNullable(),
			(new IntegerField('AI_CALLS'))
				->configureDefaultValue(0),
			(new StringField('EXPECTED_HASH'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 64)),
			// the callback of the queue of the module ai arrives with a hash and nothing else, so the
			// row has to say itself which question that hash was sent with: an answer belongs to the
			// question and not to the job that carried it
			(new StringField('PENDING_FINGERPRINT'))
				->configureNullable()
				->addValidator(new LengthValidator(null, 64)),
			(new DatetimeField('WAIT_UNTIL'))
				->configureNullable(),
			(new DatetimeField('MODIFIED'))
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
