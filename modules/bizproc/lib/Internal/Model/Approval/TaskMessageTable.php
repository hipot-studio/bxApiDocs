<?php

declare(strict_types = 1);

namespace Bitrix\Bizproc\Internal\Model\Approval;

use Bitrix\Main\Messenger\Internals\Storage\Db\Model\MessengerMessageTable;

/**
 * Storage of the queue of approval tasks awaiting the automation. A table of its own and not the common
 * one of the platform, the way the start and the resume of a process already do it: the tasks of the
 * portal arrive in bursts, and a queue that shares its rows with everything else makes every read of it
 * pay for the neighbours.
 *
 * Class TaskMessageTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TaskMessage_Query query()
 * @method static EO_TaskMessage_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TaskMessage_Result getById($id)
 * @method static EO_TaskMessage_Result getList(array $parameters = [])
 * @method static EO_TaskMessage_Entity getEntity()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskMessage createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskMessage_Collection createCollection()
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskMessage wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Internal\Model\Approval\EO_TaskMessage_Collection wakeUpCollection($rows)
 */
class TaskMessageTable extends MessengerMessageTable
{
	use \Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;

	#[\Override]
	public static function getTableName(): string
	{
		return 'b_bp_messenger_approval_task_message';
	}
}
