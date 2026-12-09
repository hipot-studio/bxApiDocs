<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\ProcessControl;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Type\DateTime;

/**
 * The mark of the event «создан запуск» already handed to the handlers: one row per run of a source. The receiver of
 * the queue writes it before the dispatch, so a message delivered again starts no handler twice. The rows are kept a
 * few days, longer than the queue may give a message back, and then removed by
 * {@see \Bitrix\Bizproc\Infrastructure\Agent\ProcessControlRunStartedDoneCleanupAgent}.
 *
 * Fields:
 * <ul>
 * <li> WORKFLOW_ID string(32) mandatory - the run of the source
 * <li> CREATED_AT datetime mandatory default current datetime
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ProcessControlRunStartedDone_Query query()
 * @method static EO_ProcessControlRunStartedDone_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ProcessControlRunStartedDone_Result getById($id)
 * @method static EO_ProcessControlRunStartedDone_Result getList(array $parameters = [])
 * @method static EO_ProcessControlRunStartedDone_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlRunStartedDone createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlRunStartedDone_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlRunStartedDone wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\ProcessControl\EO_ProcessControlRunStartedDone_Collection wakeUpCollection($rows)
 */
class ProcessControlRunStartedDoneTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_process_control_run_started_done';
	}

	public static function getMap(): array
	{
		return [
			(new StringField('WORKFLOW_ID'))
				->configurePrimary()
				->addValidator(new LengthValidator(1, 32)),
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValue(static fn() => new DateTime()),
		];
	}
}
