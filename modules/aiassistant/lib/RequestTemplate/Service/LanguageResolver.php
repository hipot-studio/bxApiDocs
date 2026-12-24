<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

use Bitrix\Main\Localization\Loc;

/**
 * The order in which the languages of a record are tried when the catalog picks the text to show.
 *
 * Exactly two steps: the language asked for, then the default language of that one. There is no
 * third step on purpose - a record delivered without a text for either of them falls out of the
 * catalog instead of being shown in a language nobody asked for.
 */
final class LanguageResolver
{
	private const LANGUAGE_PATTERN = '/^[a-z]{2}$/';
	private const LAST_RESORT_LANGUAGE = 'en';

	/**
	 * @return string[] the languages to try, in order; one entry when the fallback is the language
	 *                  itself
	 */
	public function resolve(?string $languageId = null): array
	{
		$exact = $this->normalize($languageId)
			?? $this->normalize(Loc::getCurrentLang())
			?? self::LAST_RESORT_LANGUAGE
		;
		$fallback = $this->normalize(Loc::getDefaultLang($exact)) ?? $exact;

		return $fallback === $exact ? [$exact] : [$exact, $fallback];
	}

	private function normalize(?string $languageId): ?string
	{
		$normalized = mb_strtolower(trim((string)$languageId));

		return preg_match(self::LANGUAGE_PATTERN, $normalized) === 1 ? $normalized : null;
	}
}
