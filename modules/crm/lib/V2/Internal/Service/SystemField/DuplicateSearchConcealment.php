<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Communication\Type as CommunicationType;
use Bitrix\Crm\Integrity\Duplicate;
use Bitrix\Crm\Integrity\DuplicateCommunicationCriterion;
use Bitrix\Crm\Integrity\DuplicateCriterion;
use Bitrix\Crm\Integrity\DuplicateEntity;
use Bitrix\Crm\Integrity\DuplicateVolatileCriterion;
use Bitrix\Crm\Integrity\Volatile\FieldCategory;
use Bitrix\Crm\Integrity\Volatile\TypeInfo;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use CCrmOwnerType;

/**
 * The answer of the search of duplicates a card runs while it is being filled, for the one who fills it.
 *
 * A duplicate found by a value closed to the reader confirms that value to them, so such a record leaves
 * the answer: a record found by a type of a multifield closed in the record, or by a criterion an
 * administrator of the duplicates set up over a field closed in it - the address, the comment, the site.
 * The names of a lead, of a contact and of a company, which the other criteria compare, nobody may hide,
 * nor the requisites, which belong to an entity of their own. The answer also
 * shows the phones and the e-mails of every record it lists, and the closed types are named here for the
 * caller to leave them out; what else it is told of a record - the post, the picture - is cut here.
 *
 * The lists of duplicates are answered by the same rules: a group found by a value closed in the record it
 * is shown by leaves the list, a group being opened loses the records found by a closed value, and what the
 * list tells of the records loses the values closed to the reader.
 *
 * The settings are read once per entity type for all the records of the answer.
 *
 * @internal
 */
final class DuplicateSearchConcealment
{
	private const OWNERS = [CCrmOwnerType::Lead, CCrmOwnerType::Contact, CCrmOwnerType::Company];

	/**
	 * What {@see CCrmOwnerType::PrepareEntityInfoBatch()} tells of a record out of its closable fields:
	 * the key of the info => the fields it is made of. A lead is told nothing out of them: its legend is
	 * made of the parts of its name.
	 */
	private const TOLD_OF_A_RECORD = [
		CCrmOwnerType::Contact => [
			'POST' => ['POST'],
			'IMAGE_FILE_ID' => ['PHOTO'],
			'LEGEND' => ['COMPANY_ID', 'COMPANY_IDS'],
		],
		CCrmOwnerType::Company => [
			'IMAGE_FILE_ID' => ['LOGO'],
			'LEGEND' => ['TYPE_ID', 'INDUSTRY'],
		],
	];

	private readonly SurfaceAvailability $availability;
	private readonly MultifieldAvailability $multifieldAvailability;

	/** @var array<int, array<int, int|null>> entity type => record => pipeline, null for a record not found */
	private array $categoryIdsMemory = [];

	public function __construct(
		?SurfaceAvailability $availability = null,
		?MultifieldAvailability $multifieldAvailability = null,
	)
	{
		$serviceLocator = ServiceLocator::getInstance();

		$this->availability = $availability ?? $serviceLocator->get(SurfaceAvailability::class);
		$this->multifieldAvailability = $multifieldAvailability ?? $serviceLocator->get(MultifieldAvailability::class);
	}

	/**
	 * Removes from the duplicates the records found by a value closed to the reader.
	 *
	 * @param array<int|string, mixed> $duplicates the answer of a checker; anything but a duplicate is passed by
	 * @return array<int, array<int, list<string>>> entity type => record => the types of a multifield closed in it
	 */
	public function conceal(array $duplicates, int $readerId): array
	{
		$idsByType = [];
		foreach ($duplicates as $duplicate)
		{
			foreach ($duplicate instanceof Duplicate ? $duplicate->getEntities() : [] as $entity)
			{
				if ($entity instanceof DuplicateEntity && in_array((int)$entity->getEntityTypeID(), self::OWNERS, true))
				{
					$idsByType[(int)$entity->getEntityTypeID()][(int)$entity->getEntityID()] = true;
				}
			}
		}

		$closedTypeIds = [];
		foreach ($idsByType as $entityTypeId => $ids)
		{
			$closedTypeIds[$entityTypeId] = $this->closedMultifieldTypes($entityTypeId, array_keys($ids), $readerId);
		}
		foreach ($duplicates as $duplicate)
		{
			if (!($duplicate instanceof Duplicate))
			{
				continue;
			}

			$criterion = $duplicate->getCriterion();
			$typeId = self::multifieldTypeOf($criterion);
			$closedNames = $typeId === null ? $this->closedNamesOfAVolatileDuplicate($duplicate, $readerId) : [];
			if ($typeId === null && $closedNames === [])
			{
				continue;
			}

			foreach ($duplicate->getEntities() as $entity)
			{
				if (!($entity instanceof DuplicateEntity))
				{
					continue;
				}

				$entityTypeId = (int)$entity->getEntityTypeID();
				$entityId = (int)$entity->getEntityID();
				$isClosed = $typeId === null
					? isset($closedNames[$entityTypeId][$entityId])
					: in_array($typeId, $closedTypeIds[$entityTypeId][$entityId] ?? [], true)
				;
				if ($isClosed)
				{
					$duplicate->removeEntity($entity);
				}
			}
		}

		return $closedTypeIds;
	}

	/**
	 * The records of a duplicate found by a criterion over a field of a record, set up by an administrator of
	 * the duplicates, that have the field closed to the reader. A duplicate of any other criterion answers
	 * with nothing before the rules are asked.
	 *
	 * @return array<int, array<int, list<string>>> entity type => record => the closed names it is found by
	 */
	private function closedNamesOfAVolatileDuplicate(Duplicate $duplicate, int $readerId): array
	{
		$criterion = $duplicate->getCriterion();
		if (!($criterion instanceof DuplicateVolatileCriterion))
		{
			return [];
		}

		$idsByType = [];
		foreach ($duplicate->getEntities() as $entity)
		{
			$entityTypeId = $entity instanceof DuplicateEntity ? (int)$entity->getEntityTypeID() : 0;
			if (in_array($entityTypeId, self::OWNERS, true))
			{
				$idsByType[$entityTypeId][] = (int)$entity->getEntityID();
			}
		}

		$closed = [];
		foreach ($idsByType as $entityTypeId => $ids)
		{
			$names = self::comparedNames($entityTypeId, (int)$criterion->getIndexTypeID());
			$closed[$entityTypeId] = $names === []
				? []
				: $this->closedNamesOfRecords($entityTypeId, $ids, $names, $readerId)
			;
		}

		return array_filter($closed);
	}

	/**
	 * The groups of a list of duplicates found by a value closed to the reader in the record the group is
	 * shown by: by a type of a multifield or by a criterion over a field of a record, see
	 * {@see self::comparedNames()}. The match of such a group - its summary, the value it compares, the key
	 * the group is opened by - is that very value, and opening it answers with nothing:
	 * {@see self::conceal()} takes out every record found by a closed value. Such a group leaves the list, the
	 * way a record found by a closed value leaves the answer to a card.
	 *
	 * @param array<int|string, array{0: mixed, 1: int}> $matches key => [the criterion, the id of the record]
	 * @return array<int|string, true> the keys of the matches not to be shown
	 */
	public function closedMatches(int $entityTypeId, array $matches, int $readerId): array
	{
		if ($matches === [] || !in_array($entityTypeId, self::OWNERS, true))
		{
			return [];
		}

		$namesByMatch = [];
		foreach ($matches as $key => [$criterion])
		{
			$names = $criterion instanceof DuplicateCriterion
				? self::comparedNames($entityTypeId, (int)$criterion->getIndexTypeID())
				: [];
			if ($names !== [])
			{
				$namesByMatch[$key] = $names;
			}
		}
		if ($namesByMatch === [])
		{
			return [];
		}

		$closedNames = $this->closedNamesOfRecords(
			$entityTypeId,
			array_map(static fn (array $match): int => (int)$match[1], array_intersect_key($matches, $namesByMatch)),
			array_merge(...array_values($namesByMatch)),
			$readerId,
		);
		$closed = [];
		foreach ($namesByMatch as $key => $names)
		{
			if (array_intersect($names, $closedNames[(int)$matches[$key][1]] ?? []) !== [])
			{
				$closed[$key] = true;
			}
		}

		return $closed;
	}

	/**
	 * The types of an index of duplicates whose groups may be closed to the reader: the types comparing a
	 * field closed to them, see {@see self::comparedNames()}.
	 *
	 * A type closed in every pipeline of the entity type closes every group of it, whatever record the group is
	 * shown by, a record whose pipeline is not known included: a list leaves such groups out by its query. A
	 * type closed in some pipelines only closes the groups shown by the records of those, and they are judged
	 * one record at a time by {@see self::closedMatches()}. A type comparing no field anybody may hide is in
	 * neither.
	 *
	 * @param int[] $indexTypeIds
	 * @return array{everywhere: list<int>, somewhere: list<int>}
	 */
	public function closedIndexTypeIds(int $entityTypeId, array $indexTypeIds, int $readerId): array
	{
		$closed = ['everywhere' => [], 'somewhere' => []];
		if ($indexTypeIds === [] || !in_array($entityTypeId, self::OWNERS, true))
		{
			return $closed;
		}

		$byCategory = $this->availability->namesByCategory(
			EntityType::fromId($entityTypeId),
			null,
			$readerId,
			NameDictionary::Canonical,
		);
		if (array_filter($byCategory) === [])
		{
			return $closed;
		}

		foreach (array_unique(array_map('intval', $indexTypeIds)) as $indexTypeId)
		{
			$names = self::comparedNames($entityTypeId, $indexTypeId);
			$closedIn = count(array_filter(
				$byCategory,
				static fn (array $closedNames): bool => array_intersect($names, $closedNames) !== [],
			));
			if ($names === [] || $closedIn === 0)
			{
				continue;
			}

			$closed[$closedIn === count($byCategory) ? 'everywhere' : 'somewhere'][] = $indexTypeId;
		}

		return $closed;
	}

	/**
	 * The names out of the given ones closed to the reader in each of the records, every record by its own
	 * pipeline; a record nothing of them is closed in is absent. The pipelines of the records are read only
	 * while the pipelines close different names out of the given ones, and a record whose pipeline is not
	 * known gets the union: a doubt goes the way of hiding.
	 *
	 * @param int[] $ids
	 * @param string[] $names canonical names
	 * @return array<int, list<string>> record => the closed names
	 */
	private function closedNamesOfRecords(int $entityTypeId, array $ids, array $names, int $readerId): array
	{
		$byCategory = [];
		$namesByCategory = $this->availability->namesByCategory(
			EntityType::fromId($entityTypeId),
			null,
			$readerId,
			NameDictionary::Canonical,
		);
		foreach ($namesByCategory as $categoryId => $closedNames)
		{
			$byCategory[$categoryId] = array_values(array_intersect(array_unique($names), $closedNames));
		}
		$union = array_values(array_unique(array_merge([], ...array_values($byCategory))));
		if ($union === [])
		{
			return [];
		}

		$isTheSameEverywhere = true;
		foreach ($byCategory as $closedNames)
		{
			$isTheSameEverywhere = $isTheSameEverywhere && count($closedNames) === count($union);
		}
		$categoryIds = $isTheSameEverywhere ? [] : $this->categoryIdsOf($entityTypeId, $ids);

		$closed = [];
		foreach (array_unique(array_map('intval', $ids)) as $id)
		{
			$categoryId = $categoryIds[$id] ?? null;
			$closedNames = $categoryId === null ? $union : $byCategory[$categoryId] ?? $union;
			if ($closedNames !== [])
			{
				$closed[$id] = $closedNames;
			}
		}

		return $closed;
	}

	/**
	 * The canonical names of the fields of a record a type of the index of duplicates compares by - the
	 * fields whose closing closes its groups.
	 *
	 * A type of a communication compares a type of a multifield. A type an administrator of the duplicates
	 * set up over a field of a record ({@see DuplicateVolatileCriterion}) compares that field: a field of the
	 * record itself, a type of a multifield, or the address. The legal address of a company is compared too, and
	 * no setting closes it: no card shows it (the decision of 20.10.2026). A field of the
	 * requisites or of their bank details belongs to an entity the setting does not touch, and the other types
	 * compare the names nobody may hide: these compare nothing here.
	 *
	 * @return list<string>
	 */
	private static function comparedNames(int $entityTypeId, int $indexTypeId): array
	{
		$communicationType = (string)DuplicateCommunicationCriterion::resolveTypeByIndexTypeID($indexTypeId);
		if ($communicationType !== '')
		{
			return [self::multifieldTypeOfCommunication($communicationType)];
		}
		if (!DuplicateVolatileCriterion::isSupportedType($indexTypeId))
		{
			return [];
		}

		$typeInfo = TypeInfo::getInstance()->getById($indexTypeId);
		if ($typeInfo === [])
		{
			// The setting of the type is gone while its codes are still there: the field it compared is not
			// known any more, and a doubt goes the way of hiding.
			return self::namesAVolatileTypeMayCompare($entityTypeId);
		}
		$categoryInfo = (array)($typeInfo['CATEGORY_INFO'] ?? []);

		return match ((int)($categoryInfo['categoryId'] ?? FieldCategory::UNDEFINED))
		{
			FieldCategory::ENTITY => [(string)$typeInfo['FIELD_NAME']],
			FieldCategory::MULTI => [(string)($categoryInfo['params']['multiFieldType'] ?? '')],
			FieldCategory::ADDRESS => ['ADDRESS'],
			default => [],
		};
	}

	/**
	 * Every field out of those a setting can close that a type set up over a field of a record of the entity
	 * type may compare: the fields of the record {@see \Bitrix\Crm\Integrity\Volatile\FieldInfo} offers, its
	 * addresses and the types of a multifield it offers.
	 *
	 * @return list<string>
	 */
	private static function namesAVolatileTypeMayCompare(int $entityTypeId): array
	{
		$names = match ($entityTypeId)
		{
			CCrmOwnerType::Lead => ['ADDRESS', 'SOURCE_DESCRIPTION', 'STATUS_DESCRIPTION', 'COMMENTS'],
			CCrmOwnerType::Contact => ['ADDRESS', 'SOURCE_DESCRIPTION', 'COMMENTS'],
			CCrmOwnerType::Company => ['ADDRESS', 'COMMENTS'],
			default => [],
		};
		if ($names === [])
		{
			return [];
		}

		$multifieldTypes = array_diff(
			array_keys(\CCrmFieldMulti::GetEntityTypes()),
			[\CCrmFieldMulti::PHONE, \CCrmFieldMulti::EMAIL, \CCrmFieldMulti::LINK],
		);

		return array_values(array_merge($names, $multifieldTypes));
	}

	/**
	 * Where a search of the records holding a value of a type of a communication may look for the reader.
	 *
	 * A search that answers with a limited number of records and takes the ones found by a closed value out
	 * afterwards would answer with fewer of them while the hidden ones take places of the limit, and the
	 * number would tell the reader there are such records. Looking only where the type is open to the reader,
	 * the search counts the records the reader may be answered with.
	 *
	 * Null when nothing is to be narrowed: an addressee of every setting, the switch off, the type closed
	 * nowhere, an entity type nobody may hide anything of. Otherwise entity type => null for every pipeline
	 * of it, or the pipelines the type is open in; an entity type the type is closed in everywhere is absent,
	 * and an empty scope means nothing is to be looked for. A record of a pipeline the rules do not name is
	 * not looked for: a doubt goes the way of hiding.
	 *
	 * @param int $entityTypeId the entity type asked for, {@see CCrmOwnerType::Undefined} for every client
	 * @return array<int, list<int>|null>|null
	 */
	public function communicationSearchScope(string $communicationType, int $entityTypeId, int $readerId): ?array
	{
		$entityTypeIds = CCrmOwnerType::IsDefined($entityTypeId) ? [$entityTypeId] : self::OWNERS;
		if (array_diff($entityTypeIds, self::OWNERS) !== [])
		{
			return null;
		}

		$typeId = self::multifieldTypeOfCommunication($communicationType);
		$scope = [];
		$isNarrowed = false;
		foreach ($entityTypeIds as $ownerTypeId)
		{
			$byCategory = $this->availability->namesByCategory(
				EntityType::fromId($ownerTypeId),
				null,
				$readerId,
				NameDictionary::Canonical,
			);
			$openCategoryIds = array_keys(array_filter(
				$byCategory,
				static fn (array $closedNames): bool => !in_array($typeId, $closedNames, true),
			));
			if (count($openCategoryIds) === count($byCategory))
			{
				$scope[$ownerTypeId] = null;
				continue;
			}

			$isNarrowed = true;
			if ($openCategoryIds !== [] && Container::getInstance()->getFactory($ownerTypeId)?->isCategoriesSupported())
			{
				$scope[$ownerTypeId] = array_map('intval', $openCategoryIds);
			}
		}

		return $isNarrowed ? $scope : null;
	}

	/**
	 * Whether the number of the records with a value of the type is not to be told to the reader.
	 *
	 * The old list tells that number after a merge and after a mismatch is registered, and it counts every
	 * record holding the value the client sent, whoever may see it: told for a field closed to the reader in
	 * any pipeline, the number would confirm a value the reader picked. An addressee of every setting and the
	 * switch off are answered before anything is read.
	 */
	public function isTheCountClosed(int $entityTypeId, int $indexTypeId, int $readerId): bool
	{
		$closed = $this->closedIndexTypeIds($entityTypeId, [$indexTypeId], $readerId);

		return $closed['everywhere'] !== [] || $closed['somewhere'] !== [];
	}

	/**
	 * Whether the reader may not tell that the records are no duplicates by the criterion.
	 *
	 * Telling it removes the group from the index of the reader once no other record holds the value, and
	 * every record holding it is counted, whoever may see it: a record named by the client with the value
	 * closed to the reader would be confirmed to hold it by the group going away. So the mismatch is not
	 * registered when the field the criterion compares is closed to the reader in the pipeline of any of the
	 * records, a record whose pipeline is not known included, or when the reader may not read any of them - the
	 * pipeline of such a record is not theirs to learn by the answer. The answer depends on the records named
	 * and the rules alone, never on the values. An addressee of every setting and the switch off are answered
	 * before anything is read; otherwise the action reads the permissions and the pipelines of the records once.
	 *
	 * @param int[] $ids
	 */
	public function isTheMismatchClosed(
		int $entityTypeId,
		DuplicateCriterion $criterion,
		array $ids,
		int $readerId,
	): bool
	{
		$closed = $this->closedIndexTypeIds($entityTypeId, [(int)$criterion->getIndexTypeID()], $readerId);
		if ($closed['everywhere'] !== [])
		{
			return true;
		}
		if ($closed['somewhere'] === [])
		{
			return false;
		}

		$ids = array_values(array_unique(array_map('intval', $ids)));
		$permissions = Container::getInstance()->getUserPermissions($readerId)->item();
		foreach ($ids as $id)
		{
			if (!$permissions->canRead($entityTypeId, $id))
			{
				return true;
			}
		}

		return $this->closedMatches(
			$entityTypeId,
			array_combine($ids, array_map(static fn (int $id): array => [$criterion, $id], $ids)),
			$readerId,
		) !== [];
	}

	/**
	 * The types of a multifield closed to the reader in each of the records, every record by its own
	 * pipeline; a record nothing is closed in is absent. A record whose pipeline is not known gets the union:
	 * a doubt goes the way of hiding.
	 *
	 * @param int[] $ids
	 * @return array<int, list<string>> record => the types of a multifield
	 */
	public function closedMultifieldTypes(int $entityTypeId, array $ids, int $readerId): array
	{
		if (!in_array($entityTypeId, self::OWNERS, true))
		{
			return [];
		}

		return $this->multifieldAvailability->unavailableTypeIdsByElement(
			EntityType::fromId($entityTypeId),
			$ids,
			$readerId,
			fn (array $ids): array => $this->categoryIdsOf($entityTypeId, $ids),
		);
	}

	/**
	 * Takes out of what a list of duplicates is told of the records the multifields closed to the reader in
	 * them: the infos keep a type of a multifield under its own id, the way
	 * {@see \CCrmFieldMulti::PrepareEntityInfoBatch()} and the codes registered for a record put it.
	 *
	 * @param array<int, array<string, mixed>> $entityInfos record => what the list was told of it
	 */
	public function concealMultifields(int $entityTypeId, array &$entityInfos, int $readerId): void
	{
		$closedTypeIds = $this->closedMultifieldTypes($entityTypeId, array_keys($entityInfos), $readerId);
		foreach ($closedTypeIds as $id => $typeIds)
		{
			if (isset($entityInfos[$id]) && is_array($entityInfos[$id]))
			{
				$entityInfos[$id] = array_diff_key($entityInfos[$id], array_fill_keys($typeIds, true));
			}
		}
	}

	/**
	 * The codes a record is registered with in the index of duplicates, without the ones of the types of a
	 * multifield closed to the reader in it.
	 *
	 * @param array<string, list<string>> $codes the type of a communication => the codes
	 * @return array<string, list<string>>
	 */
	public function withoutClosedCodes(int $entityTypeId, int $id, array $codes, int $readerId): array
	{
		$closedTypeIds = $this->closedMultifieldTypes($entityTypeId, [$id], $readerId)[$id] ?? [];
		if ($closedTypeIds === [])
		{
			return $codes;
		}

		return array_filter(
			$codes,
			static fn (string $communicationType): bool => !in_array(
				self::multifieldTypeOfCommunication($communicationType),
				$closedTypeIds,
				true,
			),
			ARRAY_FILTER_USE_KEY,
		);
	}

	/**
	 * Takes out of what the answer is told of the records the values closed to the reader, every record by
	 * its own pipeline. The pipelines of the records are read only while they close different fields.
	 *
	 * @param array<int, array<string, mixed>> $entityInfos record => what
	 *     {@see CCrmOwnerType::PrepareEntityInfoBatch()} told of it
	 */
	public function concealEntityInfos(int $entityTypeId, array &$entityInfos, int $readerId): void
	{
		$told = self::TOLD_OF_A_RECORD[$entityTypeId] ?? [];
		if ($told === [] || $entityInfos === [])
		{
			return;
		}

		$closedKeysByCategory = [];
		$closedByCategory = $this->availability->namesByCategory(
			EntityType::fromId($entityTypeId),
			null,
			$readerId,
			NameDictionary::Canonical,
		);
		foreach ($closedByCategory as $categoryId => $closedNames)
		{
			$closedKeysByCategory[$categoryId] = array_keys(array_filter(
				$told,
				static fn (array $names): bool => array_intersect($names, $closedNames) !== [],
			));
		}
		$closedKeysAnywhere = array_values(array_unique(array_merge([], ...array_values($closedKeysByCategory))));
		if ($closedKeysAnywhere === [])
		{
			return;
		}

		$isTheSameEverywhere = true;
		foreach ($closedKeysByCategory as $keys)
		{
			$isTheSameEverywhere = $isTheSameEverywhere && count($keys) === count($closedKeysAnywhere);
		}
		$categoryIds = $isTheSameEverywhere ? [] : $this->categoryIdsOf($entityTypeId, array_keys($entityInfos));

		foreach ($entityInfos as $id => &$info)
		{
			// A record whose pipeline is not known is cut by the union: a doubt goes the way of hiding.
			$categoryId = $categoryIds[(int)$id] ?? null;
			$closedKeys = $categoryId === null
				? $closedKeysAnywhere
				: $closedKeysByCategory[$categoryId] ?? $closedKeysAnywhere
			;
			$info = array_diff_key((array)$info, array_fill_keys($closedKeys, true));
		}
		unset($info);
	}

	/**
	 * The pipelines of the records, remembered for the life of the instance: a list judges its groups, cuts
	 * what it is told of the records and their multifields, and each of them asks about the same records.
	 *
	 * @param int[] $ids
	 * @return array<int, int> record => pipeline; empty for an entity type without pipelines
	 */
	private function categoryIdsOf(int $entityTypeId, array $ids): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null || !$factory->isCategoriesSupported())
		{
			return [];
		}

		$ids = array_values(array_unique(array_map('intval', $ids)));
		$known = $this->categoryIdsMemory[$entityTypeId] ?? [];
		$unknownIds = array_values(array_filter($ids, static fn (int $id): bool => !array_key_exists($id, $known)));
		if ($unknownIds !== [])
		{
			$categoryColumn = $factory->getEntityFieldNameByMap(Item::FIELD_NAME_CATEGORY_ID);
			$rows = $factory->getDataClass()::query()
				->setSelect(['ID', $categoryColumn])
				->whereIn('ID', $unknownIds)
				->fetchAll()
			;
			// A record not found is remembered as well, so that it is not asked about again.
			$known += array_fill_keys($unknownIds, null);
			foreach ($rows as $row)
			{
				$known[(int)$row['ID']] = (int)$row[$categoryColumn];
			}
			$this->categoryIdsMemory[$entityTypeId] = $known;
		}

		$categoryIds = [];
		foreach ($ids as $id)
		{
			if (isset($known[$id]))
			{
				$categoryIds[$id] = $known[$id];
			}
		}

		return $categoryIds;
	}

	/** The type of a multifield the criterion compares by; null for a criterion comparing no multifield. */
	private static function multifieldTypeOf(mixed $criterion): ?string
	{
		return $criterion instanceof DuplicateCommunicationCriterion
			? self::multifieldTypeOfCommunication((string)$criterion->getCommunicationType())
			: null
		;
	}

	/**
	 * A communication of the index is a type of a multifield or a kind of one: the messengers are kinds of
	 * the type `IM`, a user of the social network is a kind of the type `LINK`.
	 */
	private static function multifieldTypeOfCommunication(string $communicationType): string
	{
		return match ($communicationType)
		{
			CommunicationType::PHONE_NAME, CommunicationType::EMAIL_NAME => $communicationType,
			CommunicationType::SLUSER_NAME => \CCrmFieldMulti::LINK,
			default => \CCrmFieldMulti::IM,
		};
	}
}
