<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Item\FieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldDerivedNames;
use Bitrix\Crm\V2\Public\EntityType;

/**
 * Translates the name of a system field between the dictionaries CRM speaks: the modern (factory)
 * one, the entity-specific legacy one and the camelCase keys of REST v3. The modern name is the
 * canonical one - a setting of a system field is addressed by it
 * ({@see \Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey}).
 *
 * Machine-readable sources, all of them read per entity type:
 * 1. the dictionary of the factory ({@see \Bitrix\Crm\Service\Factory::getFieldsInfo()}) - the modern
 *    names of the system fields of the entity type, the vocabulary the canonical name comes from. The
 *    `SETTINGS` of the fields are kept from the same read and handed out by {@see self::fieldSettings()}:
 *    the factory rebuilds the whole dictionary on every call, so a consumer of one setting would pay for
 *    all of it again;
 * 2. the rename map of the factory ({@see \Bitrix\Crm\Service\Factory::getFieldsMap()}) - the pairs
 *    "modern name => entity-specific name" of the same field;
 * 3. the field registry of REST v3 ({@see FieldRegistry::getFields()}) - the pairs "camelCase key =>
 *    ORM name of the entity", which the rename map brings back to the modern name.
 *
 * A field the product configures but no source above knows is declared by {@see self::EXPLICIT_NAMES}.
 *
 * A source the map cannot read by itself hands its names over as a provider
 * ({@see DerivedNamesProvider}): the providers are asked after the dictionaries above and before the
 * answer `null`, and the first one to answer gives the result. The multifields are why the step exists -
 * one field `FM` of the factory stands for all of them, and their types are known to the block that owns
 * them. Nothing changes for a caller: the methods and their answers are the same.
 *
 * A name none of that covers has no canonical key and `toCanonical()` answers `null`: the field lies
 * outside the border of the first iteration (parts of an address, the client block of a quote), and a
 * setting for it does not exist. That is an answer, not a failure.
 *
 * Translating makes no queries: the dictionaries of an entity type are built once and kept, the
 * reverse map among them, so no call rebuilds them.
 *
 * @internal
 */
final class FieldNameMap
{
	/**
	 * Fields the product configures whose name lives in the legacy layer only: the address of the
	 * card is assembled by its own widget and reaches neither dictionary. The value lists the other
	 * legacy spellings of the same field - the legal address of a company answers to two.
	 *
	 * The names of the multifield types (phone, e-mail, messenger) are not here: one field `FM` of the
	 * factory stands for all of them, and the types are known to the block that owns them.
	 *
	 * @var array<int, array<string, list<string>>> entityTypeId => canonicalName => legacy spellings
	 */
	private const EXPLICIT_NAMES = [
		EntityType::LEAD => [
			'ADDRESS' => [],
		],
		EntityType::CONTACT => [
			'ADDRESS' => [],
		],
		EntityType::COMPANY => [
			'ADDRESS' => [],
			'ADDRESS_LEGAL' => ['REG_ADDRESS'],
		],
	];

	/** @var array<int, array<string, true>> entityTypeId => canonicalName => true */
	private array $canonicalNames = [];

	/** @var array<int, array<string, string>> entityTypeId => legacyName => canonicalName */
	private array $legacyToCanonical = [];

	/** @var array<int, array<string, string>> entityTypeId => canonicalName => legacyName */
	private array $canonicalToLegacy = [];

	/** @var array<int, array<string, string>> entityTypeId => restV3Key => canonicalName */
	private array $restV3ToCanonical = [];

	/** @var array<int, array<string, string>> entityTypeId => canonicalName => restV3Key */
	private array $canonicalToRestV3 = [];

	/** @var array<int, array<string, array<string, mixed>>> entityTypeId => canonicalName => settings */
	private array $fieldSettings = [];

	/** @var list<DerivedNamesProvider> */
	private readonly array $providers;

	/**
	 * @param list<DerivedNamesProvider>|null $providers the built-in list when omitted
	 */
	public function __construct(?array $providers = null)
	{
		$this->providers = $providers ?? self::builtInProviders();
	}

	/**
	 * Brings a name of any layer to the canonical one. `null` - the field is outside the border of the
	 * first iteration and has no setting.
	 */
	public function toCanonical(EntityType $entityType, string $fieldName): ?string
	{
		$entityTypeId = $this->load($entityType);

		if (isset($this->canonicalNames[$entityTypeId][$fieldName]))
		{
			return $fieldName;
		}

		$canonicalName = $this->legacyToCanonical[$entityTypeId][$fieldName]
			?? $this->restV3ToCanonical[$entityTypeId][$fieldName]
			?? null;
		if ($canonicalName !== null)
		{
			return $canonicalName;
		}

		foreach ($this->providers as $provider)
		{
			$fromProvider = $provider->getCanonicalNameByDerived($entityType, $fieldName);
			if ($fromProvider !== null)
			{
				return $fromProvider;
			}
		}

		return null;
	}

	/**
	 * The entity-specific name of the field. Equals the canonical name when the entity type renames
	 * nothing about it; `null` when the canonical name is unknown to this entity type.
	 */
	public function toLegacy(EntityType $entityType, string $canonicalName): ?string
	{
		$entityTypeId = $this->load($entityType);

		if (!isset($this->canonicalNames[$entityTypeId][$canonicalName]))
		{
			return null;
		}

		return $this->canonicalToLegacy[$entityTypeId][$canonicalName] ?? $canonicalName;
	}

	/**
	 * The key of REST v3 for the canonical name. `null` when REST v3 has no key of its own for the
	 * field, and also when several of its keys stand for one field of the factory.
	 */
	public function toRestV3(EntityType $entityType, string $canonicalName): ?string
	{
		$entityTypeId = $this->load($entityType);

		return $this->canonicalToRestV3[$entityTypeId][$canonicalName] ?? null;
	}

	/** @return list<string> every canonical name of the entity type */
	public function canonicalNames(EntityType $entityType): array
	{
		return array_keys($this->canonicalNames[$this->load($entityType)]);
	}

	/**
	 * The settings of the field as the dictionary of the factory declares them (`SETTINGS`); `null` when
	 * the field declares none, and also when the dictionary of the factory does not know the name.
	 *
	 * @return array<string, mixed>|null
	 */
	public function fieldSettings(EntityType $entityType, string $canonicalName): ?array
	{
		return $this->fieldSettings[$this->load($entityType)][$canonicalName] ?? null;
	}

	/**
	 * The providers the map is built with. A block that owns names of its own adds its provider here as
	 * one line and changes nothing else; the order is the order they are asked in.
	 *
	 * @return list<DerivedNamesProvider>
	 */
	private static function builtInProviders(): array
	{
		return [
			new MultifieldDerivedNames(),
		];
	}

	private function load(EntityType $entityType): int
	{
		$entityTypeId = $entityType->getId();
		if (!isset($this->canonicalNames[$entityTypeId]))
		{
			$this->build($entityType, $entityTypeId);
		}

		return $entityTypeId;
	}

	private function build(EntityType $entityType, int $entityTypeId): void
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$renames = $factory?->getFieldsMap() ?? [];

		$canonicalNames = [];
		$legacyToCanonical = [];
		foreach ($renames as $canonicalName => $legacyName)
		{
			$canonicalNames[$canonicalName] = true;
			$legacyToCanonical[$legacyName] = $canonicalName;
		}

		$fieldSettings = [];
		foreach ($factory?->getFieldsInfo() ?? [] as $canonicalName => $fieldInfo)
		{
			$canonicalNames[$canonicalName] = true;

			$settings = $fieldInfo['SETTINGS'] ?? null;
			if (is_array($settings))
			{
				$fieldSettings[$canonicalName] = $settings;
			}
		}

		$restV3ToCanonical = [];
		$restV3KeysByCanonicalName = [];
		foreach (FieldRegistry::getInstance($entityType)->getFields() as $restV3Key => $descriptor)
		{
			$canonicalName = $legacyToCanonical[$descriptor->ormName] ?? $descriptor->ormName;

			$canonicalNames[$canonicalName] = true;
			$restV3ToCanonical[$restV3Key] = $canonicalName;
			$restV3KeysByCanonicalName[$canonicalName][] = $restV3Key;
		}

		foreach (self::EXPLICIT_NAMES[$entityTypeId] ?? [] as $canonicalName => $legacySpellings)
		{
			$canonicalNames[$canonicalName] = true;
			foreach ($legacySpellings as $legacyName)
			{
				$legacyToCanonical[$legacyName] = $canonicalName;
			}
		}

		foreach ($this->providers as $provider)
		{
			foreach ($provider->canonicalNames($entityType) as $canonicalName)
			{
				$canonicalNames[$canonicalName] = true;
			}
		}

		$this->canonicalNames[$entityTypeId] = $canonicalNames;
		$this->legacyToCanonical[$entityTypeId] = $legacyToCanonical;
		$this->canonicalToLegacy[$entityTypeId] = $renames;
		$this->restV3ToCanonical[$entityTypeId] = $restV3ToCanonical;
		$this->canonicalToRestV3[$entityTypeId] = $this->singleRestV3Keys($restV3KeysByCanonicalName);
		$this->fieldSettings[$entityTypeId] = $fieldSettings;
	}

	/**
	 * Keeps only the fields REST v3 names by one key. Several keys for one canonical name mean the
	 * factory keeps the values in a single field (all multifields of an entity live in `FM`): which of
	 * them a key stands for is told by the type of the value, not by the name of the field.
	 *
	 * @param array<string, list<string>> $restV3KeysByCanonicalName
	 * @return array<string, string>
	 */
	private function singleRestV3Keys(array $restV3KeysByCanonicalName): array
	{
		$keys = [];
		foreach ($restV3KeysByCanonicalName as $canonicalName => $restV3Keys)
		{
			if (count($restV3Keys) === 1)
			{
				$keys[$canonicalName] = $restV3Keys[0];
			}
		}

		return $keys;
	}
}
