<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

final class PreliminaryTitleResultRegistry
{
	private static array $titles = [];

	public static function remember(int $chatId, string $title): void
	{
		self::$titles[$chatId] = $title;
	}

	public static function take(int $chatId): ?string
	{
		$title = self::$titles[$chatId] ?? null;
		unset(self::$titles[$chatId]);

		return $title;
	}
}
