<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\EffectiveDescription;
use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Crm\V2\Internal\Integration\Intranet\PortalLanguageRepository;
use Bitrix\Crm\V2\Internal\Repository\SystemField\DefaultDescriptionPhraseProvider;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Answers the one question every surface showing a hint has: what is the description of the fields of
 * this entity type in this language.
 *
 * Two sources meet here, and the order between them is the whole of the service: the text an
 * administrator wrote wins, and a field they described in no language keeps the phrase the product
 * ships. Nothing is invented for a field neither source words - it is simply absent from the answer,
 * and the reader sees the bare title of the field instead of an empty hint under it.
 *
 * The choice of the language is not made here: {@see DescriptionService} makes it on the whole batch of
 * the stored texts, and the phrases are asked for in the very same language. This service adds the
 * priority and the step to the phrase, and nothing else - a second chain of languages would answer one
 * reader from two different ones.
 *
 * **The text is raw**, as it comes from both sources, and encoding it belongs to whoever renders it:
 * the surfaces of the module encode it differently, and a text encoded here would reach one of them
 * twice encoded.
 *
 * Rule of use: ask once per surface and read the map. There is no call of this service inside a loop
 * over the fields of a card, the columns of a list or the rows of it - both reads underneath work per
 * entity type, and a per-field call would turn one answer into a query each.
 *
 * Nothing is cached here either: the batch of the administrator lives in the cache and in the memory of
 * {@see DescriptionService} (and is dropped by its `reset()`), the phrases of one language are kept by
 * the provider for the process. A cache of the resolved answers would be a third state to purge on a
 * write.
 *
 * @internal
 */
final class FieldDescriptionResolver
{
	private readonly DescriptionService $descriptions;
	private readonly DefaultDescriptionPhraseProvider $phrases;
	private readonly FieldNameMap $fieldNameMap;
	private readonly ?SystemFieldFeature $feature;
	private readonly SystemFieldRegistry $registry;
	private readonly CompositeFieldRegistry $composites;
	private readonly PortalLanguageRepository $portalLanguages;

	public function __construct(
		?DescriptionService $descriptions = null,
		?DefaultDescriptionPhraseProvider $phrases = null,
		?FieldNameMap $fieldNameMap = null,
		?SystemFieldFeature $feature = null,
		?SystemFieldRegistry $registry = null,
		?CompositeFieldRegistry $composites = null,
		?PortalLanguageRepository $portalLanguages = null,
	)
	{
		$locator = ServiceLocator::getInstance();
		$this->descriptions = $descriptions ?? $locator->get(DescriptionService::class);
		$this->phrases = $phrases ?? $locator->get(DefaultDescriptionPhraseProvider::class);
		$this->fieldNameMap = $fieldNameMap ?? $locator->get(FieldNameMap::class);
		$this->feature = $feature;
		$this->registry = $registry ?? $locator->get(SystemFieldRegistry::class);
		$this->composites = $composites ?? $locator->get(CompositeFieldRegistry::class);
		$this->portalLanguages = $portalLanguages ?? $locator->get(PortalLanguageRepository::class);
	}

	/**
	 * The description of every field of the entity type that has one: canonical name =>
	 * {@see EffectiveDescription}. A field described by neither source is absent, so an empty array
	 * means "nothing is described here" and a surface draws no hint at all.
	 *
	 * `null` in $categoryId asks for the level "all pipelines"; a pipeline inherits that level per
	 * field, the way {@see DescriptionService::getDescriptions()} describes it.
	 *
	 * $languageId is the language of the current context of the interface - a surface passes
	 * `Loc::getCurrentLang()` - and not the language stored in the profile of the employee.
	 *
	 * @return array<string, EffectiveDescription> canonicalName => description
	 */
	public function getDescriptions(EntityType $entityType, ?int $categoryId, string $languageId): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		$storedTexts = $this->descriptions->getDescriptions($entityType, $categoryId, $languageId);

		$descriptions = [];
		foreach ($this->fieldNameMap->canonicalNames($entityType) as $canonicalName)
		{
			$description = $this->resolve(
				$entityType,
				$canonicalName,
				$storedTexts[$canonicalName] ?? null,
				$languageId,
			);
			if ($description !== null)
			{
				$descriptions[$canonicalName] = $description;
			}
		}

		return $descriptions;
	}

	/**
	 * The description of one field, for a surface that shows a single one of them. Inside a loop over
	 * the fields use {@see self::getDescriptions()} instead: the map is built by the same steps and the
	 * loop would repeat every one of them per field.
	 */
	public function getDescription(
		EntityType $entityType,
		?int $categoryId,
		string $canonicalName,
		string $languageId,
	): ?EffectiveDescription
	{
		if (!$this->isEnabled())
		{
			return null;
		}

		$storedTexts = $this->descriptions->getDescriptions($entityType, $categoryId, $languageId);

		return $this->resolve($entityType, $canonicalName, $storedTexts[$canonicalName] ?? null, $languageId);
	}

	/**
	 * The same descriptions for a surface that holds names of its own layer: name as it was given =>
	 * {@see EffectiveDescription}. A name nothing is described for is absent, exactly as above.
	 *
	 * This is where a composite field is unfolded (API-04). One field of the card is shown by several
	 * columns of a list - the client is a column of its own next to the company and the contacts, an
	 * amount is shown together with its currency - and the setting is made once, on the field of the
	 * card: every column it is shown through repeats the same text. The names are folded by
	 * {@see CompositeFieldRegistry::getCanonicalNameByDerived()} and never by a list written down in a
	 * surface, so a field that grows a new column cannot leave the registry behind quietly.
	 *
	 * A name the registry cannot fold gets no description, and that is the border of the first iteration
	 * rather than an oversight: the parts of an address and the client block of a quote live in the legacy
	 * layer alone, no dictionary of CRM knows them, and a row written straight into the storage for such a
	 * name is shown nowhere. A composite field of the card is the other case - the descriptor of the card
	 * declares it, the registry knows it, and its columns are described through it.
	 *
	 * The texts are raw, and one read of the storage serves the whole set: a family of columns of one
	 * field is resolved once and handed to each of them.
	 *
	 * @param string[] $fieldNames names of the layer the surface speaks
	 * @return array<string, EffectiveDescription> field name as given => description
	 */
	public function getDescriptionsByNames(
		EntityType $entityType,
		?int $categoryId,
		array $fieldNames,
		string $languageId,
	): array
	{
		if ($fieldNames === [] || !$this->isEnabled())
		{
			return [];
		}

		$storedTexts = $this->descriptions->getDescriptions($entityType, $categoryId, $languageId);

		$resolved = [];
		$descriptions = [];
		foreach ($fieldNames as $fieldName)
		{
			$fieldName = (string)$fieldName;
			$canonicalName = $this->composites->getCanonicalNameByDerived($entityType, $fieldName);
			if ($canonicalName === null)
			{
				continue;
			}

			if (!array_key_exists($canonicalName, $resolved))
			{
				$resolved[$canonicalName] = $this->resolve(
					$entityType,
					$canonicalName,
					$storedTexts[$canonicalName] ?? null,
					$languageId,
				);
			}

			if ($resolved[$canonicalName] !== null)
			{
				$descriptions[$fieldName] = $resolved[$canonicalName];
			}
		}

		return $descriptions;
	}

	/**
	 * The other side of the same service: what the form of the setting of a field tells the
	 * administrator about a description, rather than what a surface shows a reader.
	 *
	 * The answer belongs in `data` of the descriptor of the field (DTO-01) and carries what the item of
	 * the form needs before anything is opened: whether the product lets this very field be described
	 * (API-03), the code of the help article it already carries, how many languages the portal is active
	 * in and how many of them the field is already described in.
	 *
	 * **The texts themselves are not here.** They belong to the panel of all languages, which is opened
	 * by a slider and reads them itself at that moment ({@see DescriptionLanguagePanelData}): a card carries the
	 * descriptor of every one of its fields, and two full sets of texts per field would travel on every
	 * render for the sake of a panel most of them are never opened for. The text of the current language
	 * still reaches the form with the card - as the hint of the field itself
	 * ({@see \Bitrix\Crm\Service\EditorAdapter::prepareEntityFieldDescriptions()}), which is the value
	 * the input of the item shows and edits.
	 *
	 * The count of the filled languages is counted here rather than in the form for the same reason: the
	 * form would have to hold the whole set of the texts to count them. The current language is named
	 * apart because the form counts that one by its own input - a text typed there fills the language,
	 * and an emptied one takes it out of the count the same moment.
	 *
	 * Both counts are about one and the same set of languages - the active ones of the portal
	 * ({@see self::activeLanguages()}). A text written into a language the portal has switched off since
	 * keeps its row, and counting it would show the administrator "filled in three languages out of two":
	 * a language with no row in the panel, which they could neither find nor empty.
	 *
	 * A field absent from the answer has no item in the form at all rather than a switched off one, and
	 * three things lead to it: the switch of the feature is off, the current user is not an
	 * administrator of the entity, or the field is out of the descriptions.
	 *
	 * The pipeline is no argument here: a description is written for the level "all pipelines" alone
	 * (API-21), and texts of a pipeline shown in the form would be stored by the very next save
	 * somewhere else.
	 *
	 * One read of the storage serves the whole set: the batch of the entity type is read once, and every
	 * field is answered out of it.
	 *
	 * @param string[] $fieldNames names of the layer the surface speaks
	 * @return array<string, array{
	 *     descriptionConfigurable: bool,
	 *     descriptionHelpArticleCode: string,
	 *     descriptionLanguageCount: int,
	 *     descriptionFilledLanguageCount: int,
	 *     descriptionCurrentLanguageFilled: bool,
	 * }>
	 */
	public function settingsProjections(EntityType $entityType, array $fieldNames, string $languageId): array
	{
		if ($fieldNames === [] || !$this->isEnabled())
		{
			return [];
		}

		if (!Container::getInstance()->getUserPermissions()->isAdminForEntity($entityType->getId()))
		{
			return [];
		}

		$storedDescriptions = $this->descriptions->getDescriptions($entityType, null, $languageId);
		$filledLanguageIds = $this->descriptions->getFilledLanguageIds($entityType, null);
		$portalLanguageIds = $this->portalLanguageIds();
		$languageCount = count($portalLanguageIds);

		$projections = [];
		foreach ($fieldNames as $fieldName)
		{
			$canonicalName = $this->fieldNameMap->toCanonical($entityType, (string)$fieldName);
			if ($canonicalName === null || !$this->registry->isDescriptionConfigurable($entityType, $canonicalName))
			{
				continue;
			}

			$filledLanguages = $this->activeLanguages($filledLanguageIds[$canonicalName] ?? [], $portalLanguageIds);

			$projections[(string)$fieldName] = [
				'descriptionConfigurable' => true,
				'descriptionHelpArticleCode' => (string)($storedDescriptions[$canonicalName]?->helpArticleCode ?? ''),
				'descriptionLanguageCount' => $languageCount,
				'descriptionFilledLanguageCount' => count($filledLanguages),
				'descriptionCurrentLanguageFilled' => in_array($languageId, $filledLanguages, true),
			];
		}

		return $projections;
	}

	/**
	 * The active languages of the portal, the current one first, as {@see PortalLanguageRepository} hands
	 * them over: it drops the languages switched off and the ones hidden by the setting of the portal,
	 * which the list of the platform does not. An empty answer means the intranet is not installed - the
	 * form counts nothing and offers no panel, and no set of languages is invented here instead.
	 *
	 * @return list<string>
	 */
	private function portalLanguageIds(): array
	{
		return array_column($this->portalLanguages->getActiveLanguages(), 'id');
	}

	/**
	 * The languages of the portal among the given ones, in the order they were given.
	 *
	 * A language switched off after a text was written into it keeps its row in the storage, and the row
	 * outlives the language: counting it tells the administrator about a language the portal does not
	 * work in, and handing its text over offers it to a panel that draws no row for it.
	 *
	 * A portal that answered nothing about its languages is not a portal without them - the intranet is
	 * simply not installed there ({@see self::portalLanguageIds()}) - so nothing is taken away by an
	 * answer of that kind: doing so would empty every count and every panel of such a portal.
	 *
	 * @param list<string> $languageIds
	 * @param list<string> $portalLanguageIds
	 * @return list<string>
	 */
	private function activeLanguages(array $languageIds, array $portalLanguageIds): array
	{
		if ($portalLanguageIds === [])
		{
			return array_values($languageIds);
		}

		return array_values(array_intersect($languageIds, $portalLanguageIds));
	}

	/**
	 * The priority itself: the text of the administrator, then the phrase of the product, then nothing.
	 */
	private function resolve(
		EntityType $entityType,
		string $canonicalName,
		?FieldDescription $storedText,
		string $languageId,
	): ?EffectiveDescription
	{
		if ($storedText !== null && $storedText->text !== '')
		{
			return new EffectiveDescription($storedText->text, $storedText->helpArticleCode, true);
		}

		$phrase = $this->phrases->getPhrase($entityType, $canonicalName, $languageId);
		if ($phrase === null || $phrase === '')
		{
			return null;
		}

		return new EffectiveDescription($phrase, null, false);
	}

	/**
	 * Whether the setting works on this portal. Switched off, the service answers "nothing is described"
	 * without reaching the storage or the phrases at all.
	 */
	private function isEnabled(): bool
	{
		// A fresh switch when none was given: an instance kept for the whole process answers with the
		// value it memoized first, and a walk over the states of the switch would never see the next one.
		$feature = $this->feature ?? new SystemFieldFeature();

		return $feature->isDescriptionEnabled();
	}
}
