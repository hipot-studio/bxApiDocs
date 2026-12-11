<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\UI\Format\BBCode\Converter;

final class SearchProjection
{
	public static function fromValue(string $value): string
	{
		$parsed = DiskValueParser::parseCached($value);
		if ($parsed->nodes !== [])
		{
			$withoutFiles = '';
			$offset = 0;
			foreach ($parsed->nodes as $node)
			{
				$withoutFiles .= substr($value, $offset, $node->offset - $offset) . ' ';
				$offset = $node->offset + $node->length;
			}
			$value = $withoutFiles . substr($value, $offset);
		}

		return Converter::toPlainText($value);
	}
}
