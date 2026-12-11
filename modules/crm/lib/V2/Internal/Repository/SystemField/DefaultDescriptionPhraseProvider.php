<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Localization\Loc;

/**
 * The description the product itself gives a system field, for the portals where an administrator wrote
 * none of their own.
 *
 * A phrase is addressed by the canonical name of the field
 * ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap}) and looked for by two codes: the one
 * naming the entity type, then the one naming the field alone. The pair is what keeps the file from
 * repeating one and the same wording for seven entity types, while still letting a type word a field of
 * its own way. A smart process is addressed as SMART_PROCESS and never by its identifier: that number
 * belongs to a portal, and a phrase belongs to the product.
 *
 * The phrase is read in the language it was asked for and not in the language of the current page: a
 * surface may render for a reader whose interface is not the one of the request
 * ({@see Loc::loadLanguageFile()} takes the language as an argument, {@see Loc::getMessage()} does not).
 * The file of one language is read once per process and kept, because an entity type asks for every one
 * of its fields in a row.
 *
 * **A missing phrase is a normal state and not a failure.** The phrases live in `lang/ru` alone, so
 * every other language answers `null` until a translation arrives - and `null` means the field keeps its
 * bare title instead of getting an empty hint under it.
 *
 * A block owning names of its own replaces the source of the phrases by extending this class: the
 * resolver takes the provider as a dependency and asks it nothing else.
 *
 * @internal
 */
class DefaultDescriptionPhraseProvider
{
	private const MESSAGE_PREFIX = 'CRM_SYSTEM_FIELD_DESCRIPTION_';

	/** The entity part of the code for every smart process, whose own name carries the id of a portal. */
	private const SMART_PROCESS_MESSAGE_PART = 'SMART_PROCESS';

	/**
	 * What a name has to look like to become part of a code. A name outside it has no phrase rather than
	 * a mangled code: the language id also becomes a part of the path of the file that is read.
	 */
	private const MESSAGE_PART_PATTERN = '/^[A-Za-z0-9_]+$/';

	private const LANGUAGE_PATTERN = '/^[a-z]{2}$/i';

	/** @var array<string, array<string, string>> languageId => message code => phrase */
	private array $phrasesByLanguage = [];

	/**
	 * The phrase of the field in this language, or `null` while the product words it in no phrase of
	 * that language at all. An empty phrase is answered as `null`: it is not a description.
	 */
	public function getPhrase(EntityType $entityType, string $canonicalName, string $languageId): ?string
	{
		if (preg_match(self::LANGUAGE_PATTERN, $languageId) !== 1)
		{
			return null;
		}

		$phrases = $this->getPhrases($languageId);
		foreach ($this->getMessageCodes($entityType, $canonicalName) as $messageCode)
		{
			$phrase = $phrases[$messageCode] ?? null;
			if (is_string($phrase) && $phrase !== '')
			{
				return $phrase;
			}
		}

		return null;
	}

	/**
	 * Whether the product words anything at all in this language. Every language but the one the phrases
	 * are written in answers `false` until a translation arrives, and a caller walking the languages of a
	 * portal skips such a language instead of asking it once per field: the answer would be `null` for
	 * every one of them.
	 *
	 * A provider whose phrases come from somewhere other than the file of this class answers this
	 * question itself - the two answers may not part, or a language it words would never be asked.
	 */
	public function hasPhrases(string $languageId): bool
	{
		if (preg_match(self::LANGUAGE_PATTERN, $languageId) !== 1)
		{
			return false;
		}

		return $this->getPhrases($languageId) !== [];
	}

	/**
	 * The codes to look for, in the order they win: the one of the entity type, then the common one.
	 *
	 * @return list<string>
	 */
	private function getMessageCodes(EntityType $entityType, string $canonicalName): array
	{
		$fieldPart = $this->toMessagePart($canonicalName);
		if ($fieldPart === null)
		{
			return [];
		}

		$entityPart = $entityType->isSmartProcess()
			? self::SMART_PROCESS_MESSAGE_PART
			: $this->toMessagePart($entityType->getName());

		$codes = [];
		if ($entityPart !== null)
		{
			$codes[] = self::MESSAGE_PREFIX . $entityPart . '_' . $fieldPart;
		}
		$codes[] = self::MESSAGE_PREFIX . $fieldPart;

		return $codes;
	}

	private function toMessagePart(string $name): ?string
	{
		return preg_match(self::MESSAGE_PART_PATTERN, $name) === 1 ? mb_strtoupper($name) : null;
	}

	/**
	 * @return array<string, string>
	 */
	private function getPhrases(string $languageId): array
	{
		if (!isset($this->phrasesByLanguage[$languageId]))
		{
			$this->phrasesByLanguage[$languageId] = Loc::loadLanguageFile(__FILE__, $languageId);
		}

		return $this->phrasesByLanguage[$languageId];
	}
}
