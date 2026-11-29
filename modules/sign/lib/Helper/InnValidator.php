<?php

namespace Bitrix\Sign\Helper;

/**
 * Taxpayer number of a person: 12 digits with two check digits.
 */
final class InnValidator
{
	private const LENGTH = 12;
	private const ELEVENTH_DIGIT_WEIGHTS = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
	private const TWELFTH_DIGIT_WEIGHTS = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];

	public function __construct(
		private readonly string $rawValue,
	) {}

	public function isValid(): bool
	{
		$normalized = $this->getNormalizedValue();
		if (!preg_match('/\A\d{' . self::LENGTH . '}\z/', $normalized))
		{
			return false;
		}

		$digits = array_map('intval', str_split($normalized));

		return $this->calculateCheckDigit($digits, self::ELEVENTH_DIGIT_WEIGHTS) === $digits[10]
			&& $this->calculateCheckDigit($digits, self::TWELFTH_DIGIT_WEIGHTS) === $digits[11]
		;
	}

	/**
	 * Only the spaces around the value are dropped: a line break or a tab is not a part of a number.
	 */
	public function getNormalizedValue(): string
	{
		return trim($this->rawValue, ' ');
	}

	/**
	 * @param list<int> $digits
	 * @param list<int> $weights
	 */
	private function calculateCheckDigit(array $digits, array $weights): int
	{
		$sum = 0;
		foreach ($weights as $position => $weight)
		{
			$sum += $weight * $digits[$position];
		}

		return $sum % 11 % 10;
	}
}
