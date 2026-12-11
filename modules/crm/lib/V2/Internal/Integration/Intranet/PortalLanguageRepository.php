<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Intranet;

use Bitrix\Intranet\Public\Provider\Portal\LanguageProvider;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * The languages the portal actually works in, in the order a surface shows them.
 *
 * The list of the platform is not the answer: it carries every language the product ships, switched off
 * ones included, and a panel built on it offers a row for a language nobody can read. The intranet
 * publishes the portal's own set - active only, without the ones hidden by the setting
 * `intranet.hidden_langs_from_public`, and with the current language moved to the front - so the order
 * arrives ready and is never sorted again downstream.
 *
 * An empty answer means the module of the intranet is not installed. That is a portal without a
 * published set of languages rather than a portal without languages, and a caller degrades on it
 * instead of inventing a set of its own.
 *
 * Nothing is memoized here: the query underneath is cached by the platform, and an instance remembering
 * its answer would keep naming the language of the request it was first built in.
 *
 * @internal
 */
class PortalLanguageRepository
{
	/**
	 * @return list<array{id: string, name: string, isBeta: bool, isCurrent: bool}>
	 */
	public function getActiveLanguages(): array
	{
		$currentLanguageId = Loc::getCurrentLang();

		$languages = [];
		foreach ($this->readPublishedLanguages() as $languageId => $language)
		{
			$languageId = (string)$languageId;
			$languages[] = [
				'id' => $languageId,
				'name' => (string)($language['NAME'] ?? $languageId),
				'isBeta' => (bool)($language['IS_BETA'] ?? false),
				'isCurrent' => $languageId === $currentLanguageId,
			];
		}

		return $languages;
	}

	/**
	 * The set as the intranet publishes it: `[<LID> => ['NAME' => string, 'IS_BETA' => bool, ...]]`.
	 *
	 * The call of the foreign module is kept alone in this method, so that the shape of its answer stops
	 * here and a test can stand in for the portal without the module.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function readPublishedLanguages(): array
	{
		if (!Loader::includeModule('intranet'))
		{
			return [];
		}

		return (new LanguageProvider())->getPublicArray();
	}
}
