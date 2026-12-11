<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

/** Carries the CRM operation actor into the ORM user field callbacks of the same save. */
final class SaveActor
{
	private static array $stack = [];

	public static function run(int $userId, callable $save): mixed
	{
		self::$stack[] = $userId;
		try
		{
			return $save();
		}
		finally
		{
			array_pop(self::$stack);
		}
	}

	public static function current(): int
	{
		return (int)(end(self::$stack) ?: 0);
	}
}
