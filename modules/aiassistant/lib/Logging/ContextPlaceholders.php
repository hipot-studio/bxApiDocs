<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Logging;

/**
 * The log formatter writes only the context keys named as placeholders in the message.
 * Every value of the context passed here ends up in the log line.
 */
final class ContextPlaceholders
{
	public static function append(string $message, array $context): string
	{
		$placeholders = [];
		foreach (array_keys($context) as $key)
		{
			$placeholders[] = $key . '={' . $key . '}';
		}

		return $placeholders === [] ? $message : $message . ' ' . implode(' ', $placeholders);
	}
}
