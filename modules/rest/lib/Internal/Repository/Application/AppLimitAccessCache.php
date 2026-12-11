<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Repository\Application;

use Bitrix\Rest\Internal\Entity\Application\AppLimitAccessData;

final class AppLimitAccessCache
{
	/** @var array<string, ?AppLimitAccessData> */
	private static array $rows = [];

	public static function has(string $field, int|string $value): bool
	{
		return array_key_exists($field . '=' . $value, self::$rows);
	}

	public static function get(string $field, int|string $value): ?AppLimitAccessData
	{
		return self::$rows[$field . '=' . $value] ?? null;
	}

	public static function set(string $field, int|string $value, ?AppLimitAccessData $data): void
	{
		self::$rows[$field . '=' . $value] = $data;
	}

	public static function onTableCacheClean(): void
	{
		self::$rows = [];
	}
}
