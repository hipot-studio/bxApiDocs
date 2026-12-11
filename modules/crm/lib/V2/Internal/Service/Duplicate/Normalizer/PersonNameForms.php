<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer;

/**
 * The several shapes one person's name can take in a card, so that a rule can find the person
 * rather than the way somebody happened to type them in.
 *
 * A condition compares one field against the same field of the other card, and no amount of
 * strictness fixes a name typed into the wrong box: "Иванов / Пётр" and "Пётр / Иванов" share no
 * value at all. The way out is not a cleverer comparison but a wider one — the card presents
 * itself in several forms at once, and any of them may be the one that agrees. Multi-valued
 * fields already work exactly this way (a card with three phones is a duplicate as soon as one of
 * them is shared), so nothing new is needed downstream.
 *
 * Three forms, and each earns its place:
 *
 *   - **as written** — the words in the order the card holds them. Kept so the field stays honest
 *     about the card and so `exact` keeps meaning "exactly this".
 *   - **canon** — the same words sorted. Order stops mattering, which is one answer to three
 *     different messes at once: fields swapped on import, the whole name crammed into one box,
 *     and the surname written last.
 *   - **abbreviation** — the first word plus the initial of every other. "Иванов П.С." from
 *     telephony or a mail signature meets "Иванов Пётр Сергеевич".
 *
 * The forms are added, never substituted: sorting *instead* of keeping the written order moves
 * short words to the front and destroys the prefix the `partial` level blocks on.
 *
 * Deliberately **not** here: a form with the patronymic dropped. It would let a card that has one
 * meet a card that has none — but it would equally let "Иванов Пётр Сергеевич" meet "Иванов Пётр
 * Николаевич", who is a different person, and merging is irreversible. A card without a patronymic
 * still meets one that has it through the abbreviation form at the `partial` level.
 */
final class PersonNameForms
{
	public const SHAPE_AS_WRITTEN = 'w';
	public const SHAPE_CANON = 'c';
	public const SHAPE_ABBREVIATION = 'a';

	/**
	 * Every form of one person's name, normalized, keyed by which shape it is.
	 *
	 * All three parts are read together and re-split into words, so it makes no difference which
	 * box holds what: a card with everything in LAST_NAME produces the same words as a properly
	 * filled one, and therefore the same canon.
	 *
	 * Shapes that come out identical are still returned separately, and that is the point: blocking
	 * keys are scoped by shape, so a canon can only ever meet another canon. "Иванов Пётр
	 * Сергеевич" is already alphabetical and its canon repeats its written form — drop it as a
	 * duplicate and the card stops having a canon at all, which is exactly the card a swapped
	 * "Пётр / Иванов" needs to meet.
	 *
	 * @return array<string, string> shape => normalized form; empty when there is no name at all
	 */
	public static function formsOf(string $lastName, string $firstName, string $patronymic): array
	{
		$words = self::words($lastName, $firstName, $patronymic);
		if ($words === [])
		{
			return [];
		}

		$sorted = $words;
		sort($sorted);

		$forms = [
			self::SHAPE_AS_WRITTEN => implode(' ', $words),
			self::SHAPE_CANON => implode(' ', $sorted),
		];
		if (count($words) > 1)
		{
			$forms[self::SHAPE_ABBREVIATION] = self::abbreviate($words);
		}

		return $forms;
	}

	public static function isAbbreviation(string $normalized): bool
	{
		$words = array_values(array_filter(explode(' ', $normalized), static fn(string $w): bool => $w !== ''));
		if (count($words) < 2)
		{
			return false;
		}

		foreach (array_slice($words, 1) as $word)
		{
			if (mb_strlen($word) > 1)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The words of a name, in the order a card reads: surname, first name, patronymic — but only
	 * as a starting order, since the canon re-sorts them anyway. Normalization is the shared
	 * generic one, so "Петрова-Водкина" is already two words here and "Пётр" is already "петр".
	 *
	 * @return string[]
	 */
	private static function words(string $lastName, string $firstName, string $patronymic): array
	{
		$joined = trim($lastName . ' ' . $firstName . ' ' . $patronymic);
		$normalized = ValueNormalizer::normalize($joined, '');

		return array_values(array_filter(
			explode(' ', $normalized),
			static fn(string $word): bool => $word !== '',
		));
	}

	/** @param string[] $words */
	private static function abbreviate(array $words): string
	{
		$abbreviated = [array_shift($words)];
		foreach ($words as $word)
		{
			$abbreviated[] = mb_substr($word, 0, 1);
		}

		return implode(' ', $abbreviated);
	}
}

