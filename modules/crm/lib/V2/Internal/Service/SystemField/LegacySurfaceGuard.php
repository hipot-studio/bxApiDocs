<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\V2\Internal\Entity\SystemField\HintValueForm;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;

/**
 * The one door of the surfaces that assemble their fields by hand - the five legacy cards first of all -
 * into the settings of the system fields (API-60): what is hidden from the reader, and what the hint of
 * a field says.
 *
 * Such a surface has no adapter of fields: it writes the descriptors, the values and the layout as literal
 * arrays, so every one of those three has to be cut here and not inside the surface. The names are those
 * of the dictionary the surface speaks ({@see NameDictionary}); the derived views of a hidden field are
 * unfolded by {@see SurfaceAvailability} and never listed here.
 *
 * **The answer is remembered by the instance, and the instance is meant to live with one surface.** A
 * card asks the same question up to five times while it is assembled (the composition, the values, the
 * layout), and reads the storage once. The instance is not taken from the service locator for that very
 * reason: an instance kept for the whole process would outlive a reset of the settings and answer the
 * next surface with a setting that no longer exists.
 *
 * The values of a card carry more keys than the names of its fields: a descriptor names the keys its
 * control reads the value from (`formatted`, `photoUrl`, `info`, the `map` of a client...). The keys the
 * descriptors of the removed fields name are dropped from the values together with the fields, so that a
 * hidden field does not stay on the page as a formatted copy of itself.
 *
 * **The shape of a hint differs between the two surfaces of the block**, and this is the only place it is
 * decided for them (ALG-20): the header of a field on a card draws the hint as html and gets it encoded,
 * the header of a column of a list encodes it itself and gets it raw.
 *
 * **The reader 0 - a call outside the hit of a user - is closed every configured field.** Nothing here reads it
 * as a system call that hides nothing; a surface that means such a call does not come here.
 *
 * Nothing is thrown. With the switch of the availability off nothing is hidden and the storage is not
 * asked; administrators are released by the service of the availability itself.
 *
 * @internal
 */
final class LegacySurfaceGuard
{
	/** A key of the values of a card is spelled in upper case; anything else in a descriptor is not a key. */
	private const VALUE_KEY_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

	/** The part of the data of a descriptor that maps the parts of a composite control to their keys. */
	private const DATA_MAP_KEY = 'map';

	/** The rendition of a text field the editor shows in the view mode ({@see \Bitrix\Crm\Entity\CommentsHelper}). */
	private const HTML_VALUE_SUFFIX = '_HTML';

	private const TYPE_USER_FIELD = 'userField';

	/** The reader without an identifier: every configured field is closed to it. */
	private const NOBODY = 0;

	private readonly SurfaceAvailability $availability;
	private readonly FieldDescriptionResolver $descriptions;
	private readonly CompositeFieldRegistry $composites;
	private readonly FieldNameMap $fieldNameMap;
	private ?SystemFieldFeature $feature;

	/** @var array<string, list<string>> */
	private array $unavailableNames = [];

	/** @var array<string, array<int, list<string>>> */
	private array $namesByCategory = [];

	/** @var array<string, array<string, true>> the keys of the values named by the removed descriptors */
	private array $valueKeysOfRemovedFields = [];

	public function __construct(
		?SurfaceAvailability $availability = null,
		?FieldDescriptionResolver $descriptions = null,
		?CompositeFieldRegistry $composites = null,
		?FieldNameMap $fieldNameMap = null,
		?SystemFieldFeature $feature = null,
	)
	{
		$locator = ServiceLocator::getInstance();

		$this->availability = $availability ?? $locator->get(SurfaceAvailability::class);
		$this->descriptions = $descriptions ?? $locator->get(FieldDescriptionResolver::class);
		$this->composites = $composites ?? $locator->get(CompositeFieldRegistry::class);
		$this->fieldNameMap = $fieldNameMap ?? $locator->get(FieldNameMap::class);
		$this->feature = $feature;
	}

	/**
	 * API-08 behind the switch and the memory of this instance.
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
		if (!$this->feature()->isAvailabilityEnabled())
		{
			return [];
		}

		$key = self::memoryKey($entityType, $categoryIds, $readerId, $dictionary);

		return $this->unavailableNames[$key] ??= $this->availability->unavailableNames(
			$entityType,
			$categoryIds,
			$readerId,
			$dictionary,
		);
	}

	/**
	 * The same restrictions kept apart by pipeline, for a surface cutting rows of different pipelines.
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
		if (!$this->feature()->isAvailabilityEnabled())
		{
			return [];
		}

		$key = self::memoryKey($entityType, $categoryIds, $readerId, $dictionary);

		return $this->namesByCategory[$key] ??= $this->availability->namesByCategory(
			$entityType,
			$categoryIds,
			$readerId,
			$dictionary,
		);
	}

	/**
	 * The descriptors of a card without the fields hidden from the reader, the order of the rest kept, and
	 * the hint written - encoded - into every system field that has a description. The dictionary is the
	 * one of the cards: this method serves them alone.
	 *
	 * @param array<int, array<string, mixed>> $fieldInfos
	 * @return list<array<string, mixed>>
	 */
	public function filterFieldInfos(
		array $fieldInfos,
		EntityType $entityType,
		?int $categoryId,
		int $readerId,
	): array
	{
		$unavailable = array_fill_keys(
			$this->unavailableNames($entityType, self::scope($categoryId), $readerId, NameDictionary::Legacy),
			true,
		);

		$kept = [];
		$removed = [];
		foreach ($fieldInfos as $fieldInfo)
		{
			if (isset($unavailable[self::nameOf($fieldInfo)]))
			{
				$removed[] = $fieldInfo;
			}
			else
			{
				$kept[] = $fieldInfo;
			}
		}

		if ($removed !== [])
		{
			$key = self::memoryKey($entityType, self::scope($categoryId), $readerId, NameDictionary::Legacy);
			$this->valueKeysOfRemovedFields[$key] = self::valueKeysOf($removed, $kept);
		}

		return $this->withHints($kept, $entityType, $categoryId);
	}

	/**
	 * The values without the keys of the hidden fields and of their derived views. For the dictionary of
	 * the cards the keys the removed descriptors named are dropped as well, so the values are cut after
	 * the composition ({@see self::filterFieldInfos()}) by the same instance.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function filterValues(
		array $values,
		EntityType $entityType,
		?int $categoryId,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$scope = self::scope($categoryId);
		$dropped = array_fill_keys($this->unavailableNames($entityType, $scope, $readerId, $dictionary), true);
		if ($dictionary === NameDictionary::Legacy && $dropped !== [])
		{
			$dropped += $this->valueKeysOfRemovedFields[self::memoryKey($entityType, $scope, $readerId, $dictionary)]
				?? []
			;
		}

		return $dropped === [] ? $values : array_diff_key($values, $dropped);
	}

	/**
	 * What a copy made on a legacy card does with the fields closed to the one who copies: which of them the
	 * server carries from the source and which it withholds ({@see LegacyCopyRule}). The pipeline of the copy
	 * is the one the request names, the pipeline of the source is read from the source itself; an entity type
	 * without pipelines passes null for both.
	 */
	public function copyRule(
		EntityType $entityType,
		?int $categoryIdOfCopy,
		?int $categoryIdOfSource,
		int $readerId,
	): LegacyCopyRule
	{
		$closedInCopy = $this->unavailableNames(
			$entityType,
			self::scope($categoryIdOfCopy),
			$readerId,
			NameDictionary::Legacy,
		);
		$closedInSource = $this->unavailableNames(
			$entityType,
			self::scope($categoryIdOfSource),
			$readerId,
			NameDictionary::Legacy,
		);

		return new LegacyCopyRule(
			array_values(array_intersect($closedInSource, $closedInCopy)),
			array_values(array_diff($closedInSource, $closedInCopy)),
		);
	}

	/**
	 * The layout of a card without the elements of the hidden fields. A section stays even when it has
	 * nothing left: the layout is a personal setting of the employee and its structure is not ours. The
	 * elements are carried in the data of their sections ({@see EditorLayoutConcealment}), so that the
	 * layout saved by the employee keeps them. They are carried for the editor of the card alone: the layout
	 * has no identifier yet, and the editor seals them anew for the one it draws.
	 *
	 * @param array<int, array<string, mixed>> $config
	 * @return array<int, array<string, mixed>>
	 */
	public function filterLayout(array $config, EntityType $entityType, ?int $categoryId, int $readerId): array
	{
		return (new EditorLayoutConcealment($this))->concealNames(
			$config,
			$this->unavailableNames($entityType, self::scope($categoryId), $readerId, NameDictionary::Legacy),
			$entityType->getId(),
			EditorLayoutConcealment::LAYOUT_OF_CARD,
		);
	}

	/**
	 * The description of every described field in the names of one dictionary: name => text. Empty while
	 * the switch of the description is off.
	 *
	 * @return array<string, string>
	 */
	public function hints(
		EntityType $entityType,
		?int $categoryId,
		string $languageId,
		NameDictionary $dictionary,
		HintValueForm $form,
	): array
	{
		$hints = [];
		$descriptions = $this->descriptions->getDescriptions($entityType, $categoryId, $languageId);
		foreach ($descriptions as $canonicalName => $description)
		{
			$text = self::shaped($description->text, $form);
			foreach ($this->namesOfDictionary($entityType, (string)$canonicalName, $dictionary) as $name)
			{
				$hints[$name] ??= $text;
			}
		}

		return $hints;
	}

	/**
	 * The headers of a legacy list without the columns closed to the reader, the order of the rest kept, and
	 * the hint of every described system field written into `hint` of its header - RAW, because the
	 * template of the grid encodes it itself. A header that already carries a hint (a field of the user)
	 * keeps its own.
	 *
	 * One call serves every consumer of the headers: the columns of the grid, the export, the list of "all
	 * the fields" and the white list of the inline editing are all built from them afterwards.
	 *
	 * @param array<int, array<string, mixed>> $headers
	 * @param int[]|null $categoryIds the pipelines of the selection; null - every pipeline of the entity type
	 * @return array<int, array<string, mixed>>
	 */
	public function filterGridHeaders(
		array $headers,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		$closed = $this->closedSet($entityType, $categoryIds, $readerId, NameDictionary::GridColumn);
		$hints = $this->hints(
			$entityType,
			self::theOnlyCategory($categoryIds),
			Loc::getCurrentLang(),
			NameDictionary::GridColumn,
			HintValueForm::Raw,
		);
		if ($closed === [] && $hints === [])
		{
			return $headers;
		}

		$result = [];
		foreach ($headers as $key => $header)
		{
			$id = mb_strtoupper((string)($header['id'] ?? ''));
			if (isset($closed[$id]))
			{
				continue;
			}

			if (!isset($header['hint']) && isset($hints[$id]))
			{
				$header['hint'] = $hints[$id];
			}

			$result[$key] = $header;
		}

		return array_is_list($headers) ? array_values($result) : $result;
	}

	/**
	 * The names of one dictionary without the ones closed to the reader, compared regardless of the case
	 * and kept in their order: the set of columns a list selects or exports.
	 *
	 * @param list<string> $names
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function filterNames(
		array $names,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$closed = $this->closedSet($entityType, $categoryIds, $readerId, $dictionary);
		if ($closed === [])
		{
			return $names;
		}

		return array_values(array_filter(
			$names,
			static fn ($name): bool => !isset($closed[mb_strtoupper((string)$name)]),
		));
	}

	/**
	 * The keys of a row of a legacy list that belong to the fields closed to the reader, whatever pipeline
	 * they are closed in. A row speaks two dictionaries at once - the keys of the legacy query and the
	 * keys the list adds for its columns - and carries every key twice, the escaped value and the raw one
	 * behind a tilde.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<string, true>
	 */
	public function closedRowKeys(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		return self::rowKeysOf([
			...$this->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::Legacy),
			...$this->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::GridColumn),
		]);
	}

	/**
	 * The same keys kept apart by pipeline, for a list whose rows belong to different pipelines: the column
	 * goes by the union ({@see self::filterGridHeaders()}), the value by the pipeline of its own row.
	 *
	 * @param int[]|null $categoryIds
	 * @return array<int, array<string, true>> categoryId => keys of a row
	 */
	public function closedRowKeysByCategory(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		$legacy = $this->namesByCategory($entityType, $categoryIds, $readerId, NameDictionary::Legacy);
		$columns = $this->namesByCategory($entityType, $categoryIds, $readerId, NameDictionary::GridColumn);

		$result = [];
		foreach (array_keys($legacy + $columns) as $categoryId)
		{
			$result[$categoryId] = self::rowKeysOf([
				...($legacy[$categoryId] ?? []),
				...($columns[$categoryId] ?? []),
			]);
		}

		return $result;
	}

	/**
	 * The keys of the fields of the contact and the company a legacy row of their owner carries, closed to
	 * the reader by the settings of the client itself in any of its pipelines. A key is spelled the way
	 * {@see \CCrmDeal::GetFields()} joins it: the name behind the prefix of the client, unless it starts with
	 * the prefix already.
	 *
	 * @return array<string, true>
	 */
	public function closedClientKeys(int $readerId): array
	{
		$keys = [];
		foreach ([EntityType::contact(), EntityType::company()] as $clientType)
		{
			$prefix = \CCrmOwnerType::ResolveName($clientType->getId()) . '_';
			foreach ($this->unavailableNames($clientType, null, $readerId, NameDictionary::Legacy) as $name)
			{
				$keys[str_starts_with($name, $prefix) ? $name : $prefix . $name] = true;
			}
		}

		return $keys;
	}

	/**
	 * The values of a legacy card without the means of communication of its clients - the contact and the
	 * company the card keeps under `MULTIFIELD_DATA` by `<entity type>_<id>` for the call and mail buttons of
	 * its header, each signed with the name of the client. For a card whose client is closed to the reader:
	 * the client goes whole, and the buttons become the ones of a record without a client.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public static function withoutMultifieldsOfClients(array $values): array
	{
		if (!is_array($values['MULTIFIELD_DATA'] ?? null))
		{
			return $values;
		}

		$clientPrefixes = [\CCrmOwnerType::Contact . '_', \CCrmOwnerType::Company . '_'];
		foreach ($values['MULTIFIELD_DATA'] as $typeId => $byOwner)
		{
			if (!is_array($byOwner))
			{
				continue;
			}

			foreach (array_keys($byOwner) as $ownerKey)
			{
				foreach ($clientPrefixes as $prefix)
				{
					if (str_starts_with((string)$ownerKey, $prefix))
					{
						unset($byOwner[$ownerKey]);
					}
				}
			}

			if ($byOwner === [])
			{
				unset($values['MULTIFIELD_DATA'][$typeId]);
			}
			else
			{
				$values['MULTIFIELD_DATA'][$typeId] = $byOwner;
			}
		}

		return $values;
	}

	/**
	 * The groups of the columns of a list, and of the fields of its filter, without the group of a client whose
	 * binding is closed to the reader: every column and every field of that client go with the binding
	 * ({@see \Bitrix\Crm\Component\EntityList\ClientDataProvider::setOwner()}), and an empty group answers its
	 * choice with "no such field".
	 *
	 * @param list<array<string, mixed>> $sections
	 * @param int[]|null $categoryIds the pipelines of the list; null - every pipeline of the entity type
	 * @return list<array<string, mixed>>
	 */
	public function filterHeaderSections(
		array $sections,
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
	): array
	{
		return self::withoutSectionsOfClosedClients(
			$sections,
			$this->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::Legacy),
		);
	}

	/**
	 * {@see self::filterHeaderSections()} over the names a surface has already read, for a surface that reads
	 * the availability itself and keeps no instance of this class.
	 *
	 * @param list<array<string, mixed>> $sections
	 * @param list<string> $closedNames the names closed to the reader, legacy dictionary
	 * @return list<array<string, mixed>>
	 */
	public static function withoutSectionsOfClosedClients(array $sections, array $closedNames): array
	{
		$closed = array_flip($closedNames);
		if ($closed === [])
		{
			return $sections;
		}

		$closedSectionIds = [];
		foreach ([\CCrmOwnerType::Contact, \CCrmOwnerType::Company] as $clientTypeId)
		{
			$sectionId = \CCrmOwnerType::ResolveName($clientTypeId);
			if (isset($closed[$sectionId . '_ID']))
			{
				$closedSectionIds[$sectionId] = true;
			}
		}

		if ($closedSectionIds === [])
		{
			return $sections;
		}

		return array_values(array_filter(
			$sections,
			static fn (array $section): bool => !isset($closedSectionIds[(string)($section['id'] ?? '')]),
		));
	}

	/**
	 * The keys an item of a tile of a kanban is assembled with by hand that carry a field closed to the
	 * reader. The keys are read from the registry of the derived views, which declares them per field; a
	 * composite goes with its parts, so the owner of the communication of a tile goes with the client.
	 *
	 * @param int[]|null $categoryIds the pipelines of the board; null - every pipeline of the entity type
	 * @return array<string, true>
	 */
	public function closedTileKeys(EntityType $entityType, ?array $categoryIds, int $readerId): array
	{
		$keys = [];
		foreach ($this->unavailableNames($entityType, $categoryIds, $readerId, NameDictionary::Canonical) as $name)
		{
			foreach ($this->composites->getDerivedNames($entityType, $name)->kanbanTileKeys as $tileKey)
			{
				$keys[$tileKey] = true;
			}
		}

		return $keys;
	}

	/**
	 * The names of the fields that carry a setting in the scope - closed to somebody, whoever that is. A
	 * message built once for readers not known yet (the push channel of a kanban) cannot carry them.
	 *
	 * This is the answer for a reader without an identifier: no setting addresses it and no exemption
	 * releases it, so every configured field is closed to it ({@see AvailabilityService}).
	 *
	 * @param int[]|null $categoryIds
	 * @return list<string>
	 */
	public function configuredNames(EntityType $entityType, ?array $categoryIds, NameDictionary $dictionary): array
	{
		return $this->unavailableNames($entityType, $categoryIds, self::NOBODY, $dictionary);
	}

	/**
	 * The descriptors of a card with the projection of the settings in `data` of every system field the
	 * current user may configure - the one the form of the setting of a field reads, under the keys a user
	 * field already carries it by. The assembly belongs to its owners and is not interpreted here: the
	 * availability to its block, the description to its own.
	 *
	 * @param array<int, array<string, mixed>> $fieldInfos
	 * @return array<int, array<string, mixed>>
	 */
	public function applySettingProjection(
		array $fieldInfos,
		EntityType $entityType,
		?int $categoryId,
		int $readerId,
	): array
	{
		if ($fieldInfos === [] || $readerId <= 0)
		{
			return $fieldInfos;
		}

		$fieldInfos = EditorAdapter::prepareEntityFieldAvailabilityConfigs(
			$fieldInfos,
			$entityType->getId(),
			$categoryId,
		);

		return EditorAdapter::prepareEntityFieldDescriptionConfigs($fieldInfos, $entityType->getId());
	}

	/**
	 * @param list<array<string, mixed>> $fieldInfos
	 * @return list<array<string, mixed>>
	 */
	private function withHints(array $fieldInfos, EntityType $entityType, ?int $categoryId): array
	{
		$names = [];
		foreach ($fieldInfos as $fieldInfo)
		{
			if (($fieldInfo['type'] ?? '') !== self::TYPE_USER_FIELD && self::nameOf($fieldInfo) !== '')
			{
				$names[] = self::nameOf($fieldInfo);
			}
		}

		$descriptions = $this->descriptions->getDescriptionsByNames(
			$entityType,
			$categoryId,
			$names,
			Loc::getCurrentLang(),
		);
		if ($descriptions === [])
		{
			return $fieldInfos;
		}

		foreach ($fieldInfos as $index => $fieldInfo)
		{
			if (($fieldInfo['type'] ?? '') === self::TYPE_USER_FIELD)
			{
				continue;
			}

			$description = $descriptions[self::nameOf($fieldInfo)] ?? null;
			if ($description === null)
			{
				continue;
			}

			$fieldInfos[$index]['hint'] = self::shaped($description->text, HintValueForm::Encoded);

			$helpArticleCode = (string)$description->helpArticleCode;
			if ($helpArticleCode !== '')
			{
				$fieldInfos[$index]['hintHelpArticleCode'] = $helpArticleCode;
			}
		}

		return $fieldInfos;
	}

	/**
	 * @return list<string>
	 */
	private function namesOfDictionary(EntityType $entityType, string $canonicalName, NameDictionary $dictionary): array
	{
		$legacyName = $this->fieldNameMap->toLegacy($entityType, $canonicalName) ?? $canonicalName;
		$derivedNames = $this->composites->getDerivedNames($entityType, $canonicalName);

		$names = match ($dictionary)
		{
			NameDictionary::Canonical => [$canonicalName],
			NameDictionary::Legacy => [$legacyName],
			NameDictionary::RestV3 => $derivedNames->restV3Keys,
			NameDictionary::Rest20 => $derivedNames->rest20Keys,
			NameDictionary::GridColumn => $derivedNames->gridColumns,
			NameDictionary::Export => $derivedNames->exportColumns,
		};

		return $names === [] ? [$legacyName] : array_values(array_unique($names));
	}

	private function feature(): SystemFieldFeature
	{
		return $this->feature ??= new SystemFieldFeature();
	}

	/**
	 * @param int[]|null $categoryIds
	 * @return array<string, true> the closed names in upper case
	 */
	private function closedSet(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): array
	{
		$names = $this->unavailableNames($entityType, $categoryIds, $readerId, $dictionary);

		return array_fill_keys(array_map('mb_strtoupper', $names), true);
	}

	/**
	 * The description of a list showing one pipeline is the one of that pipeline; a list over several
	 * pipelines shows the text written for all of them.
	 *
	 * @param int[]|null $categoryIds
	 */
	private static function theOnlyCategory(?array $categoryIds): ?int
	{
		return $categoryIds !== null && count($categoryIds) === 1 ? (int)reset($categoryIds) : null;
	}

	/**
	 * @param list<string> $names
	 * @return array<string, true>
	 */
	private static function rowKeysOf(array $names): array
	{
		$keys = [];
		foreach ($names as $name)
		{
			$keys[$name] = true;
			$keys['~' . $name] = true;
		}

		return $keys;
	}

	private static function shaped(string $text, HintValueForm $form): string
	{
		return $form === HintValueForm::Encoded ? HtmlFilter::encode($text) : $text;
	}

	/**
	 * The keys of the values the removed descriptors read their controls from - without the names of the
	 * fields still shown, which own their keys, and without the options of a list, which are no keys at all.
	 *
	 * @param list<array<string, mixed>> $removed
	 * @param list<array<string, mixed>> $kept
	 * @return array<string, true>
	 */
	private static function valueKeysOf(array $removed, array $kept): array
	{
		$keys = [];
		foreach ($removed as $fieldInfo)
		{
			$keys[self::nameOf($fieldInfo) . self::HTML_VALUE_SUFFIX] = true;

			$data = is_array($fieldInfo['data'] ?? null) ? $fieldInfo['data'] : [];
			$map = is_array($data[self::DATA_MAP_KEY] ?? null) ? $data[self::DATA_MAP_KEY] : [];
			foreach ([...array_values($data), ...array_values($map)] as $value)
			{
				if (is_string($value) && preg_match(self::VALUE_KEY_PATTERN, $value))
				{
					$keys[$value] = true;
				}
			}
		}

		foreach ($kept as $fieldInfo)
		{
			unset($keys[self::nameOf($fieldInfo)]);
		}

		return $keys;
	}

	/**
	 * A card knows its pipeline and asks about it alone; an entity type without pipelines passes null and
	 * gets the union, which for such a type is the level "all pipelines".
	 *
	 * @return int[]|null
	 */
	private static function scope(?int $categoryId): ?array
	{
		return $categoryId === null ? null : [$categoryId];
	}

	/**
	 * @param array<string, mixed> $fieldInfo
	 */
	private static function nameOf(array $fieldInfo): string
	{
		return (string)($fieldInfo['name'] ?? '');
	}

	/**
	 * @param int[]|null $categoryIds
	 */
	private static function memoryKey(
		EntityType $entityType,
		?array $categoryIds,
		int $readerId,
		NameDictionary $dictionary,
	): string
	{
		$categories = $categoryIds === null ? 'null' : implode(',', $categoryIds);

		return "{$entityType->getId()}|{$categories}|{$readerId}|{$dictionary->value}";
	}
}
