<?php

namespace Bitrix\Sign\Debug;

/**
 * Decides whether a value may stand in a log record as a UID.
 *
 * Only a full match of the form gets into a record: a value of another form may be a secret or carry a line
 * break that would draw a forged record in a text journal. `\z` instead of `$`: a trailing newline does not pass.
 */
final class UidFormat
{
	private const DOCUMENT_UID_PATTERN = '/^[A-Z]-[A-Z0-9]{2}(?:-[A-Z0-9]{4}){3}\z/';
	private const MEMBER_UID_PATTERN = '/^[a-z0-9]{32}\z/';

	public static function isDocumentUid(mixed $value): bool
	{
		return self::matches(self::DOCUMENT_UID_PATTERN, $value);
	}

	public static function isMemberUid(mixed $value): bool
	{
		return self::matches(self::MEMBER_UID_PATTERN, $value);
	}

	private static function matches(string $pattern, mixed $value): bool
	{
		return is_string($value) && $value !== '' && preg_match($pattern, $value) === 1;
	}
}
