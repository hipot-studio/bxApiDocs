<?php declare(strict_types=1);

namespace Bitrix\AI\Validator;

use Bitrix\AI\Exception\ValidateException;
use Bitrix\AI\Model\EmojiTextLimit;
use Bitrix\AI\Model\EmojiTextStorage;
use Bitrix\Main\Localization\Loc;

class BaseValidator
{
	/**
	 * @throws ValidateException
	 */
	public function strRequire(mixed $value, string $fieldName): void
	{
		if (!is_string($value) || empty($value))
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_REQUIRE_NOT_EMPTY_STRING')
			);
		}
	}

	/**
	 * @throws ValidateException
	 */
	public function isArray($value, string $fieldName): void
	{
		if (!is_array($value))
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_REQUIRE_ARRAY')
			);
		}
	}

	/**
	 * @throws ValidateException
	 */
	public function isNotEmptyArray($value, string $fieldName): void
	{
		if (!is_array($value) || empty($value))
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_REQUIRE_NOT_EMPTY_ARRAY')
			);
		}
	}

	/**
	 * @throws ValidateException
	 */
	public function maxLen(string $str, int $len, string $fieldName): void
	{
		if (mb_strlen($str) > $len)
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_STRING_SHOULD_BE_SMALLER') . $len
			);
		}
	}

	/**
	 * @throws ValidateException
	 */
	public function minLen(string $str, int $len, string $fieldName): void
	{
		if (mb_strlen($str) < $len)
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_STRING_SHOULD_BE_LARGER') . $len
			);
		}
	}

	/**
	 * Checks the value as it will be stored: on a utf8mb3 connection every emoji takes 10 characters.
	 *
	 * @throws ValidateException
	 */
	public function fitsStorage(string $str, EmojiTextLimit $limit, string $fieldName): void
	{
		if (!EmojiTextStorage::fits($str, $limit))
		{
			throw new ValidateException(
				$fieldName, Loc::getMessage('AI_VALIDATOR_STRING_TOO_LONG_FOR_STORAGE')
			);
		}
	}
}
