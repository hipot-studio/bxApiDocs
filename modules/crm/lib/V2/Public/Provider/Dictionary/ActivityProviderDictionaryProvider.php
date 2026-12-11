<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\Dictionary;

use Bitrix\Crm\V2\Internal\Service\Activity\Provider\Dictionary\ProviderDictionaryService;
use Bitrix\Crm\V2\Public\Entity\Dictionary\ActivityProviderEntry;

/**
 * The dictionary of activity providers: every provider of the registry of the hit, the unavailable ones
 * included, in the order of the registry - the built-in providers first, then the ones other modules registered.
 */
final class ActivityProviderDictionaryProvider
{
	private ProviderDictionaryService $service;

	public function __construct()
	{
		$this->service = new ProviderDictionaryService();
	}

	/**
	 * The identifier is the value of PROVIDER_ID and is compared exactly, case included. An identifier no
	 * provider of the dictionary carries is an absent entry, not an error; so is a provider that could not be
	 * described.
	 *
	 * The names come in $languageId; an identifier that is not a pair of lowercase letters is read as en. A
	 * phrase the requested language does not carry comes in the default language of that identifier - the rule
	 * of the language resources themselves, en for anything they do not know and ru for kz, by and uz. A name
	 * neither language carries is an empty string, which is not an error either.
	 */
	public function getById(string $id, string $languageId): ?ActivityProviderEntry
	{
		return $this->service->getById($id, $languageId);
	}

	/**
	 * The whole dictionary, with the names read as getById reads them.
	 *
	 * @return list<ActivityProviderEntry>
	 */
	public function getList(string $languageId): array
	{
		return $this->service->getList($languageId);
	}
}
