<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Reminder\Recurrence;

final class OccurrenceId
{
	private const DOMAIN = 'tasks-reminder-occurrence';

	public static function generate(int $reminderId, int $originalTs): string
	{
		$hash = hash('sha256', self::DOMAIN . "\0" . $reminderId . "\0" . $originalTs, true);

		return rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');
	}

	public static function matches(string $occurrenceId, int $reminderId, int $originalTs): bool
	{
		return hash_equals(self::generate($reminderId, $originalTs), $occurrenceId);
	}
}
