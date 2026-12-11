<?php

namespace Bitrix\Crm\Format;

/**
 * Currency sign and its position in a currency FORMAT_STRING ("# &#8381;", "$#").
 * The sign may be stored as HTML entities, the edit form shows and submits it decoded.
 */
final class CurrencyFormatStringSign
{
	public const POSITION_BEFORE = 'B';
	public const POSITION_AFTER = 'A';

	/**
	 * @return array{SIGN: string, POSITION: string}
	 */
	public static function parse(string $formatString): array
	{
		// keep "#" of numeric entities while removing the value placeholder
		$sign = trim(str_replace('&#', '[*]', $formatString));
		$sign = trim(str_replace('#', '', $sign));
		$sign = trim(str_replace('[*]', '&#', $sign));

		return [
			'SIGN' => html_entity_decode($sign, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'POSITION' => (mb_strpos($formatString, '#') == 0) ? self::POSITION_AFTER : self::POSITION_BEFORE,
		];
	}

	/**
	 * Returns the submitted sign for redisplay and validation: unchanged sign is kept as is,
	 * a changed one is stripped of tags.
	 *
	 * @param string $sign Sign as submitted by the form.
	 * @param string|null $originalFormatString Format string read from the database, never from the request.
	 */
	public static function prepareSign(string $sign, ?string $originalFormatString): string
	{
		if ($originalFormatString !== null && self::parse($originalFormatString)['SIGN'] === $sign)
		{
			return $sign;
		}

		return strip_tags($sign);
	}

	/**
	 * Returns the stored format string as is when the submitted sign and position match it,
	 * otherwise assembles a new one from the submitted sign.
	 *
	 * @param string $sign Sign as submitted by the form, before strip_tags.
	 * @param string|null $position Sign position as submitted by the form.
	 * @param string|null $originalFormatString Format string read from the database, never from the request.
	 */
	public static function build(string $sign, ?string $position, ?string $originalFormatString): string
	{
		if ($originalFormatString !== null)
		{
			$original = self::parse($originalFormatString);
			if ($original['SIGN'] === $sign && $original['POSITION'] === $position)
			{
				return $originalFormatString;
			}
		}

		$sign = strip_tags($sign);

		return ($position === self::POSITION_BEFORE) ? $sign . '#' : '# ' . $sign;
	}
}
