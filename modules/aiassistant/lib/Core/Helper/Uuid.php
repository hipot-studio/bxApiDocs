<?php

declare(strict_types = 1);

namespace Bitrix\AiAssistant\Core\Helper;

class Uuid
{
	/**
	 * Validate that the given string is a UUID v4.
	 *
	 * @param string $uuid
	 * @return bool True if the string is a valid v4 UUID, false otherwise.
	 */
	public static function isValidV4Uuid(string $uuid): bool
	{
		return (bool)preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
			$uuid,
		);
	}
}
