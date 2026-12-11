<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Main\Text\Emoji;
use Bitrix\UI\Format\BBCode\Whitelist;

/** Normalizes rich text while retaining only Disk nodes accepted by the save validator. */
final class DiskValueFormatter
{
	public function normalize(string $value): string
	{
		$parsed = DiskValueParser::parseCached($value);
		$replacements = [];
		$protected = '';
		$offset = 0;
		foreach ($parsed->nodes as $index => $node)
		{
			$marker = "\x1a" . bin2hex(random_bytes(16)) . '_' . $index . "\x1a";
			$protected .= substr($value, $offset, $node->offset - $offset) . $marker;
			$replacements[$marker] = substr($value, $node->offset, $node->length);
			$offset = $node->offset + $node->length;
		}
		$protected .= substr($value, $offset);

		return strtr(Emoji::encode(Whitelist::normalize($protected)), $replacements);
	}
}
