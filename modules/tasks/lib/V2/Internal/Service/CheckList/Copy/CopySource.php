<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Copy;

use Bitrix\Tasks\V2\Internal\Entity;

class CopySource
{
	public function __construct(
		public readonly Entity\CheckList\Type $type,
		public readonly int $entityId,
		public readonly int $checkListId,
	)
	{

	}
}
