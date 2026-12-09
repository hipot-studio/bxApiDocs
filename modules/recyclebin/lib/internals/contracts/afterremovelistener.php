<?php

namespace Bitrix\Recyclebin\Internals\Contracts;

use Bitrix\Recyclebin\Internals\Entity;

/**
 * A handler of the recycle bin that keeps its own data about the records, such as an index, implements it
 * to drop that data once a record is removed for good. Unlike removeFromRecyclebin(), called before
 * the record is deleted, it is called only after the record is gone, so a record the recycle bin has failed
 * to delete keeps the data of the handler.
 */
interface AfterRemoveListener
{
	public static function onAfterRemoveFromRecyclebin(Entity $entity): void;
}
