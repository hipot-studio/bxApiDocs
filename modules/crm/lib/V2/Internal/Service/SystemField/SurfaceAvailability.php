<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Hands a surface the system fields closed to a reader, spelled in the dictionary that surface speaks.
 *
 * The service of the availability answers in canonical names and knows nothing of the layers CRM shows a
 * field through; a surface knows its own names and nothing of the rules. This is the one place between
 * them: the rules are read once, the derived views of a hidden field are unfolded, and the result is
 * translated into the requested dictionary.
 *
 * Two shapes of the answer, because the pipeline is not known everywhere. Resolving a name in a select,
 * a filter or an order happens before any row is read and has no pipeline at all - such a caller takes
 * {@see self::unavailableNames()}, the union of the restrictions of every pipeline of the entity type.
 * Cutting values out of rows already read happens on items of different pipelines - such a caller takes
 * {@see self::namesByCategory()} and applies the rule of the pipeline of the row. Hence the behaviour
 * worth naming out loud: a field hidden in one pipeline is unavailable for sorting and filtering over
 * the whole selection, while its value in an item of another pipeline stays.
 *
 * The answer of the storage is asked for once per call and the union is folded in memory; nothing here
 * queries per pipeline or per row.
 *
 * Nothing is memoized on the service itself, and that is deliberate. The service locator keeps one
 * instance for the whole request, while the memory of the reading service of the foundation is dropped
 * by the handlers of the write commands (API-06) which know nothing of this one - a memo here would
 * answer a setting saved and re-read inside one request with the value it had before the save. What is
 * expensive is already remembered underneath: the rules by {@see AvailabilityService}, the names by
 * {@see CompositeFieldRegistry} and {@see FieldNameMap}. A consumer that reads the same set several
 * times inside one operation memoizes it for that operation, the way the provider of items does.
 *
 * The other side of the same border is {@see self::settingsProjections()}: what a surface tells the
 * administrator about the setting of a field, rather than what it hides from a reader. It is here and
 * not in a service of its own because both answers are the same translation between the rules and the
 * names a surface knows, and because a card assembled by hand has no adapter of fields - the facade of
 * the legacy surfaces, which a block of its own still has to write, is to call this very assembly, so
 * there is one of it and not two.
 *
 * @internal
 */
final class SurfaceAvailability
{
	/** DTO-02, API-11: the record in force belongs to the level every pipeline inherits. */
	public const SCOPE_LEVEL_ALL = 'all';

	/** DTO-02, API-11: the record in force is the exception of one pipeline. */
	public const SCOPE_LEVEL_CATEGORY = 'category';

	private readonly AvailabilityService $availability;
	private readonly CompositeFieldRegistry $composites;
	private readonly FieldNameMap $fieldNameMap;
	private readonly SystemFieldRegistry $registry;
	private readonly ?SystemFieldFeature $feature;

	public function __construct(
		?AvailabilityService $availability = null,
		?CompositeFieldRegistry $composites = null,
		?FieldNameMap $fieldNameMap = null,
		?SystemFieldFeature $feature = null,
		?SystemFieldRegistry $registry = null,
	)
	{
		$serviceLocator = ServiceLocator::getInstance();

		$this->availability = $availability ?? $serviceLocator->get(AvailabilityService::class);
		$this->composites = $composites ?? $serviceLocator->get(CompositeFieldRegistry::class);
		$this->fieldNameMap = $fieldNameMap ?? $serviceLocator->get(FieldNameMap::class);
		$this->registry = $registry ?? $serviceLocator->get(SystemFieldRegistry::class);
		$this->feature = $feature;
	}

	/**
	 * The names closed to the reader in the requested dictionary, whatever pipeline they are closed in.
	 *
	 * `null` in $categoryIds means the pipeline is not known in this context and asks for the union over
	 * every pipeline of the entity type; an empty array means the level "all pipelines" itself, and every
	 * category of an entity type without the level. An empty answer means every field is available.
	 *
	 * **The reader 0 - a call outside the hit of a user - is closed every configured field.**
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function unavailableNames(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$names = [];
		foreach ($this->namesByCategory($entityType, $categoryIds, $readerId, $dictionary) as $categoryNames)
		{
			foreach ($categoryNames as $name)
			{
				$names[$name] = true;
			}
		}

		return array_keys($names);
	}

	/**
	 * The same restrictions kept apart by pipeline - for a caller whose rows belong to different ones.
	 * Every pipeline in the scope is a key of the answer, with an empty list where nothing is closed.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<int, list<string>> categoryId => names in the requested dictionary
	 */
	public function namesByCategory(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		// The switch is asked first, as ALG-05 has it. It is a second line rather than the only one: the
		// general slice below asks it too, and answers false while the feature is off without touching
		// the storage. Both stand, so neither service has to trust the other to keep the portal free.
		if (!$this->feature()->isAvailabilityEnabled() || !$this->availability->hasAnySetting($entityType))
		{
			return [];
		}

		$namesByCategory = [];
		$canonicalNamesByCategory = $this->availability->getUnavailableFieldNamesByCategories(
			$entityType,
			$this->resolveScope($entityType, $categoryIds),
			$readerId,
		);
		foreach ($canonicalNamesByCategory as $categoryId => $canonicalNames)
		{
			$namesByCategory[$categoryId] = $this->translate(
				$entityType,
				$this->withComposites($entityType, $canonicalNames),
				$dictionary,
			);
		}

		return $namesByCategory;
	}

	/**
	 * @param int[]|null $categoryIds
	 */
	public function isUnavailable(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		string $canonicalName,
	): bool
	{
		return in_array(
			$canonicalName,
			$this->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::Canonical),
			true,
		);
	}

	/**
	 * What the form of the setting of a field shows about the listed fields: the addressees of a field
	 * (DTO-01), the mark the product classified it with, and the pipeline the record in force belongs
	 * to (DTO-02), together with whether the entity type has the level to choose at all (API-70). A card
	 * of a contact or a company naming no category is about the default one. The answer belongs in `data`
	 * of the descriptor of the field, under the keys the configurators of a user field already read.
	 *
	 * A name of any layer CRM speaks is accepted and answered under the spelling it arrived in, so a
	 * card holding names of the old dictionary puts the projection back where it took the name from. A
	 * composite field of the card (the client, the company of a contact, the revenue of a company) is
	 * answered as well, for all of its parts at once ({@see self::combinedConfig()}).
	 *
	 * Absent from the answer means "no item in the form", and three things lead to it: the switch of the
	 * feature is off, the current user is not an administrator of this pipeline, or the product does not
	 * let the field be configured. The projection carries access codes, so the right is asked here
	 * rather than left to the caller: the form is assembled by two different surfaces, and a right
	 * checked in each of them is a right one of them ends up not checking.
	 *
	 * The whole set is served by one read of the storage. Calling this once per field is forbidden for
	 * the same reason it is for the reading methods above (rule 6).
	 *
	 * @param string[] $fieldNames
	 * @return array<string, array{
	 *     visibilityConfigs: array{accessCodes: array<string, array{id: string, name: string}>},
	 *     availabilityMark: string,
	 *     availabilityWarning: string,
	 *     availabilityScope: array{
	 *         level: string,
	 *         categoryId: int|null,
	 *         categoryTitle: string,
	 *         inheritedFromAll: bool,
	 *         hasOtherCategoryExceptions: bool,
	 *         hasLevelAll: bool,
	 *     },
	 * }>
	 */
	public function settingsProjections(EntityType $entityType, ?int $categoryId, array $fieldNames): array
	{
		if ($fieldNames === [] || !$this->feature()->isAvailabilityEnabled())
		{
			return [];
		}

		if (!Container::getInstance()->getUserPermissions()->isAdminForEntity($entityType->getId(), $categoryId))
		{
			return [];
		}

		$targetsByField = $this->configurableNames($entityType, $fieldNames);
		if ($targetsByField === [])
		{
			return [];
		}

		$uniqueNames = array_values(array_unique(array_merge(...array_values($targetsByField))));
		$configs = $this->availability->getVisibilityConfigs($entityType, $categoryId, $uniqueNames);
		$hasLevelAll = AvailabilityLevel::hasLevelAll($entityType);
		// Without the level the categories are independent, so the records of the others tell the form of
		// this one nothing, and they are not read at all.
		$categoryIdsWithOwnRecords = $hasLevelAll
			? $this->availability->getCategoryIdsWithOwnRecords(
				$entityType,
				$uniqueNames,
				$this->allCategoryIds($entityType),
			)
			: []
		;
		$scopeCategoryId = AvailabilityLevel::addressedCategoryId($entityType, $categoryId);
		$categoryTitle = $this->categoryTitle($entityType, $scopeCategoryId);

		$projections = [];
		foreach ($targetsByField as $fieldName => $targets)
		{
			[$mark, $warning] = $this->markOf($entityType, $targets);
			$ownRecords = [];
			foreach ($targets as $target)
			{
				$ownRecords = [...$ownRecords, ...($categoryIdsWithOwnRecords[$target] ?? [])];
			}

			$projections[$fieldName] = [
				'visibilityConfigs' => self::combinedConfig($configs, $targets),
				'availabilityMark' => $mark,
				'availabilityWarning' => $warning,
				'availabilityScope' => $hasLevelAll
					? $this->availabilityScope($categoryId, $categoryTitle, array_values(array_unique($ownRecords)))
					: $this->categoryOnlyScope($scopeCategoryId, $categoryTitle)
				,
			];
		}

		return $projections;
	}

	/**
	 * The fields of the registry a setting made on a field of the card is written to - the one rule the
	 * form is assembled by and the guard of the write checks by (SystemFieldGuard).
	 *
	 * A field the product lets configure is addressed by itself. A composite block of the card
	 * ({@see CompositeFieldRegistry::getCardBlockParts()}) has no setting of its own - the client is not a
	 * field of the registry, and the utm tags are a container never configurable on its own - so it stands
	 * for all of its parts: hiding any part already hides the whole. Anything else is addressed by the field
	 * it names, and a name of no field answers with an empty list.
	 *
	 * @return list<string>
	 */
	public static function settingTargets(
		EntityType $entityType,
		string $fieldName,
		FieldNameMap $fieldNameMap,
		SystemFieldRegistry $registry,
		CompositeFieldRegistry $composites,
	): array
	{
		$canonicalName = $fieldNameMap->toCanonical($entityType, $fieldName);
		if ($canonicalName !== null && $registry->isAvailabilityConfigurable($entityType, $canonicalName))
		{
			return [$canonicalName];
		}

		$parts = array_values(array_unique($composites->getCardBlockParts($entityType, $fieldName)));
		if ($parts !== [])
		{
			return $parts;
		}

		return $canonicalName !== null ? [$canonicalName] : [];
	}

	/**
	 * The addressees the form shows for a field of the card, given the fields of the registry it is
	 * written to ({@see SystemFieldGuard::DATA_KEY_CANONICAL_NAMES}). The controller of the write answers by
	 * the same assembly, so the form opened again without a reload shows what a reload would.
	 *
	 * @param list<string> $canonicalNames
	 * @return array{accessCodes: array<string, array{id: string, name: string}>}
	 */
	public function visibilityConfig(EntityType $entityType, ?int $categoryId, array $canonicalNames): array
	{
		return self::combinedConfig(
			$this->availability->getVisibilityConfigs($entityType, $categoryId, $canonicalNames),
			$canonicalNames,
		);
	}

	/**
	 * One set of addressees for the fields a setting of the card is written to. A field of its own is
	 * answered with its set as it is. A composite is written to all of its parts at once, so after a
	 * write from the form the parts agree and the set is theirs.
	 *
	 * The parts may disagree all the same - a part was configured on its own through another surface. The
	 * composite is closed to a reader as soon as any part is, so whoever the form shows has to see every
	 * restricted part: the addressees common to all the restricted parts. Where they have none in common,
	 * the set of the first restricted part is shown rather than an empty one, because an empty set is the
	 * form's spelling of "open to everyone" and the composite is not. A part with no setting restricts
	 * nobody and takes no part in the choice. Saving the form writes the set it shows to every part, which
	 * makes them agree again.
	 *
	 * @param array<string, array{accessCodes: array<string, mixed>}> $configs by canonical name
	 * @param list<string> $canonicalNames
	 * @return array{accessCodes: array<string, mixed>}
	 */
	private static function combinedConfig(array $configs, array $canonicalNames): array
	{
		$restricted = [];
		foreach ($canonicalNames as $canonicalName)
		{
			$accessCodes = $configs[$canonicalName]['accessCodes'] ?? [];
			if ($accessCodes !== [])
			{
				$restricted[] = $accessCodes;
			}
		}

		if ($restricted === [])
		{
			return ['accessCodes' => []];
		}

		$common = count($restricted) === 1 ? $restricted[0] : array_intersect_key(...$restricted);

		return ['accessCodes' => $common !== [] ? $common : $restricted[0]];
	}

	/**
	 * The mark and the warning of a field of the card. The parts of a composite carry one phrase in the
	 * registry, so the first part that has a warning speaks for the whole; without one the mark of the
	 * first part is the answer.
	 *
	 * @param list<string> $canonicalNames
	 * @return array{string, string}
	 */
	private function markOf(EntityType $entityType, array $canonicalNames): array
	{
		foreach ($canonicalNames as $canonicalName)
		{
			$warning = (string)$this->registry->getWarning($entityType, $canonicalName);
			if ($warning !== '')
			{
				return [(string)$this->registry->getMark($entityType, $canonicalName)?->value, $warning];
			}
		}

		return [(string)$this->registry->getMark($entityType, $canonicalNames[0])?->value, ''];
	}

	/**
	 * The fields of the request the product lets an administrator configure, keyed by the spelling they
	 * arrived in, with the fields of the registry each of them is written to. A field the registry knows
	 * nothing about and a field marked "never configurable" are one answer here, the way the registry
	 * itself has it. A composite field of the card is offered only when every part of it may be
	 * configured: a write reaches all the parts, and a part the product keeps open cannot be closed through
	 * the composite it belongs to.
	 *
	 * @param string[] $fieldNames
	 * @return array<string, list<string>> field name as given => canonical names it is written to
	 */
	private function configurableNames(EntityType $entityType, array $fieldNames): array
	{
		$targetsByField = [];
		foreach ($fieldNames as $fieldName)
		{
			$fieldName = (string)$fieldName;
			$targets = self::settingTargets(
				$entityType,
				$fieldName,
				$this->fieldNameMap,
				$this->registry,
				$this->composites,
			);
			if ($targets === [])
			{
				continue;
			}

			foreach ($targets as $canonicalName)
			{
				if (!$this->registry->isAvailabilityConfigurable($entityType, $canonicalName))
				{
					continue 2;
				}
			}

			$targetsByField[$fieldName] = $targets;
		}

		return $targetsByField;
	}

	/**
	 * The pipeline the record in force belongs to (DTO-02). The level is derived from the records and is
	 * never a stored flag: a pipeline holding a record of its own is ruled by it, and one holding none
	 * inherits the level - which is not the same as the field being open to everyone.
	 *
	 * @param int[] $categoryIdsWithOwnRecords
	 * @return array{
	 *     level: string,
	 *     categoryId: int|null,
	 *     categoryTitle: string,
	 *     inheritedFromAll: bool,
	 *     hasOtherCategoryExceptions: bool,
	 *     hasLevelAll: bool,
	 * }
	 */
	private function availabilityScope(
		?int $categoryId,
		string $categoryTitle,
		array $categoryIdsWithOwnRecords,
	): array
	{
		$hasOwnRecord = $categoryId !== null && in_array($categoryId, $categoryIdsWithOwnRecords, true);
		$hasLevelRecord = in_array(AvailabilityRule::CATEGORY_ID_ALL, $categoryIdsWithOwnRecords, true);
		$otherCategoryIds = array_diff(
			$categoryIdsWithOwnRecords,
			[$categoryId ?? AvailabilityRule::CATEGORY_ID_ALL, AvailabilityRule::CATEGORY_ID_ALL],
		);

		return [
			'level' => $hasOwnRecord ? self::SCOPE_LEVEL_CATEGORY : self::SCOPE_LEVEL_ALL,
			'categoryId' => $categoryId,
			'categoryTitle' => $categoryTitle,
			'inheritedFromAll' => $categoryId !== null && !$hasOwnRecord && $hasLevelRecord,
			'hasOtherCategoryExceptions' => $otherCategoryIds !== [],
			'hasLevelAll' => true,
		];
	}

	/**
	 * The same answer for an entity type without the level (ALG-70): the setting always belongs to the
	 * category of the card, which inherits nothing and is an exception to nothing.
	 *
	 * @return array{
	 *     level: string,
	 *     categoryId: int,
	 *     categoryTitle: string,
	 *     inheritedFromAll: bool,
	 *     hasOtherCategoryExceptions: bool,
	 *     hasLevelAll: bool,
	 * }
	 */
	private function categoryOnlyScope(int $categoryId, string $categoryTitle): array
	{
		return [
			'level' => self::SCOPE_LEVEL_CATEGORY,
			'categoryId' => $categoryId,
			'categoryTitle' => $categoryTitle,
			'inheritedFromAll' => false,
			'hasOtherCategoryExceptions' => false,
			'hasLevelAll' => false,
		];
	}

	/**
	 * The title of the pipeline of the context, and an empty text where there is none to show: an entity
	 * type without pipelines, a pipeline that is already gone, or a title whose phrase has not been
	 * translated yet. The form shows the title next to the setting, so a missing phrase has to leave the
	 * setting working instead of taking the item down with it.
	 */
	private function categoryTitle(EntityType $entityType, ?int $categoryId): string
	{
		if ($categoryId === null)
		{
			return '';
		}

		$factory = Container::getInstance()->getFactory($entityType->getId());
		if ($factory === null || !$factory->isCategoriesSupported())
		{
			return '';
		}

		return (string)$factory->getCategory($categoryId)?->getName();
	}

	/**
	 * A fresh switch when none was given: an instance kept for the whole process answers with the value
	 * it memoized first, so a walk over the states of the switch would never see the next one.
	 */
	private function feature(): SystemFieldFeature
	{
		return $this->feature ?? new SystemFieldFeature();
	}

	/**
	 * The pipelines a read is made for. `null` is every pipeline of the entity type, and an empty set is
	 * the level "all pipelines" itself.
	 *
	 * An entity type without the level (ALG-70) has nothing to fall back to, so an unknown category, an
	 * empty set and the level named among the categories all mean every category of the type: a doubt
	 * about the category goes the way of hiding, and the level never reaches the service of the rules.
	 *
	 * @param int[]|null $categoryIds
	 * @return int[]
	 */
	private function resolveScope(EntityType $entityType, ?array $categoryIds): array
	{
		if (AvailabilityLevel::hasLevelAll($entityType))
		{
			$scope = $categoryIds ?? $this->allCategoryIds($entityType);

			return $scope === [] ? [AvailabilityRule::CATEGORY_ID_ALL] : $scope;
		}

		if ($categoryIds === null || $categoryIds === [])
		{
			return $this->allCategoryIds($entityType);
		}

		$categoryIds = array_map('intval', $categoryIds);
		if (!in_array(AvailabilityRule::CATEGORY_ID_ALL, $categoryIds, true))
		{
			return $categoryIds;
		}

		return array_values(array_unique(array_merge(
			array_diff($categoryIds, [AvailabilityRule::CATEGORY_ID_ALL]),
			$this->allCategoryIds($entityType),
		)));
	}

	/**
	 * Every pipeline of the entity type, and where there is none to list, what a request naming no
	 * pipeline addresses: the level "all pipelines", or the default category of an entity type without
	 * the level. A pipeline of its own always inherits the level, so the level does not have to be asked
	 * for alongside the pipelines.
	 *
	 * @return int[]
	 */
	private function allCategoryIds(EntityType $entityType): array
	{
		$fallback = [AvailabilityLevel::resolveCategoryId($entityType, null)];
		$factory = Container::getInstance()->getFactory($entityType->getId());
		if ($factory === null || !$factory->isCategoriesSupported())
		{
			return $fallback;
		}

		$categoryIds = [];
		foreach ($factory->getCategories() as $category)
		{
			$categoryIds[] = $category->getId();
		}

		return $categoryIds === [] ? $fallback : $categoryIds;
	}

	/**
	 * The hidden fields plus the composite fields any of them is a part of - hiding a part hides the
	 * whole (API-04).
	 *
	 * {@see CompositeFieldRegistry::expandUnavailable()} answers with the names of every layer at once,
	 * and those cannot be told apart by their shape: a key of a tile of a kanban is spelled the way a key
	 * of REST v3 is, and `name` means the title of a lead on a tile and its first name in REST v3. So the
	 * composites are picked out of that answer by the one thing that marks them - a composite is the only
	 * name that has parts - and the translation below stays the single place a dictionary is chosen in.
	 *
	 * @param list<string> $canonicalNames
	 * @return list<string>
	 */
	private function withComposites(EntityType $entityType, array $canonicalNames): array
	{
		if ($canonicalNames === [])
		{
			return [];
		}

		$expanded = array_fill_keys($canonicalNames, true);
		foreach ($this->composites->expandUnavailable($entityType, $canonicalNames) as $name)
		{
			if ($this->composites->getParts($entityType, $name) !== [])
			{
				$expanded[$name] = true;
			}
		}

		return array_keys($expanded);
	}

	/**
	 * @param list<string> $canonicalNames
	 * @return list<string>
	 */
	private function translate(EntityType $entityType, array $canonicalNames, NameDictionary $dictionary): array
	{
		$names = [];
		foreach ($canonicalNames as $canonicalName)
		{
			foreach ($this->namesOfDictionary($entityType, $canonicalName, $dictionary) as $name)
			{
				$names[$name] = true;
			}
		}

		return array_keys($names);
	}

	/**
	 * The names one field answers to in one dictionary.
	 *
	 * Five of the six are read from the registry of the derived views, which keeps a layer per dictionary
	 * and is also where a block owning names of its own adds them (the types of a multifield, say). Only
	 * the legacy dictionary is assembled here: the entity-specific name comes from the map of names, and
	 * the fields of a filter join it because the filter is the surface that speaks that dictionary. A
	 * field the registry knows nothing about is left with the name it is addressed by, which is what the
	 * old surfaces show it under.
	 *
	 * @return list<string>
	 */
	private function namesOfDictionary(
		EntityType $entityType,
		string $canonicalName,
		NameDictionary $dictionary,
	): array
	{
		$derivedNames = $this->composites->getDerivedNames($entityType, $canonicalName);

		return match ($dictionary)
		{
			NameDictionary::Canonical => [$canonicalName],
			NameDictionary::Legacy => array_values(array_unique([
				$this->fieldNameMap->toLegacy($entityType, $canonicalName) ?? $canonicalName,
				...$derivedNames->filterFields,
			])),
			NameDictionary::RestV3 => $derivedNames->restV3Keys,
			NameDictionary::Rest20 => $derivedNames->rest20Keys,
			NameDictionary::GridColumn => $derivedNames->gridColumns,
			NameDictionary::Export => $derivedNames->exportColumns,
		};
	}
}
