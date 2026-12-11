<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Members of the tasks that lie in the recycle bin, one row per recycle bin record and user.
 *
 * Class RecyclebinMemberTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RecyclebinMember_Query query()
 * @method static EO_RecyclebinMember_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RecyclebinMember_Result getById($id)
 * @method static EO_RecyclebinMember_Result getList(array $parameters = [])
 * @method static EO_RecyclebinMember_Entity getEntity()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMember createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMember_Collection createCollection()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMember wakeUpObject($row)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMember_Collection wakeUpCollection($rows)
 */
class RecyclebinMemberTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_tasks_recyclebin_member';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('RECYCLEBIN_ID'))
				->configurePrimary(),

			(new IntegerField('USER_ID'))
				->configurePrimary(),

			(new IntegerField('TASK_ID'))
				->configureRequired(),
		];
	}
}
