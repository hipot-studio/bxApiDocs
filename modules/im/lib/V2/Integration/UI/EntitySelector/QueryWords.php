<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

class QueryWords
{
	public static function fromQuery(string $query): array
	{
		$cleared = str_replace(
			['(', ')', '[', ']', '{', '}', '<', '>', '-', '#', '№', '"', "'"],
			' ',
			$query,
		);
		// PCRE \s with /u matches U+0085 and skips U+FEFF. JS \s does the opposite.
		$collapsed = preg_replace('/\s{2,}/u', ' ', $cleared);
		if ($collapsed === null)
		{
			return [];
		}

		return array_values(array_filter(
			explode(' ', $collapsed),
			static fn(string $word): bool => $word !== '',
		));
	}
}
