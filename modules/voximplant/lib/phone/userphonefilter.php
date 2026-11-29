<?php

namespace Bitrix\Voximplant\Phone;

final class UserPhoneFilter
{
	private const INNER_NUMBER_MNEMONIC = 'UF_PHONE_INNER';

	/**
	 * Builds a PhoneTable filter that matches UF_PHONE_INNER only against the raw caller digits
	 * and the rest of user phones only against the normalized number.
	 * For an external call only legacy-length inner numbers are matched, so a client number cannot hit a long one.
	 *
	 * @return array|null Null when there is nothing to search for.
	 */
	public static function build(
		?string $rawNumber,
		string|false|null $normalizedNumber,
		bool $includeInnerNumber = true,
		bool $externalCall = false
	): ?array
	{
		$branches = [];

		if (is_string($normalizedNumber) && $normalizedNumber !== '')
		{
			$branches[] = [
				'=PHONE_NUMBER' => $normalizedNumber,
				'!=PHONE_MNEMONIC' => self::INNER_NUMBER_MNEMONIC,
			];
		}

		$rawDigits = InnerNumber::normalize($rawNumber);
		if (
			$includeInnerNumber
			&& !self::isInternationalFormat($rawNumber)
			&& InnerNumber::isValid($rawDigits)
			&& (!$externalCall || mb_strlen($rawDigits) <= InnerNumber::LEGACY_MAX_LENGTH)
		)
		{
			$branches[] = [
				'=PHONE_NUMBER' => $rawDigits,
				'=PHONE_MNEMONIC' => self::INNER_NUMBER_MNEMONIC,
			];
		}

		if (empty($branches))
		{
			return null;
		}

		return ['LOGIC' => 'OR', ...$branches];
	}

	// A number with a leading "+" is always external, even when its digits fit the inner number length.
	private static function isInternationalFormat(?string $rawNumber): bool
	{
		return $rawNumber !== null && str_starts_with(ltrim($rawNumber), '+');
	}
}
