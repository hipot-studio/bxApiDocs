<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add;

use Bitrix\Tasks\V2\Internal\Entity;

/**
 * What the step that writes the link needs once the task exists. The link itself carries the item and the
 * facts the server decided — the source task and the author — never the ones the client sent.
 */
class CheckListLinkContext
{
	public function __construct(
		public readonly Entity\CheckList\TaskLink $link,
		public readonly int $checkListRootId,
		public readonly string $itemTitle,
	)
	{
	}
}
