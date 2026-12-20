<?php

declare(strict_types=1);

namespace Bitrix\AI\Model;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Text\Emoji;

/**
 * Stores texts with 4-byte UTF-8 symbols in role and prompt fields.
 *
 * Writing encodes the symbols with Emoji only if the connection cannot keep them, reading always decodes,
 * so rows written in either mode are read back intact.
 */
final class EmojiTextStorage
{
	public static function encodeFor(?string $value, EmojiTextMode $mode): ?string
	{
		if ($value === null || $mode === EmojiTextMode::Raw)
		{
			return $value;
		}

		return Emoji::encode($value);
	}

	public static function decode(?string $value): ?string
	{
		if ($value === null)
		{
			return null;
		}

		// PCRE rejects invalid UTF-8 and gives null: such a value is returned as stored.
		return Emoji::decode($value) ?? $value;
	}

	public static function fitsFor(?string $value, EmojiTextLimit $limit, EmojiTextMode $mode): bool
	{
		if ($value === null || $mode === EmojiTextMode::Raw)
		{
			return true;
		}

		return $limit->fits(Emoji::encode($value));
	}

	/**
	 * Forms of a search fragment to match against the stored values.
	 *
	 * A raw fragment cannot be sent over an encoding connection: the server turns the symbols into "????".
	 * A raw connection also looks for the encoded form, written while the portal used utf8mb3.
	 *
	 * @return string[]
	 */
	public static function searchFragmentsFor(string $fragment, EmojiTextMode $mode): array
	{
		$encoded = Emoji::encode($fragment);
		if ($encoded === $fragment)
		{
			return [$fragment];
		}

		return $mode === EmojiTextMode::Encoded ? [$encoded] : [$fragment, $encoded];
	}

	public static function mode(): EmojiTextMode
	{
		return EmojiTextModeResolver::forConnection(Application::getConnection());
	}

	public static function fits(?string $value, EmojiTextLimit $limit): bool
	{
		return self::fitsFor($value, $limit, self::mode());
	}

	/**
	 * @return string[]
	 */
	public static function searchFragments(string $fragment): array
	{
		return self::searchFragmentsFor($fragment, self::mode());
	}

	/**
	 * The mode is resolved when a modifier or the validator runs, not here: the entity map is cached.
	 */
	public static function configure(StringField $field, EmojiTextLimit $limit): StringField
	{
		$field->addSaveDataModifier(
			static function ($value) use ($field) {
				return is_string($value) ? self::encodeFor($value, self::modeOf($field)) : $value;
			}
		);
		$field->addFetchDataModifier([self::class, 'decode']);
		$field->addValidator(
			static function ($value) use ($field, $limit) {
				if (!is_string($value) || self::fitsFor($value, $limit, self::modeOf($field)))
				{
					return true;
				}

				return Loc::getMessage('AI_EMOJI_TEXT_STORAGE_TOO_LONG', ['#FIELD#' => $field->getName()]);
			}
		);

		return $field;
	}

	private static function modeOf(StringField $field): EmojiTextMode
	{
		return EmojiTextModeResolver::forConnection($field->getEntity()->getConnection());
	}
}
