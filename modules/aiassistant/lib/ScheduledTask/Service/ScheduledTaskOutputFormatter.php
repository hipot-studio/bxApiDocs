<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Service;

use Bitrix\Main\Type\DateTime;

/**
 * Stored task values in the form they leave the portal: to the AI service and to REST clients.
 */
final class ScheduledTaskOutputFormatter
{
	/**
	 * Json::decode() is associative and would turn a stored {} into [].
	 */
	public static function decodeState(mixed $raw): ?\stdClass
	{
		if (!is_string($raw) || $raw === '')
		{
			return null;
		}

		try
		{
			$state = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
		}
		catch (\Throwable)
		{
			return null;
		}

		return $state instanceof \stdClass ? $state : null;
	}

	public static function formatUtc(mixed $value): ?string
	{
		return $value instanceof DateTime
			? gmdate('Y-m-d\TH:i:s\Z', $value->getTimestamp())
			: null;
	}
}
