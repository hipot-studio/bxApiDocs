<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateBlock;

final class TemplateBlockNames
{
	public const MAX_LENGTH = 100;

	public static function derive(string $usage, string $inner): string
	{
		return $usage . '_' . $inner;
	}

	/**
	 * @param list<string> $usageNames
	 * @return array{usage: string, inner: string}|null
	 */
	public static function locate(string $name, array $usageNames): ?array
	{
		$found = null;
		foreach ($usageNames as $usage)
		{
			$prefix = $usage . '_';
			if (
				str_starts_with($name, $prefix)
				&& strlen($name) > strlen($prefix)
				&& ($found === null || strlen($usage) > strlen($found['usage']))
			)
			{
				$found = [
					'usage' => $usage,
					'inner' => substr($name, strlen($prefix)),
				];
			}
		}

		return $found;
	}

	public static function fits(string $name): bool
	{
		return strlen($name) <= self::MAX_LENGTH;
	}
}
