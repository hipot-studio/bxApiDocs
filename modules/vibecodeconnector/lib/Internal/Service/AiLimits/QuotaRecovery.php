<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Type\DateTime;

final class QuotaRecovery
{
	/** @return array{?DateTime, ?string} */
	public static function fromPlatformData(array $data): array
	{
		$blockedUntil = self::parseDateTime($data['blockedUntil'] ?? null);
		return self::recovery(self::parseWindows($data['windows'] ?? null), $blockedUntil);
	}

	/** @param list<array{id: string, exhausted: bool, resetAt: ?DateTime}> $windows */
	private static function recovery(array $windows, ?DateTime $blockedUntil): array
	{
		$resetAt = null;
		$windowId = null;
		foreach ($windows as $window)
		{
			if (!$window['exhausted'] || $window['resetAt'] === null)
			{
				continue;
			}

			$order = $resetAt === null ? 1 : PlatformDate::compare($window['resetAt'], $resetAt);
			if ($order > 0 || ($order === 0 && strcmp($window['id'], $windowId) < 0))
			{
				$resetAt = $window['resetAt'];
				$windowId = $window['id'];
			}
		}
		if ($blockedUntil !== null && ($resetAt === null || PlatformDate::compare($blockedUntil, $resetAt) > 0))
		{
			$resetAt = $blockedUntil;
			$windowId = null;
		}

		return [$resetAt, $windowId];
	}

	/** @return list<array{id: string, exhausted: bool, resetAt: ?DateTime}> */
	private static function parseWindows(mixed $windows): array
	{
		if ($windows === null)
		{
			return [];
		}

		if (!is_array($windows))
		{
			throw new \UnexpectedValueException('windows');
		}

		$parsed = [];
		foreach ($windows as $window)
		{
			$id = is_array($window) ? ($window['id'] ?? null) : null;
			$status = $window['status'] ?? null;
			$isBlocking = $window['isBlocking'] ?? null;
			if (
				!is_string($id)
				|| $id === ''
				|| ($status !== null && !is_string($status))
				|| ($isBlocking !== null && !is_bool($isBlocking))
			)
			{
				throw new \UnexpectedValueException('window');
			}

			$percent = $window['usedPercent'] ?? null;
			$exhausted = $status === 'exhausted' || ($status === null
				&& (is_int($percent) || is_float($percent)) && is_finite((float)$percent) && $percent >= 100);
			$parsed[] = [
				'id' => $id,
				'exhausted' => $exhausted && $isBlocking !== false && ($window['notifyOnly'] ?? false) !== true,
				'resetAt' => self::parseDateTime($window['resetAt'] ?? null),
			];
		}

		return $parsed;
	}

	private static function parseDateTime(mixed $value): ?DateTime
	{
		if ($value === null)
		{
			return null;
		}

		if (!is_string($value))
		{
			throw new \UnexpectedValueException('date time');
		}

		// The wall also accepts platform offsets without the colon (e.g. +0300).
		$value = preg_replace('/([+-]\d{2})(\d{2})$/D', '$1:$2', $value);
		return PlatformDate::parse($value) ?? throw new \UnexpectedValueException('date time');
	}
}
