<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField\Multifield;

use Bitrix\Crm\Component\EntityList\ClientFieldHelper;
use Bitrix\Crm\Item;
use Bitrix\Crm\V2\Internal\Entity\SystemField\DerivedNames;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\Item\FieldRegistry;
use Bitrix\Crm\V2\Internal\Service\Item\ItemFieldMapper;
use Bitrix\Crm\V2\Internal\Service\SystemField\DerivedNamesProvider;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\EntityTypeSettings;
use Bitrix\Main\Text\StringHelper;

/**
 * The names a type of a multifield is shown under on every surface (API-31, ALG-30).
 *
 * The factory keeps all the multifields in the single field `FM`, so the type itself - a phone, an
 * e-mail, a site, a messenger, a service link - is the canonical name here. Every other name is computed
 * from a declaration the surface already has: the types and value types of the storage, the prefixes of
 * the client columns of a list, the mapping of the keys of REST v3 onto the fields of an item. The only
 * hand-written row is the legacy flag of presence, because nothing in the code pairs a type with it.
 *
 * The service is also the provider through which the foundation learns the types
 * ({@see DerivedNamesProvider}). There a key of the registry of the fields of REST v3 keeps belonging to
 * the field of its ORM name (`phones` to `FM`, `hasPhone` to `HAS_PHONE`), so the provider adds only
 * the names nothing else declares; the full set of a dictionary is {@see self::derivedNames()}.
 *
 * Makes no query and throws nothing; the answers are constant within the request.
 *
 * @internal
 */
final class MultifieldDerivedNames implements DerivedNamesProvider
{
	/** @var array<string, string> typeId => the flag of presence the owner keeps for it */
	private const LEGACY_FLAGS = [
		\CCrmFieldMulti::PHONE => Item::FIELD_NAME_HAS_PHONE,
		\CCrmFieldMulti::EMAIL => Item::FIELD_NAME_HAS_EMAIL,
		\CCrmFieldMulti::IM => Item::FIELD_NAME_HAS_IMOL,
	];

	/** The entity types a list of an owner shows the client columns of. */
	private const CLIENT_ENTITY_TYPE_IDS = [\CCrmOwnerType::Contact, \CCrmOwnerType::Company];

	private const REST_V3_FLAG_PREFIX = 'has';

	/** @var array<string, array<string, list<string>>>|null dictionary => typeId => names */
	private ?array $namesByDictionary = null;

	/** @var array<int, array<string, string>> entityTypeId => name the foundation is handed => typeId */
	private array $typeIdsByNameOfTheFoundation = [];

	/**
	 * @return list<string>
	 */
	public function typeIds(): array
	{
		return array_keys(\CCrmFieldMulti::GetEntityTypeInfos());
	}

	public function isMultifieldName(EntityType $entityType, string $canonicalName): bool
	{
		return EntityTypeSettings::of($entityType)->hasMultifields()
			&& in_array($canonicalName, $this->typeIds(), true)
		;
	}

	/**
	 * @return list<string> an empty list for an unknown type
	 */
	public function derivedNames(string $typeId, NameDictionary $dictionary): array
	{
		return $this->namesByDictionary()[$dictionary->value][$typeId] ?? [];
	}

	public function supports(EntityType $entityType, string $canonicalName): bool
	{
		return $this->isMultifieldName($entityType, $canonicalName);
	}

	public function getDerivedNames(EntityType $entityType, string $canonicalName): ?DerivedNames
	{
		if (!$this->supports($entityType, $canonicalName))
		{
			return null;
		}

		$ownKeysOfTheRegistry = array_keys(FieldRegistry::getInstance($entityType)->getFields());

		return new DerivedNames(
			gridColumns: $this->derivedNames($canonicalName, NameDictionary::GridColumn),
			exportColumns: $this->derivedNames($canonicalName, NameDictionary::Export),
			filterFields: $this->derivedNames($canonicalName, NameDictionary::Legacy),
			restV3Keys: array_values(array_diff(
				$this->derivedNames($canonicalName, NameDictionary::RestV3),
				$ownKeysOfTheRegistry,
			)),
			rest20Keys: $this->derivedNames($canonicalName, NameDictionary::Rest20),
			aggregateFlags: $this->legacyFlags($canonicalName),
		);
	}

	public function getCanonicalNameByDerived(EntityType $entityType, string $derivedName): ?string
	{
		$entityTypeId = $entityType->getId();
		if (!isset($this->typeIdsByNameOfTheFoundation[$entityTypeId]))
		{
			$index = [];
			foreach ($this->canonicalNames($entityType) as $typeId)
			{
				foreach ($this->getDerivedNames($entityType, $typeId)?->all() ?? [] as $name)
				{
					$index[$name] ??= $typeId;
				}
			}

			$this->typeIdsByNameOfTheFoundation[$entityTypeId] = $index;
		}

		return $this->typeIdsByNameOfTheFoundation[$entityTypeId][$derivedName] ?? null;
	}

	public function canonicalNames(EntityType $entityType): array
	{
		return EntityTypeSettings::of($entityType)->hasMultifields() ? $this->typeIds() : [];
	}

	/**
	 * @return array<string, array<string, list<string>>>
	 */
	private function namesByDictionary(): array
	{
		if ($this->namesByDictionary !== null)
		{
			return $this->namesByDictionary;
		}

		$valueTypes = \CCrmFieldMulti::GetEntityTypes();
		$names = [];
		foreach ($this->typeIds() as $typeId)
		{
			$legacy = [$typeId, ...$this->legacyFlags($typeId)];
			$export = array_map(
				static fn (string $valueType): string => $typeId . '_' . $valueType,
				array_keys($valueTypes[$typeId] ?? []),
			);

			$names[NameDictionary::Canonical->value][$typeId] = [$typeId];
			$names[NameDictionary::Legacy->value][$typeId] = $legacy;
			$names[NameDictionary::RestV3->value][$typeId] = $this->restV3Names($typeId);
			$names[NameDictionary::Rest20->value][$typeId] = $legacy;
			$names[NameDictionary::GridColumn->value][$typeId] = [$typeId, ...self::withClientPrefixes([$typeId])];
			$names[NameDictionary::Export->value][$typeId] = [...$export, ...self::withClientPrefixes($export)];
		}

		return $this->namesByDictionary = $names;
	}

	/**
	 * The keys of REST v3: the field of the item the values are kept in, the keys of the DTO the mapping
	 * of the item brings onto that field, and the key of the legacy flag. A type the mapping does not know
	 * has no key at all - the service link is not published by REST v3.
	 *
	 * @return list<string>
	 */
	private function restV3Names(string $typeId): array
	{
		$mapper = new ItemFieldMapper();
		$valueKey = mb_strtolower($typeId);
		$itemField = $mapper->mapDtoFieldNameToItem($valueKey);
		if ($itemField === null || $itemField === $valueKey)
		{
			return [];
		}

		$names = [$itemField, $valueKey];

		$flagKey = self::REST_V3_FLAG_PREFIX . ucfirst($valueKey);
		if ($mapper->mapDtoFieldNameToItem($flagKey) === $itemField)
		{
			$names[] = $flagKey;
		}

		foreach ($this->legacyFlags($typeId) as $legacyFlag)
		{
			$names[] = StringHelper::snake2camel($legacyFlag, true);
		}

		return array_values(array_unique($names));
	}

	/**
	 * @return list<string>
	 */
	private function legacyFlags(string $typeId): array
	{
		return isset(self::LEGACY_FLAGS[$typeId]) ? [self::LEGACY_FLAGS[$typeId]] : [];
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function withClientPrefixes(array $names): array
	{
		$prefixed = [];
		foreach (self::CLIENT_ENTITY_TYPE_IDS as $clientEntityTypeId)
		{
			$helper = new ClientFieldHelper($clientEntityTypeId);
			foreach ($names as $name)
			{
				$prefixed[] = $helper->addPrefixToFieldId($name);
			}
		}

		return $prefixed;
	}
}
