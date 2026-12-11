<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\LanguagePanelData;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError;
use Bitrix\Crm\V2\Internal\Integration\Intranet\PortalLanguageRepository;
use Bitrix\Crm\V2\Internal\Repository\SystemField\DefaultDescriptionPhraseProvider;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * Builds the answer the panel of all languages is opened with (API-40) out of the three sources it
 * needs: the languages of the portal, the texts an administrator wrote and the phrases the product
 * ships.
 *
 * The sets stay apart the whole way through. A language with no text of the administrator is simply
 * absent from `texts`, and the chain of languages of the reading side is not used here at all: it would
 * answer an empty language with the text of a neighbour, and the panel would offer that neighbour's
 * wording back to a write as if somebody had typed it.
 *
 * One read of the storage serves the whole answer. The texts of every language and the code of the help
 * article come out of the same memoized batch of {@see DescriptionService}, and the phrases are asked of
 * a provider that keeps the file of one language for the process - so the loop over the languages of the
 * portal reaches neither the database nor the disk once per language.
 *
 * Nothing is cached here: the languages are cached by their source, the texts by {@see DescriptionService}.
 * A cache of the assembled answer would be a third state to purge on a write.
 *
 * @internal
 */
final class DescriptionLanguagePanelData
{
	/** The portal publishes no languages at all, which is what a portal without the intranet looks like. */
	public const ERROR_NO_PORTAL_LANGUAGES = 'PORTAL_LANGUAGES_UNAVAILABLE';

	/** The key the built {@see LanguagePanelData} travels under in the data of a successful result. */
	public const DATA_KEY_PANEL = 'panel';

	/**
	 * The text of the refusal for a portal whose language the phrase has not reached yet. A refusal
	 * without any text at all leaves the panel showing an empty message box, which tells the
	 * administrator less than a sentence in another language does.
	 */
	private const FALLBACK_NO_PORTAL_LANGUAGES = 'The portal publishes no languages for the field description.';

	private readonly DescriptionService $descriptions;
	private readonly DefaultDescriptionPhraseProvider $phrases;
	private readonly FieldNameMap $fieldNameMap;
	private readonly SystemFieldRegistry $registry;
	private readonly PortalLanguageRepository $portalLanguages;
	private readonly ?SystemFieldFeature $feature;

	public function __construct(
		?DescriptionService $descriptions = null,
		?DefaultDescriptionPhraseProvider $phrases = null,
		?FieldNameMap $fieldNameMap = null,
		?SystemFieldRegistry $registry = null,
		?PortalLanguageRepository $portalLanguages = null,
		?SystemFieldFeature $feature = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->descriptions = $descriptions ?? $locator->get(DescriptionService::class);
		$this->phrases = $phrases ?? $locator->get(DefaultDescriptionPhraseProvider::class);
		$this->fieldNameMap = $fieldNameMap ?? $locator->get(FieldNameMap::class);
		$this->registry = $registry ?? $locator->get(SystemFieldRegistry::class);
		$this->portalLanguages = $portalLanguages ?? $locator->get(PortalLanguageRepository::class);
		$this->feature = $feature;
	}

	/**
	 * The data of the panel for one field, or the single refusal that keeps it closed.
	 *
	 * $fieldName is the name of the layer the form speaks and is translated into a canonical one here
	 * (API-05). A name outside the dictionary and a field the product describes nowhere are refusals
	 * about the subject: the form offered a panel it should not have offered, and a message about rights
	 * would send the administrator looking for a right nobody is missing.
	 *
	 * The right of the administrator is asked before this service is reached at all - it guards every
	 * action of the controller - and the switch of the feature is asked here, first of everything, so
	 * that a portal with the setting off answers without touching the storage.
	 *
	 * The pipeline is no argument: a description is written for the level "all pipelines" alone (API-21),
	 * so a panel reading any other level would show rows that the very next write stores somewhere else.
	 */
	public function build(EntityType $entityType, string $fieldName): Result
	{
		$result = new Result();

		if (!$this->isEnabled())
		{
			return $result->addError(SystemFieldError::FEATURE_DISABLED->toError());
		}

		$canonicalName = $this->fieldNameMap->toCanonical($entityType, $fieldName);
		if ($canonicalName === null)
		{
			return $result->addError(SystemFieldError::FIELD_UNKNOWN->toError());
		}

		if (!$this->registry->isDescriptionConfigurable($entityType, $canonicalName))
		{
			return $result->addError(SystemFieldError::DESCRIPTION_NOT_CONFIGURABLE->toError());
		}

		$languages = $this->portalLanguages->getActiveLanguages();
		if ($languages === [])
		{
			return $result->addError($this->noPortalLanguagesError());
		}

		$languageIds = array_map('strval', array_column($languages, 'id'));

		return $result->setData([
			self::DATA_KEY_PANEL => new LanguagePanelData(
				$languages,
				$this->textsOfTheAdministrator($entityType, $canonicalName, $languageIds),
				$this->phrasesOfTheProduct($entityType, $canonicalName, $languageIds),
				$this->helpArticleCode($entityType, $canonicalName),
				SystemFieldGuard::DESCRIPTION_MAX_LENGTH,
			),
		]);
	}

	/**
	 * The texts an administrator wrote, raw and without any chain of languages: `[<LID> => text]` for the
	 * languages that carry a record and for no others.
	 *
	 * A text left over from a language the portal has switched off since keeps its record, and the panel
	 * draws no row for such a language - handing it over would offer a text nobody can reach.
	 *
	 * @param list<string> $languageIds
	 * @return array<string, string>
	 */
	private function textsOfTheAdministrator(
		EntityType $entityType,
		string $canonicalName,
		array $languageIds,
	): array
	{
		$texts = $this->descriptions->getRawTextsByLanguage($entityType, null, $canonicalName);

		return array_intersect_key($texts, array_flip($languageIds));
	}

	/**
	 * The wording the product ships for the field, language by language, kept as a separate set: the
	 * panel shows it as the value of an empty row and never sends it back to a write.
	 *
	 * A language the product words nothing in is passed over whole instead of being asked per field - the
	 * provider already knows whether it has a file for that language at all.
	 *
	 * @param list<string> $languageIds
	 * @return array<string, string>
	 */
	private function phrasesOfTheProduct(
		EntityType $entityType,
		string $canonicalName,
		array $languageIds,
	): array
	{
		$phrases = [];
		foreach ($languageIds as $languageId)
		{
			if (!$this->phrases->hasPhrases($languageId))
			{
				continue;
			}

			$phrase = $this->phrases->getPhrase($entityType, $canonicalName, $languageId);
			if ($phrase !== null && $phrase !== '')
			{
				$phrases[$languageId] = $phrase;
			}
		}

		return $phrases;
	}

	/**
	 * The code of the help article the description already carries, or `null` while it carries none. The
	 * article belongs to the description of the field and not to one of its languages, so the record the
	 * batch answers with names it for every row of the panel.
	 */
	private function helpArticleCode(EntityType $entityType, string $canonicalName): ?string
	{
		$description = $this->descriptions->getDescriptions($entityType, null, Loc::getCurrentLang())[$canonicalName]
			?? null
		;

		$code = $description?->helpArticleCode;

		return ($code === null || $code === '') ? null : $code;
	}

	/**
	 * A phrase that has not reached this language yet must not turn the refusal into an empty message or
	 * into a failure of the request: a strictly typed method handing over `Loc::getMessage()` as it comes
	 * would answer `null` and end in a TypeError.
	 */
	private function noPortalLanguagesError(): Error
	{
		Loc::loadMessages(__FILE__);
		$message = (string)Loc::getMessage('CRM_V2_SYSTEM_FIELD_DESCRIPTION_PANEL_ERROR_NO_PORTAL_LANGUAGES');

		return new Error(
			$message === '' ? self::FALLBACK_NO_PORTAL_LANGUAGES : $message,
			self::ERROR_NO_PORTAL_LANGUAGES,
		);
	}

	/**
	 * Whether the setting works on this portal.
	 */
	private function isEnabled(): bool
	{
		// A fresh switch when none was given: an instance kept for the whole process answers with the
		// value it memoized first, and a walk over the states of the switch would never see the next one.
		$feature = $this->feature ?? new SystemFieldFeature();

		return $feature->isDescriptionEnabled();
	}
}
