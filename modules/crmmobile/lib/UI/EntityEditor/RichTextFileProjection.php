<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\UI\EntityEditor;

use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser;

final class RichTextFileProjection
{
	public static function hasDiskFiles(mixed $value): bool
	{
		if (!class_exists(DiskValueParser::class))
		{
			return false;
		}

		if (is_string($value))
		{
			return DiskValueParser::parseCached($value)->nodes !== [];
		}
		if (is_array($value))
		{
			foreach ($value as $entry)
			{
				if (self::hasDiskFiles($entry))
				{
					return true;
				}
			}
		}

		return false;
	}
}
