<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Model\TestRun;

use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\TextField;

/**
 * Class TestRunSavedTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TestRunSaved_Query query()
 * @method static EO_TestRunSaved_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TestRunSaved_Result getById($id)
 * @method static EO_TestRunSaved_Result getList(array $parameters = [])
 * @method static EO_TestRunSaved_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\TestRun\EO_TestRunSaved createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\TestRun\EO_TestRunSaved_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\TestRun\EO_TestRunSaved wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\TestRun\EO_TestRunSaved_Collection wakeUpCollection($rows)
 */
final class TestRunSavedTable extends DataManager
{
	use DeleteByFilterTrait;
	use AddMergeTrait;
	use AddInsertIgnoreTrait;
	use UpdateByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_bp_test_run_saved';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('TEMPLATE_ID'))
				->configurePrimary()
			,
			(new IntegerField('USER_ID'))
				->configurePrimary()
			,
			new TextField('DATA'),
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
			,
			(new TextField('NODE_SETTINGS'))
				->configureNullable()
			,
		];
	}
}
