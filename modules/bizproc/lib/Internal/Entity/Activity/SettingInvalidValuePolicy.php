<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * What the save does with a value its `Depends` no longer offers: reports an error, clears the value or replaces
 * it with the `Default` of the met case or of the setting.
 */
enum SettingInvalidValuePolicy: string
{
	case Error = 'error';
	case Clear = 'clear';
	case Default = 'default';

	/**
	 * Reads `OnInvalid` of the declaration; a missing or unknown value keeps the error, so no value is lost silently.
	 */
	public static function fromDeclaration(mixed $value): self
	{
		return (is_string($value) ? self::tryFrom($value) : null) ?? self::Error;
	}
}
