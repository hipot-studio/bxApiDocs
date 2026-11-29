<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Item\Collection;

/**
 * @extends Collection<HandOutItem>
 */
final class HandOutItemCollection extends Collection
{
	protected function getItemClassName(): string
	{
		return HandOutItem::class;
	}
}
