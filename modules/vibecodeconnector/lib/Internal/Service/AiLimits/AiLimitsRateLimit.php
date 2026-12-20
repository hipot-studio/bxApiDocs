<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

final class AiLimitsRateLimit
{
	public const DEFAULT_RETRY_AFTER_SECONDS = 60;

	public static function retryAfterSeconds(mixed $customData): int
	{
		$value = is_array($customData) ? ($customData['retryAfterSeconds'] ?? null) : null;
		$seconds = is_int($value) || is_string($value)
			? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
			: false;

		return $seconds === false ? self::DEFAULT_RETRY_AFTER_SECONDS : min($seconds, AiLimitsCache::MAX_PAUSE_SECONDS);
	}
}
