<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Class CheckListTaskLinkTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_CheckListTaskLink_Query query()
 * @method static EO_CheckListTaskLink_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_CheckListTaskLink_Result getById($id)
 * @method static EO_CheckListTaskLink_Result getList(array $parameters = [])
 * @method static EO_CheckListTaskLink_Entity getEntity()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_CheckListTaskLink createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_CheckListTaskLink_Collection createCollection()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_CheckListTaskLink wakeUpObject($row)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_CheckListTaskLink_Collection wakeUpCollection($rows)
 */
class CheckListTaskLinkTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_tasks_checklist_task_link';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new IntegerField('ITEM_ID'))->configureRequired(),
			(new IntegerField('TASK_ID'))->configureRequired(),
			(new IntegerField('SOURCE_TASK_ID'))->configureRequired(),
			(new IntegerField('CREATED_BY'))->configureRequired(),
			(new DatetimeField('CREATED_AT'))->configureRequired(),
		];
	}
}
