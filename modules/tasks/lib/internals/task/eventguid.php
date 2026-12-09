<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Internals\Task;

final class EventGuid
{
	public const MAX_LENGTH = 128;

	public static function normalize(?string $eventGuid): string
	{
		$eventGuid = trim((string)$eventGuid);
		if (
			$eventGuid === ''
			|| strlen($eventGuid) > self::MAX_LENGTH
			|| preg_match('/^[A-Za-z0-9._:-]+$/D', $eventGuid) !== 1
		)
		{
			return '';
		}

		return $eventGuid;
	}

	public static function normalizeOrGenerate(?string $eventGuid): string
	{
		$eventGuid = self::normalize($eventGuid);

		return $eventGuid !== '' ? $eventGuid : sha1(uniqid('AUTOGUID', true));
	}
}
