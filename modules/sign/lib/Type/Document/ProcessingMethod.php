<?php

namespace Bitrix\Sign\Type\Document;

use Bitrix\Sign\Contract\Item\IntModelValue;
use Bitrix\Sign\Type\ValuesTrait;

/**
 * How a document initiated by an employee is processed on the company side: signed by the
 * representative, reviewed by them without a signature, or accepted without them at all.
 */
enum ProcessingMethod: string implements IntModelValue
{
	use ValuesTrait;

	case SIGN = 'sign';
	case REVIEW = 'review';
	case AUTO = 'auto';

	public function toInt(): int
	{
		return match ($this) {
			self::SIGN => 0,
			self::REVIEW => 1,
			self::AUTO => 2,
		};
	}

	public static function tryFromInt(int $method): ?self
	{
		foreach (self::cases() as $case)
		{
			if ($case->toInt() === $method)
			{
				return $case;
			}
		}

		return null;
	}
}
