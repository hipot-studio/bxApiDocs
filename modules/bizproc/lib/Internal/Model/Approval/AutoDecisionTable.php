<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * The decision the approval automation took for a performer of a task. A row exists only for a decision of
 * the automation; the status of the performer itself stays in b_bp_task_user.
 *
 * Fields:
 * <ul>
 * <li> TASK_ID int mandatory
 * <li> USER_ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> STATUS int mandatory - CBPTaskUserStatus::Yes or CBPTaskUserStatus::No
 * <li> CREATED datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_AutoDecision_Query query()
 * @method static EO_AutoDecision_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_AutoDecision_Result getById($id)
 * @method static EO_AutoDecision_Result getList(array $parameters = [])
 * @method static EO_AutoDecision_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_AutoDecision createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_AutoDecision_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_AutoDecision wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_AutoDecision_Collection wakeUpCollection($rows)
 */
class AutoDecisionTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_approval_auto_decision';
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
			(new IntegerField('STATUS'))
				->configureRequired(),
			(new DatetimeField('CREATED'))
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
