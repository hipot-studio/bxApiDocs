<?php

declare(strict_types=1);

namespace Bitrix\Intranet\UI\LeftMenu;

use Bitrix\Main\Web\Uri;

final class EntryLink
{
	public const PARAM = 'left_menu_entry_params';

	public static function build(string $link, array $itemParams): string
	{
		$entryParams = $itemParams[self::PARAM] ?? null;
		if ($link === '' || !is_array($entryParams) || $entryParams === [])
		{
			return $link;
		}

		return (new Uri($link))->addParams($entryParams)->getUri();
	}
}
