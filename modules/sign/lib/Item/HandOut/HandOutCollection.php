<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Item\Collection;

/**
 * @extends Collection<HandOut>
 */
final class HandOutCollection extends Collection
{
	protected function getItemClassName(): string
	{
		return HandOut::class;
	}
}
