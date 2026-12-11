<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AccessCodePrefix;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Integration\HumanResources\DepartmentAccessCodeResolver;
use Bitrix\Crm\V2\Internal\Integration\Socialnetwork\AccessCodeNameResolver;
use Bitrix\Crm\V2\Internal\Model\SystemField\FieldAvailabilityTable;
use Bitrix\Crm\V2\Internal\Repository\SystemField\AvailabilityRepositoryInterface;
use Bitrix\Crm\V2\Internal\Repository\SystemField\RuledEntityTypesRepositoryInterface;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\Access\Permission\PermissionDictionary;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\UserField\Access\Model\UserModel;

/**
 * Answers which system fields of an entity are closed to a reader, and hands the form of the settings
 * the addressees of one field.
 *
 * The answer is built out of two slices that must not be mixed. The general one - whether the entity
 * type carries any setting at all, and which fields the settings address - belongs to the portal and
 * not to the reader, so it is shared between readers and cached. The addressed one is the set of
 * access codes of the reader, a short query the platform already memoizes. The fields closed to the
 * reader are the difference: a configured field whose addressees the reader is not among. Nothing
 * reader-specific ever reaches the shared cache.
 *
 * A portal that configured nothing ends on the general slice: the empty answer is cached like any
 * other, and not a single query is made on behalf of the reader.
 *
 * Take the service from the service locator - one instance serves the request. The answers of the
 * request live in the memory of the process and {@see self::reset()} drops them; a write handler and
 * the switch of the feature call it, without which a setting saved and read back inside one request
 * would answer with the value it had before the save.
 *
 * Rule of use: ask once per surface and reuse the answer. Calling it inside a loop over fields, over
 * stages, over the rows of a list or over the columns of a grid is forbidden - the whole point of the
 * shape of these methods is that a surface showing many pipelines asks once
 * ({@see self::getUnavailableFieldNamesByCategories()}), not once per pipeline.
 *
 * @internal
 */
final class AvailabilityService
{
	private const CACHE_TTL = 86400;
	private const CACHE_KEY_HAS_RULE = 'crm_system_field_availability_has_rule_';
	private const CACHE_KEY_RULES = 'crm_system_field_availability_rules_';
	private const CACHE_KEY_RULED_TYPES = 'crm_system_field_availability_ruled_types';

	/**
	 * The cached answer travels inside an envelope so that "nothing is configured here" survives the
	 * round trip: {@see ManagedCache::get()} reports a miss with false, and an answer that is itself
	 * false or empty must not be read as one.
	 */
	private const CACHE_PAYLOAD_KEY = 'payload';

	/** @var array<int, bool> entityTypeId => the entity type has at least one rule */
	private static array $hasRuleMemory = [];

	/** @var array<int, array<int, array<string, string[]>>> entityTypeId => categoryId => canonicalName => codes */
	private static array $rulesMemory = [];

	/** Grows every time the memory is dropped: an answer derived from the memory is keyed by it. */
	private static int $memoryGeneration = 0;

	private readonly AvailabilityRepositoryInterface $repository;
	private readonly ?SystemFieldFeature $feature;
	private readonly ManagedCache $cache;
	private readonly SystemFieldRegistry $registry;

	public function __construct(
		?AvailabilityRepositoryInterface $repository = null,
		?SystemFieldFeature $feature = null,
		?ManagedCache $cache = null,
		?SystemFieldRegistry $registry = null,
	)
	{
		$this->repository = $repository
			?? ServiceLocator::getInstance()->get(AvailabilityRepositoryInterface::class);
		$this->feature = $feature;
		$this->cache = $cache ?? Application::getInstance()->getManagedCache();
		$this->registry = $registry ?? ServiceLocator::getInstance()->get(SystemFieldRegistry::class);
	}

	/**
	 * Whether the mechanism works on this portal. Asked at the entrance of every read: switched off, the
	 * service answers "everything is available" without touching the storage.
	 *
	 * This is also the single place the tariff is asked, and in the first iteration it grants the
	 * mechanism to every portal. A tariff limits what an administrator may configure and not what a
	 * reader sees: rules already stored keep being applied.
	 */
	public function isEnabled(): bool
	{
		// A fresh switch when none was given: an instance kept for the whole process answers with the
		// value it memoized first, and a walk over the states of the switch would never see the next one.
		$feature = $this->feature ?? new SystemFieldFeature();

		return $feature->isAvailabilityEnabled();
	}

	/**
	 * The general slice: whether the entity type carries any setting at all. `false` means no query will
	 * be made on behalf of a reader - it is what makes a portal that configured nothing free.
	 */
	public function hasAnySetting(EntityType $entityType): bool
	{
		if (!$this->isEnabled())
		{
			return false;
		}

		$entityTypeId = $entityType->getId();
		if (array_key_exists($entityTypeId, self::$hasRuleMemory))
		{
			return self::$hasRuleMemory[$entityTypeId];
		}

		$cached = $this->readFromCache(self::CACHE_KEY_HAS_RULE . $entityTypeId);
		if (is_bool($cached))
		{
			return self::$hasRuleMemory[$entityTypeId] = $cached;
		}

		$hasRule = $this->repository->hasAnyRule($entityType);
		$this->writeToCache(self::CACHE_KEY_HAS_RULE . $entityTypeId, $hasRule);

		return self::$hasRuleMemory[$entityTypeId] = $hasRule;
	}

	/**
	 * The general slice for a surface of many entity types - a list of entries about records of any of them:
	 * which of the listed types carry any setting. What the memory does not know is answered by one shared
	 * answer about every type of the portal, read by one query, so the cost does not grow with the number of
	 * the types; a storage unable to answer so is asked type by type ({@see self::hasAnySetting()}).
	 *
	 * @param int[] $entityTypeIds
	 * @return list<int>
	 */
	public function entityTypeIdsWithAnySetting(array $entityTypeIds): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		$entityTypeIds = array_values(array_unique(array_filter(
			array_map('intval', $entityTypeIds),
			static fn (int $entityTypeId): bool => EntityType::isValid($entityTypeId),
		)));

		$unknown = array_values(array_filter(
			$entityTypeIds,
			static fn (int $entityTypeId): bool => !array_key_exists($entityTypeId, self::$hasRuleMemory),
		));
		if ($unknown !== [])
		{
			$this->rememberWhichHaveRules($unknown);
		}

		return array_values(array_filter(
			$entityTypeIds,
			static fn (int $entityTypeId): bool => self::$hasRuleMemory[$entityTypeId] ?? false,
		));
	}

	/**
	 * @param list<int> $entityTypeIds
	 */
	private function rememberWhichHaveRules(array $entityTypeIds): void
	{
		// An answer about all the types at once is no part of the contract of the storage.
		if (!$this->repository instanceof RuledEntityTypesRepositoryInterface)
		{
			foreach ($entityTypeIds as $entityTypeId)
			{
				$this->hasAnySetting(EntityType::fromId($entityTypeId));
			}

			return;
		}

		$ruledTypeIds = $this->readFromCache(self::CACHE_KEY_RULED_TYPES);
		if (!is_array($ruledTypeIds))
		{
			$ruledTypeIds = $this->repository->getEntityTypeIdsWithRules();
			$this->writeToCache(self::CACHE_KEY_RULED_TYPES, $ruledTypeIds);
		}

		$ruledTypeIds = array_fill_keys(array_map('intval', $ruledTypeIds), true);
		foreach ($entityTypeIds as $entityTypeId)
		{
			self::$hasRuleMemory[$entityTypeId] = isset($ruledTypeIds[$entityTypeId]);
		}
	}

	/**
	 * Canonical names of the fields the reader may not see in this pipeline. `null` in $categoryId asks
	 * for the level "all pipelines" itself, and for the default category of an entity type without the
	 * level ({@see AvailabilityLevel}). An empty array means every field is available.
	 *
	 * @return string[]
	 */
	public function getUnavailableFieldNames(EntityType $entityType, ?int $categoryId, int $readerId): array
	{
		$resolvedCategoryId = AvailabilityLevel::resolveCategoryId($entityType, $categoryId);
		$namesByCategory = $this->getUnavailableFieldNamesByCategories(
			$entityType,
			[$resolvedCategoryId],
			$readerId,
		);

		return $namesByCategory[$resolvedCategoryId] ?? [];
	}

	/**
	 * The union of the restrictions of the listed pipelines (ALG-01, step 5): a field is unavailable when
	 * it is unavailable in at least one of them. For a surface whose rows belong to different pipelines
	 * take {@see self::getUnavailableFieldNamesByCategories()} instead and cut the values by the pipeline
	 * of the row: the union would hide more than that surface has to.
	 *
	 * @param int[] $categoryIds
	 * @return string[]
	 */
	public function getUnavailableFieldNamesForCategories(
		EntityType $entityType,
		array $categoryIds,
		int $readerId,
	): array
	{
		$names = [];
		foreach ($this->getUnavailableFieldNamesByCategories($entityType, $categoryIds, $readerId) as $categoryNames)
		{
			foreach ($categoryNames as $name)
			{
				$names[$name] = true;
			}
		}

		return array_keys($names);
	}

	/**
	 * The restrictions of every listed pipeline in one query: pipeline id => canonical names closed to
	 * the reader. Every pipeline that was asked for is present in the answer, with an empty list when
	 * nothing is closed there.
	 *
	 * A reader without an identifier - `0`, what the context of an agent, of a hit without a session or of a
	 * call without a user carries - is addressed by no setting and released by no exemption, so every
	 * configured field is closed to it.
	 *
	 * @param int[] $categoryIds
	 * @return array<int, string[]>
	 */
	public function getUnavailableFieldNamesByCategories(
		EntityType $entityType,
		array $categoryIds,
		int $readerId,
	): array
	{
		$categoryIds = $this->normalizeCategoryIds($entityType, $categoryIds);
		$result = array_fill_keys($categoryIds, []);

		if ($categoryIds === [] || !$this->hasAnySetting($entityType) || $this->isExemptFromHiding($readerId))
		{
			return $result;
		}

		$rulesByCategory = $this->getRules($entityType, $categoryIds);
		$readerAccessCodes = array_flip($this->getAccessCodesOfReader($readerId));

		foreach ($categoryIds as $categoryId)
		{
			foreach ($this->getEffectiveRule($entityType, $rulesByCategory, $categoryId) as $fieldName => $accessCodes)
			{
				if (!$this->isAddressed($accessCodes, $readerAccessCodes))
				{
					$result[$categoryId][] = $fieldName;
				}
			}
		}

		return $result;
	}

	/**
	 * Reads the rules of the pipelines a surface is about to cut rows of, in one query, before the rows are cut one
	 * by one: a pipeline first met by a row of its own goes to the storage by itself, and twenty rows of twenty
	 * pipelines would read the rules twenty times on a cold cache. The rules are remembered here, so every answer
	 * about those pipelines afterwards - the fields, the types of a multifield, the clients - is given without a read.
	 *
	 * Nothing is read with the switch off, for an entity type nobody configured, for a reader nothing is hidden from
	 * and for fewer than two pipelines, which the first row reads at the same cost. A value that names no pipeline
	 * (`null`, a row without one) is passed over; `null` for the whole list asks for every pipeline of the entity type,
	 * for a surface that does not know the pipelines of its rows before it cuts them.
	 *
	 * @param array<int|string|null>|null $categoryIds
	 */
	public function readRulesOfPipelines(EntityType $entityType, ?array $categoryIds, int $readerId): void
	{
		if (
			($categoryIds !== null && count(array_unique(array_filter($categoryIds, 'is_numeric'))) < 2)
			|| !$this->isEnabled()
			|| !$this->hasAnySetting($entityType)
			|| $this->isExemptFromHiding($readerId)
		)
		{
			return;
		}

		$categoryIds = $this->normalizeCategoryIds(
			$entityType,
			array_filter($categoryIds ?? self::categoryIdsOf($entityType), 'is_numeric'),
		);
		if (count($categoryIds) > 1)
		{
			$this->getRules($entityType, $categoryIds);
		}
	}

	/**
	 * @return list<int>
	 */
	private static function categoryIdsOf(EntityType $entityType): array
	{
		$factory = Container::getInstance()->getFactory($entityType->getId());
		if ($factory === null || !$factory->isCategoriesSupported())
		{
			return [];
		}

		return array_map(static fn ($category): int => (int)$category->getId(), $factory->getCategories());
	}

	/**
	 * The settings of fields in the shape the form of the settings already reads (DTO-01): the
	 * addressees under `visibilityConfigs.accessCodes`, the way
	 * `BX.Crm.EntityFieldVisibilityConfigurator` takes them - for several fields at once, because the form
	 * lists the fields of a card rather than asking about one.
	 *
	 * An empty list of addressees means "the field is not configured here" - that is how the configurator
	 * tells its own state - so the service code standing for a lifted restriction never reaches it.
	 *
	 * The projection carries access codes, so it is built only while the form of the settings is
	 * assembled and only for someone allowed to configure the field; answering for that right belongs to
	 * the caller. The projection a reader gets with the schema of a card carries no access codes at all.
	 *
	 * Every name that was asked for is a key of the answer, with an empty list of addressees where the
	 * field carries no setting here. The names of the addressees are resolved once for the whole set:
	 * asked field by field, one form would go to the structure of the company as many times as it shows
	 * configured fields.
	 *
	 * @param string[] $canonicalNames
	 * @return array<string, array{accessCodes: array<string, array{id: string, name: string}>}>
	 */
	public function getVisibilityConfigs(EntityType $entityType, ?int $categoryId, array $canonicalNames): array
	{
		$configs = [];
		foreach ($canonicalNames as $canonicalName)
		{
			$configs[$canonicalName] = ['accessCodes' => []];
		}

		if ($configs === [] || !$this->hasAnySetting($entityType))
		{
			return $configs;
		}

		$resolvedCategoryId = AvailabilityLevel::resolveCategoryId($entityType, $categoryId);
		$effectiveRule = array_intersect_key(
			$this->getEffectiveRule(
				$entityType,
				$this->getRules($entityType, [$resolvedCategoryId]),
				$resolvedCategoryId,
			),
			$configs,
		);

		$names = $this->getAccessCodeNames($this->uniqueAccessCodes($effectiveRule));
		foreach ($effectiveRule as $canonicalName => $accessCodes)
		{
			$configs[$canonicalName] = ['accessCodes' => $this->describeAccessCodes($accessCodes, $names)];
		}

		return $configs;
	}

	/**
	 * Which pipelines hold a record of their own for the listed fields, the level "all pipelines" among
	 * them where the entity type has one. This is the fact the level of a setting is told by (DTO-02): a
	 * pipeline holding a record is ruled by it, a pipeline holding none inherits the level, and a record
	 * in a pipeline the form was not opened in is an exception the administrator has to be told about.
	 *
	 * A record carrying the service access code counts as one: it is what lifts the level for a
	 * pipeline, which is a setting of that pipeline rather than the absence of one.
	 *
	 * The pipelines are named by the caller, so the answer never depends on what the memory of the
	 * service happens to hold from an earlier read; the level is always asked about and needs no
	 * listing.
	 *
	 * @param string[] $canonicalNames
	 * @param int[] $categoryIds
	 * @return array<string, list<int>> canonicalName => pipelines holding a record of their own
	 */
	public function getCategoryIdsWithOwnRecords(
		EntityType $entityType,
		array $canonicalNames,
		array $categoryIds,
	): array
	{
		$categoryIdsByField = [];
		foreach ($canonicalNames as $canonicalName)
		{
			$categoryIdsByField[$canonicalName] = [];
		}

		if ($categoryIdsByField === [] || !$this->hasAnySetting($entityType))
		{
			return $categoryIdsByField;
		}

		if (AvailabilityLevel::hasLevelAll($entityType))
		{
			$categoryIds[] = AvailabilityRule::CATEGORY_ID_ALL;
		}
		$scope = $this->normalizeCategoryIds($entityType, $categoryIds);
		$rulesByCategory = $this->getRules($entityType, $scope);

		foreach ($scope as $categoryId)
		{
			foreach ($rulesByCategory[$categoryId] ?? [] as $canonicalName => $accessCodes)
			{
				if ($accessCodes !== [] && array_key_exists($canonicalName, $categoryIdsByField))
				{
					$categoryIdsByField[$canonicalName][] = $categoryId;
				}
			}
		}

		return $categoryIdsByField;
	}

	/**
	 * Drops what the service remembers, for one entity type or for all of them, and the answers shared
	 * with the requests that follow. A handler of a write command and the switch of the feature call it:
	 * without that, a setting saved and read back inside one request would answer with the value it had
	 * before the save, and a machine walking the states of the switches would be green for the wrong
	 * reason.
	 */
	public function reset(?EntityType $entityType = null): void
	{
		$this->forgetMemory($entityType);

		// The shared answers are purged by the model on every write, so this is not what a caller comes
		// here for. It matters for a rolled back transaction: the rows are gone while the answer built
		// from them is not, and a reset that stopped at the memory of the request would let those rows
		// answer the next reader.
		FieldAvailabilityTable::cleanCache();
	}

	/**
	 * The generation of the memory of the process: an answer a caller derives from this service and keeps
	 * beyond one surface is keyed by it, so that it is dropped together with the memory it came from.
	 */
	public static function memoryGeneration(): int
	{
		return self::$memoryGeneration;
	}

	/**
	 * Drops the memory of the process alone, for a caller whose own write has already emptied the shared
	 * answers: every write through the model ends in `cleanCache()` of the table, and the answers of this
	 * service live in the directory that empties. Repeating it here would empty the same directory a
	 * second time - and a deleted entity type reaches this once per pipeline of it.
	 */
	public function forgetMemory(?EntityType $entityType = null): void
	{
		self::$memoryGeneration++;

		if ($entityType === null)
		{
			self::$hasRuleMemory = [];
			self::$rulesMemory = [];

			return;
		}

		$entityTypeId = $entityType->getId();
		unset(self::$hasRuleMemory[$entityTypeId], self::$rulesMemory[$entityTypeId]);
	}

	/**
	 * The rules of the listed pipelines and of the level they inherit, if the entity type has one, grouped
	 * for the assembly of the effective rule. The answer does not depend on the reader, which is why it may
	 * be shared.
	 *
	 * A pipeline is remembered on its own, so that a second surface of the same request - a list of one
	 * pipeline after a grid of many - is answered without going to the storage again. Whatever is left
	 * unknown after the memory and the cache is asked for in one query, however many pipelines that is.
	 *
	 * @param int[] $categoryIds
	 * @return array<int, array<string, string[]>> categoryId => canonicalName => access codes
	 */
	private function getRules(EntityType $entityType, array $categoryIds): array
	{
		$entityTypeId = $entityType->getId();
		$wantedCategoryIds = $categoryIds;
		if (
			AvailabilityLevel::hasLevelAll($entityType)
			&& !in_array(AvailabilityRule::CATEGORY_ID_ALL, $wantedCategoryIds, true)
		)
		{
			$wantedCategoryIds[] = AvailabilityRule::CATEGORY_ID_ALL;
		}

		$knownRules = self::$rulesMemory[$entityTypeId] ?? [];
		$unknownCategoryIds = [];
		foreach ($wantedCategoryIds as $categoryId)
		{
			if (array_key_exists($categoryId, $knownRules))
			{
				continue;
			}

			$cached = $this->readFromCache($this->getRulesCacheKey($entityTypeId, $categoryId));
			if (is_array($cached))
			{
				$knownRules[$categoryId] = $this->withoutUnconfigurableFields($entityType, $cached);

				continue;
			}

			$unknownCategoryIds[] = $categoryId;
		}

		if ($unknownCategoryIds !== [])
		{
			foreach ($this->fetchRules($entityType, $unknownCategoryIds) as $categoryId => $categoryRules)
			{
				$knownRules[$categoryId] = $this->withoutUnconfigurableFields($entityType, $categoryRules);
			}
		}

		self::$rulesMemory[$entityTypeId] = $knownRules;

		return $knownRules;
	}

	/**
	 * @param int[] $categoryIds
	 * @return array<int, array<string, string[]>> categoryId => canonicalName => access codes
	 */
	private function fetchRules(EntityType $entityType, array $categoryIds): array
	{
		$rules = $this->repository->getRules(
			$entityType,
			$categoryIds,
			AvailabilityRule::PERMISSION_ID_VIEW,
		);

		$grouped = array_fill_keys($categoryIds, []);
		foreach ($rules as $rule)
		{
			// The first iteration stores permitting rows only. A value reserved for a forbidding rule is
			// left out rather than read as its opposite.
			if ($rule->value === PermissionDictionary::VALUE_YES)
			{
				$grouped[$rule->categoryId][$rule->key->canonicalName][] = $rule->accessCode;
			}
		}

		foreach ($grouped as $categoryId => $categoryRules)
		{
			// A pipeline nobody configured is cached as well: it must not be asked about a second time.
			$this->writeToCache($this->getRulesCacheKey($entityType->getId(), $categoryId), $categoryRules);
		}

		return $grouped;
	}

	/**
	 * Leaves out the rules of the fields the classification of the product does not let anybody configure:
	 * a field marked never configurable after its rule had been saved, and a field the registry does not
	 * know at all. The form of the settings does not show such a field, so its rule could be neither seen
	 * nor lifted, and it must not keep hiding the field. The shared cache keeps the rows as they are
	 * stored: the classification is a property of the release, and it is applied on every read.
	 *
	 * @param array<string, string[]> $categoryRules canonicalName => access codes
	 * @return array<string, string[]>
	 */
	private function withoutUnconfigurableFields(EntityType $entityType, array $categoryRules): array
	{
		return array_filter(
			$categoryRules,
			fn(string|int $canonicalName): bool => $this->registry->isAvailabilityConfigurable(
				$entityType,
				(string)$canonicalName,
			),
			ARRAY_FILTER_USE_KEY,
		);
	}

	private function getRulesCacheKey(int $entityTypeId, int $categoryId): string
	{
		return self::CACHE_KEY_RULES . $entityTypeId . '_' . $categoryId;
	}

	/**
	 * ALG-01, steps 1 to 3: a pipeline with rules of its own is ruled by them, a pipeline without them
	 * inherits the level "all pipelines", and a field nobody configured is simply absent from the answer.
	 * A rule carrying the service access code lifts the restriction of that field in that pipeline, and
	 * takes the inherited level away with it. A category of an entity type without the level (ALG-70) is
	 * ruled by its own rules alone.
	 *
	 * @param array<int, array<string, string[]>> $rulesByCategory
	 * @return array<string, string[]> canonicalName => access codes that may see the field
	 */
	private function getEffectiveRule(EntityType $entityType, array $rulesByCategory, int $categoryId): array
	{
		$ownRules = $rulesByCategory[$categoryId] ?? [];
		$inheritsLevel = AvailabilityLevel::hasLevelAll($entityType)
			&& $categoryId !== AvailabilityRule::CATEGORY_ID_ALL
		;
		$inheritedRules = $inheritsLevel ? ($rulesByCategory[AvailabilityRule::CATEGORY_ID_ALL] ?? []) : [];

		// Union by field name where the rules of the pipeline win: inheritance is per field, not per
		// pipeline, so a pipeline configuring one field keeps inheriting the rest.
		$effectiveRule = $ownRules + $inheritedRules;

		return array_filter(
			$effectiveRule,
			static fn(array $accessCodes): bool => !in_array(
				AvailabilityRule::ACCESS_CODE_ALL,
				$accessCodes,
				true,
			),
		);
	}

	/**
	 * @param string[] $ruleAccessCodes
	 * @param array<string, int> $readerAccessCodes
	 */
	private function isAddressed(array $ruleAccessCodes, array $readerAccessCodes): bool
	{
		foreach ($ruleAccessCodes as $accessCode)
		{
			if (isset($readerAccessCodes[$accessCode]))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Hiding never reaches the administrator of the portal and the administrator of CRM. The right to
	 * configure a field does not put anyone on this list: an employee allowed to set the availability of
	 * fields still lives under the availability set for them.
	 *
	 * A reader without an identifier is not asked about at all: there is nobody whose rights could release
	 * it, and a permission service reading `0` as the current user would release every call made under an
	 * administrator.
	 *
	 * Public for a surface that has to know it before it prepares anything to cut by: asked first, it lets an
	 * administrator pass without a single read.
	 */
	public function isExemptFromHiding(int $readerId): bool
	{
		if (!self::isIdentifiedReader($readerId))
		{
			return false;
		}

		$permissions = Container::getInstance()->getUserPermissions($readerId);

		return $permissions->isAdmin() || $permissions->isCrmAdmin();
	}

	/**
	 * The access codes a setting may address the reader by. A reader without an identifier carries none, so no
	 * setting addresses it - the direction a doubt about the reader has to take: a field opened to such a reader
	 * would be shown to every agent and every call without a user.
	 *
	 * @return string[]
	 */
	private function getAccessCodesOfReader(int $readerId): array
	{
		return self::isIdentifiedReader($readerId) ? UserModel::createFromId($readerId)->getAccessCodes() : [];
	}

	private static function isIdentifiedReader(int $readerId): bool
	{
		return $readerId > 0;
	}

	/**
	 * Keeps what may address a setting: an identifier of a pipeline, which is never negative, and the
	 * level itself where the entity type has one. Anything else negative is a value nobody stores, and
	 * asking the storage about it would only widen the query.
	 *
	 * @param int[] $categoryIds
	 * @return int[]
	 */
	private function normalizeCategoryIds(EntityType $entityType, array $categoryIds): array
	{
		$keepsLevel = AvailabilityLevel::hasLevelAll($entityType);
		$normalized = [];
		foreach ($categoryIds as $categoryId)
		{
			$categoryId = (int)$categoryId;
			if ($categoryId >= 0 || ($keepsLevel && $categoryId === AvailabilityRule::CATEGORY_ID_ALL))
			{
				$normalized[$categoryId] = $categoryId;
			}
		}

		return array_values($normalized);
	}

	/**
	 * The access codes of several fields as one set: the addressees of a card overlap, and an addressee
	 * asked about twice is resolved twice.
	 *
	 * @param array<string, string[]> $accessCodesByField
	 * @return list<string>
	 */
	private function uniqueAccessCodes(array $accessCodesByField): array
	{
		$unique = [];
		foreach ($accessCodesByField as $accessCodes)
		{
			foreach ($accessCodes as $accessCode)
			{
				$unique[$accessCode] = $accessCode;
			}
		}

		return array_values($unique);
	}

	/**
	 * @param string[] $accessCodes
	 * @param array<string, string> $names access code => displayed name
	 * @return array<string, array{id: string, name: string}>
	 */
	private function describeAccessCodes(array $accessCodes, array $names): array
	{
		$described = [];
		foreach ($accessCodes as $accessCode)
		{
			// An addressee whose name cannot be resolved keeps its code as the name. Leaving it out would
			// show the administrator a field open to everyone while it is closed to almost everyone.
			$described[$accessCode] = [
				'id' => $accessCode,
				'name' => $names[$accessCode] ?? $accessCode,
			];
		}

		return $described;
	}

	/**
	 * @param string[] $accessCodes
	 * @return array<string, string> access code => displayed name
	 */
	private function getAccessCodeNames(array $accessCodes): array
	{
		$userIds = [];
		$structureNodeIdByCode = [];
		$intranetDepartmentCodes = [];

		foreach ($accessCodes as $accessCode)
		{
			$prefix = AccessCodePrefix::detect($accessCode);
			$id = $prefix?->idOf($accessCode);
			if ($id === null)
			{
				continue;
			}

			if ($prefix === AccessCodePrefix::USER)
			{
				$userIds[] = $id;
			}
			elseif ($prefix === AccessCodePrefix::INTRANET_DEPARTMENT_RECURSIVE)
			{
				$intranetDepartmentCodes[] = $accessCode;
			}
			elseif ($prefix->isStructureNode())
			{
				$structureNodeIdByCode[$accessCode] = $id;
			}
		}

		return (new AccessCodeNameResolver())->resolveUserNames($userIds)
			+ (new DepartmentAccessCodeResolver())->resolveStructureNodeNames($structureNodeIdByCode)
			+ $this->getIntranetDepartmentNames($intranetDepartmentCodes)
		;
	}

	/**
	 * The names of the departments addressed by an intranet access code (`DR<id>`) - the kind of addressee
	 * a portal that has not moved to the new company structure has nothing but. Without a branch of its own
	 * such an addressee would keep its code for a name, so the form of a portal like that would list every
	 * department of the setting by a number.
	 *
	 * Two sources, and the second is not a duplicate of the first. The structure of the intranet is where
	 * the code comes from and is asked first ({@see AccessCodeNameResolver}); it answers only for a reader
	 * the portal counts as an employee of the intranet, and stops answering at all once the portal has
	 * moved. What it left unnamed is asked of the new structure, which keeps a node per intranet department
	 * and is the only one able to name it afterwards.
	 *
	 * @param string[] $accessCodes
	 * @return array<string, string> access code => displayed name
	 */
	private function getIntranetDepartmentNames(array $accessCodes): array
	{
		if ($accessCodes === [])
		{
			return [];
		}

		$names = (new AccessCodeNameResolver())->resolveIntranetDepartmentNames($accessCodes);
		$unnamed = array_values(array_diff($accessCodes, array_keys($names)));

		return $names + (new DepartmentAccessCodeResolver())->resolveDepartmentNames($unnamed);
	}

	private function readFromCache(string $cacheKey): mixed
	{
		$ttl = $this->getCacheTtl();
		if ($ttl <= 0 || !$this->cache->read($ttl, $cacheKey, $this->getCacheDir()))
		{
			return null;
		}

		$cached = $this->cache->get($cacheKey);

		return is_array($cached) && array_key_exists(self::CACHE_PAYLOAD_KEY, $cached)
			? $cached[self::CACHE_PAYLOAD_KEY]
			: null
		;
	}

	private function writeToCache(string $cacheKey, mixed $value): void
	{
		if ($this->getCacheTtl() > 0)
		{
			$this->cache->set($cacheKey, [self::CACHE_PAYLOAD_KEY => $value]);
		}
	}

	/**
	 * The directory the ORM keeps the cached queries of the table in. The answers of this service live
	 * there deliberately: every write goes through the model, and the model empties that whole directory
	 * ({@see \Bitrix\Main\ORM\Entity::cleanCache()}), so a saved setting can never be served from an
	 * answer built before it - including a write no handler of ours made.
	 */
	private function getCacheDir(): string
	{
		return 'orm_' . FieldAvailabilityTable::getTableName();
	}

	/**
	 * The same ttl the ORM would give a cached query of this table. A portal that switched the cache of
	 * the table off through `cache_flags` gets a zero, and then nothing is cached at all: the model would
	 * not empty the directory either, and the answer would outlive the setting it describes.
	 */
	private function getCacheTtl(): int
	{
		return FieldAvailabilityTable::getEntity()->getCacheTtl(self::CACHE_TTL);
	}
}
