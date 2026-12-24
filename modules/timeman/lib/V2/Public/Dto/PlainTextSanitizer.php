<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto;

/**
 * Removes the HTML tags a plain text of timeman.V2 may still hold: that plain text decodes the entities after it
 * removes the tags, so a tag the entities spell comes out of the cleaning whole.
 */
final class PlainTextSanitizer
{
	// A tag, a closing tag, a comment or a declaration as the HTML parser opens it; a "<" before anything else is text
	private const TAG_PATTERN = '#<[a-z/!?][^>]*(?:>|\z)#i';

	public static function removeTags(string $plainText): string
	{
		if (preg_match(self::TAG_PATTERN, $plainText) !== 1)
		{
			return $plainText;
		}

		$lines = array_map(
			static fn (string $line): string => trim((string)preg_replace('/\s+/u', ' ', $line)),
			explode("\n", (string)preg_replace(self::TAG_PATTERN, ' ', $plainText)),
		);

		return implode("\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
	}
}
