<?php

namespace Bitrix\Location\Common;

/**
 * Language identifier rule shared by the module code that builds paths from a language id.
 */
final class LanguageId
{
	public const INVALID_ERROR_CODE = 'LOCATION_INVALID_LANGUAGE_ID';

	/**
	 * Checks that the value is a portal language identifier: two lowercase latin letters or digits.
	 *
	 * @param mixed $languageId
	 * @return bool
	 */
	public static function isValid(mixed $languageId): bool
	{
		return is_string($languageId) && preg_match('/^[a-z0-9]{2}$/D', $languageId) === 1;
	}
}
