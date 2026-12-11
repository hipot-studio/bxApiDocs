<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Copy;

class CopyPreparation
{
	/**
	 * @param string[] $clones
	 */
	public function __construct(
		public readonly array $items,
		public readonly array $clones,
	)
	{

	}
}
