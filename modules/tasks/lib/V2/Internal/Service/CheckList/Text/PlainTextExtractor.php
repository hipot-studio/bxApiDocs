<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Text;

/**
 * Reads the text a checklist item shows out of the BBCode the item is stored as.
 *
 * The server counterpart of the client side CheckListBbCode.toPlainText, and it owes that method case for case:
 * only the tags of the checklist itself are dropped, a link leaves its visible text behind and takes its address
 * away, and everything the checklist shows as text — a stray bracket, an unknown tag, HTML — stays text here too.
 * Nothing is escaped, so the result belongs where markup is not interpreted at all.
 */
class PlainTextExtractor
{
	private const FORMATTING_TAG_PATTERN = '#\[(/?)(b|i|u|s|url)(?:=[^\]]*)?]#i';

	public function extract(string $text): string
	{
		if ($this->hasMalformedFormattingTags($text))
		{
			return $this->lowerCaseFormattingTags($text);
		}

		return (string)preg_replace(self::FORMATTING_TAG_PATTERN, '', $text);
	}

	/**
	 * Markup that does not nest is shown by the checklist as plain text, so nothing of it may be dropped as a tag.
	 */
	private function hasMalformedFormattingTags(string $text): bool
	{
		if (!preg_match_all(self::FORMATTING_TAG_PATTERN, $text, $matches, PREG_SET_ORDER))
		{
			return false;
		}

		$openedTags = [];
		foreach ($matches as [, $closing, $name])
		{
			$name = strtolower($name);

			if ($closing === '')
			{
				$openedTags[] = $name;

				continue;
			}

			if (array_pop($openedTags) !== $name)
			{
				return true;
			}
		}

		return $openedTags !== [];
	}

	private function lowerCaseFormattingTags(string $text): string
	{
		return (string)preg_replace_callback(
			self::FORMATTING_TAG_PATTERN,
			static function (array $match): string {
				[$tag, $closing, $name] = $match;
				$tail = substr($tag, 1 + strlen($closing) + strlen($name));

				return '[' . $closing . strtolower($name) . $tail;
			},
			$text,
		);
	}
}
