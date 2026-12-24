<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Internal\Entity\FullReport;

final class FullReportTaskUrl
{
	private const SAFE_SCHEMES = ['http', 'https'];

	public static function normalize(mixed $url): string
	{
		if (!is_string($url))
		{
			return '';
		}

		return self::isSafe($url) ? $url : '';
	}

	public static function normalizeTasks(array $tasks): array
	{
		foreach ($tasks as $index => $task)
		{
			if (is_array($task) && array_key_exists('URL', $task))
			{
				$tasks[$index]['URL'] = self::normalize($task['URL']);
			}
		}

		return $tasks;
	}

	private static function isSafe(string $url): bool
	{
		$compactUrl = preg_replace('/[\x00-\x20\x7F]+/', '', $url) ?? '';

		if (preg_match('~^[/\\\\]{2}~', $compactUrl))
		{
			return false;
		}

		if (!preg_match('~^([^/?#]*):~', $compactUrl, $matches))
		{
			return true;
		}

		return in_array(mb_strtolower($matches[1]), self::SAFE_SCHEMES, true);
	}
}
