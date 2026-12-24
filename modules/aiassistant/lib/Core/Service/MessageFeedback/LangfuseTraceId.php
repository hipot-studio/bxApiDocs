<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\MessageFeedback;

/**
 * Single source of truth for the Langfuse trace id message param:
 * its param name and its format (32 lowercase hex chars).
 */
final class LangfuseTraceId
{
	public const PARAM_NAME = 'langfuseTraceId';

	private const PATTERN = '/^[0-9a-f]{32}$/';

	public static function isValid(mixed $value): bool
	{
		return is_string($value) && preg_match(self::PATTERN, $value) === 1;
	}
}
