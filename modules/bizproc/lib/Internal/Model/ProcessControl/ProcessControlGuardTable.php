<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\ProcessControl;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * The marker against loops of a stored run: a run of a process control handler or of a run it started, at any
 * depth. A row lives as long as the instance of its run; a run without the marker has no row.
 *
 * Fields:
 * <ul>
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> ORIGIN_WORKFLOW_ID string(32) mandatory - the handler at the start of the chain, its own id for a handler
 * <li> CREATED_AT datetime optional default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ProcessControlGuard_Query query()
 * @method static EO_ProcessControlGuard_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ProcessControlGuard_Result getById($id)
 * @method static EO_ProcessControlGuard_Result getList(array $parameters = [])
 * @method static EO_ProcessControlGuard_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlGuard createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlGuard_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlGuard wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlGuard_Collection wakeUpCollection($rows)
 */
class ProcessControlGuardTable extends DataManager
{
	use AddInsertIgnoreTrait;

	public static function getTableName(): string
	{
		return 'b_bp_process_control_guard';
	}

	public static function getMap(): array
	{
		return [
			(new StringField('WORKFLOW_ID'))
				->configurePrimary()
				->addValidator(new LengthValidator(1, 32)),
			(new StringField('ORIGIN_WORKFLOW_ID'))
				->configureRequired()
				->addValidator(new LengthValidator(1, 32)),
			(new DatetimeField('CREATED_AT'))
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
