<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;

/**
 * Recycle bin records of the tasks whose members have failed to go to b_tasks_recyclebin_member: the index
 * stepper writes them again, and until then the lookup of the tasks of a user reads their payload.
 *
 * Class RecyclebinMemberPendingTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_RecyclebinMemberPending_Query query()
 * @method static EO_RecyclebinMemberPending_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_RecyclebinMemberPending_Result getById($id)
 * @method static EO_RecyclebinMemberPending_Result getList(array $parameters = [])
 * @method static EO_RecyclebinMemberPending_Entity getEntity()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMemberPending createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMemberPending_Collection createCollection()
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMemberPending wakeUpObject($row)
 * @method static \Bitrix\Tasks\V2\Internal\Model\EO_RecyclebinMemberPending_Collection wakeUpCollection($rows)
 */
class RecyclebinMemberPendingTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_tasks_recyclebin_member_pending';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('RECYCLEBIN_ID'))
				->configurePrimary(),
		];
	}
}
