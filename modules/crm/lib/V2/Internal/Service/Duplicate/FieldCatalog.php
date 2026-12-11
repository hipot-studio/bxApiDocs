<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Multifield\Type\Email;
use Bitrix\Crm\Multifield\Type\Phone;
use Bitrix\Crm\Multifield\TypeRepository;
use Bitrix\Crm\RequisiteTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RuleApplicability;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\StrictnessViolation;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer\PersonNameForms;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Normalizer\ValueNormalizer;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use CCrmOwnerType;

/**
 * The only place that translates a rule field identifier into a physical field, its kind and the
 * way to read its value out of an Item. Phone and e-mail are addressed by the synthetic
 * identifiers `FM.PHONE` / `FM.EMAIL`: there is no `PHONE` or `EMAIL` field in the CRM field
 * model, both live in one `FM` field of kind `crm_multifield`, whose value is a
 * `Multifield\Collection`. INN, KPP and OGRN are addressed the same way, by `RQ.INN` / `RQ.KPP` /
 * `RQ.OGRN`: a requisite is not a field of the item at all, it is a separate `RequisiteTable` row
 * bound to the item by owner type and id, and an item can have more than one.
 */
final class FieldCatalog
{
	private const FIELD_PHONE = 'FM.PHONE';
	private const FIELD_EMAIL = 'FM.EMAIL';

	// One person under every spelling their card might carry — the several forms of a name a
	// condition can agree on, offered as one field. Prefixed like the other computed fields so a
	// rule identifier still says at a glance where its value comes from, and distinct from the
	// core's own FULL_NAME, which is a different thing: that one is "NAME LAST_NAME", generated on
	// save, and carries no patronymic.
	public const FIELD_PERSON_NAME = 'PERSON.FULL_NAME';

	// The three boxes a person's name is spread across. Read together, because which of them holds
	// what is exactly the thing that cannot be relied on.
	private const PERSON_NAME_COLUMNS = ['LAST_NAME', 'NAME', 'SECOND_NAME'];

	private const FIELD_INN = 'RQ.INN';
	private const FIELD_KPP = 'RQ.KPP';
	private const FIELD_OGRN = 'RQ.OGRN';

	// The only two facts this class needs about a requisite field: its rule identifier and the
	// RequisiteTable column behind it. Requisites exist only for contact and company — a platform
	// restriction, not a product choice: EntityRequisite::applyOwnerPermissionsFilter() builds its
	// owner restriction for exactly these two owner types, and no other CRM type ever binds a
	// requisite to itself at all.
	private const REQUISITE_COLUMNS = [
		self::FIELD_INN => 'RQ_INN',
		self::FIELD_KPP => 'RQ_KPP',
		self::FIELD_OGRN => 'RQ_OGRN',
	];

	// Spelled out for the same reason as the controller's error phrases: a key built from the
	// field id at runtime cannot be found by searching for it from the lang file, and a phrase
	// that goes missing shows up as a nameless checkbox in the field list, not as an error.
	private const REQUISITE_TITLES = [
		self::FIELD_INN => 'CRM_DUPLICATE_SEARCH_FIELD_RQ_INN',
		self::FIELD_KPP => 'CRM_DUPLICATE_SEARCH_FIELD_RQ_KPP',
		self::FIELD_OGRN => 'CRM_DUPLICATE_SEARCH_FIELD_RQ_OGRN',
	];

	private const REQUISITE_OWNER_TYPES = [CCrmOwnerType::Contact, CCrmOwnerType::Company];

	// A portion is 500 items at most, so this splits it into two reads rather than one long IN.
	private const REQUISITE_READ_CHUNK_SIZE = 300;

	// The starter rule (getDefaultRule()) exists only for contact and company, each mapped to the
	// one field that actually means "name" for it: a company has no other name field at all, and
	// a contact has three (NAME, SECOND_NAME, LAST_NAME) — LAST_NAME is the one the item itself
	// treats as the person's identity: Field\LastName fills it in with a placeholder when both
	// NAME and LAST_NAME are left blank, the same fixture fields this suite already uses to stand
	// a contact up (DuplicateSearchTestCase::addContactWithPhones()). No other type gets an entry
	// here: nothing about a deal, a lead or a smart process is common enough across all of them to
	// guess at.
	private const DEFAULT_NAME_FIELDS = [
		CCrmOwnerType::Contact => Item::FIELD_NAME_LAST_NAME,
		CCrmOwnerType::Company => Item::FIELD_NAME_TITLE,
	];

	private const ALLOWED_TYPES = [Field::TYPE_STRING, Field::TYPE_TEXT, Field::TYPE_INTEGER];
	private const SUPPORTED_STRICTNESS = ['exact', 'normalized', 'partial'];

	private const ALLOWED_USER_TYPES = ['string', 'text', 'integer', 'url', 'rich_text'];

	private const WEBFORM_FIELD_NAME = 'WEBFORM_ID';

	private const FORBIDDEN_FIELD_NAMES = [
		Item::FIELD_NAME_ID,
		Item::FIELD_LAST_COMMUNICATION_TIME,
		Item::FIELD_NAME_BIRTHDAY_SORT,
		self::WEBFORM_FIELD_NAME,
		Item\Quote::FIELD_NAME_STORAGE_ELEMENTS,
		Item\Quote::FIELD_NAME_PERSON_TYPE_ID,
	];

	// Fields pointing at another CRM record: the client of a deal, the deal an invoice was raised
	// for, the parent of a smart process element. Their value is the identifier of that record,
	// which makes them answer a question the tool is already built for — "which records share this
	// value" — with the linked record as the shared value: open deals of one client, invoices of
	// one deal. Compared by identity and nothing else: two links agree when they point at the same
	// record, and records that merely carry the same name are not the same record.
	private const LINK_TYPES = [
		Field::TYPE_CRM_COMPANY,
		Field::TYPE_CRM_CONTACT,
		Field::TYPE_CRM_LEAD,
		Field::TYPE_CRM_DEAL,
		Field::TYPE_CRM_QUOTE,
		Field::TYPE_CRM_ENTITY,
	];

	// A parent link of a dynamic type carries the type it points at in its own name; every other
	// link field says it by its field type instead.
	private const PARENT_FIELD_PREFIX = 'PARENT_ID_';

	/** @var array<string, array<int, array{RQ_INN: string, RQ_KPP: string, RQ_OGRN: string}>> requisite rows already read this pass, keyed by "entityTypeId:entityId" */
	private array $requisiteRowsCache = [];

	public function __construct()
	{
		Loc::loadMessages(__FILE__);
	}

	/**
	 * Built-in and user fields admitted to new search rules, limited by user visibility.
	 *
	 * @return array<int, array{id: string, title: string, type: string, isMultiple: bool, isLowCardinality: bool, allowedStrictness: string[]}>
	 */
	public function getFields(int $entityTypeId, ?int $userId = null): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$fields = [];
		foreach ($factory->getFieldsCollection() as $field)
		{
			if (!$this->isAllowedRuleField($field))
			{
				continue;
			}
			$allowedStrictness = array_values(array_intersect(
				array_map(static fn(MatchStrictness $case): string => $case->value, MatchStrictness::cases()),
				self::SUPPORTED_STRICTNESS,
			));
			if ($allowedStrictness === [])
			{
				continue;
			}

			$fields[] = [
				'id' => $field->getName(),
				'title' => $field->getTitle(),
				'type' => $field->getType(),
				'isMultiple' => $field->isMultiple(),
				'isLowCardinality' => false,
				'allowedStrictness' => $allowedStrictness,
			];
		}

		if ($userId === null)
		{
			return $fields;
		}

		$inaccessibleFields = array_fill_keys($this->inaccessibleFieldIds($entityTypeId, $userId), true);

		return array_values(array_filter(
			$fields,
			static fn(array $field): bool => !isset($inaccessibleFields[$field['id']]),
		));
	}

	/** @return array<string, string> Titles for stored results, independent of rule admission. */
	public function getFieldTitles(int $entityTypeId): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$titles = [];
		foreach ($factory->getFieldsCollection() as $field)
		{
			$titles[$field->getName()] = $field->getTitle();
		}

		if ($factory->getFieldsCollection()->hasField(Item::FIELD_NAME_FM))
		{
			$titles += array_column($this->syntheticFields(), 'title', 'id');
		}
		if ($this->hasPersonName($factory))
		{
			$titles[self::FIELD_PERSON_NAME] = (string)Loc::getMessage('CRM_DUPLICATE_SEARCH_FIELD_PERSON_NAME');
		}
		if (in_array($entityTypeId, self::REQUISITE_OWNER_TYPES, true))
		{
			$titles += array_column($this->requisiteFields(), 'title', 'id');
		}

		return $titles;
	}

	/** @return string[] rule field identifiers a type has, in the same order as {@see getFields()} */
	public function getFieldIds(int $entityTypeId, ?int $userId = null): array
	{
		return array_column($this->getFields($entityTypeId, $userId), 'id');
	}

	/**
	 * Whether a rule can run on a type, with the two distinguishable reasons it might not: a
	 * field the rule names that the type no longer has, and a level a condition asks for that
	 * its field keeps but no longer allows. The one place this question is answered for the
	 * whole tool — startRun's own check
	 * ({@see \Bitrix\Crm\V2\Infrastructure\Controller\Duplicate\Search}), a saved template's
	 * applicability ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\TemplateService::getList()})
	 * and a remembered rule's usability ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\RuleMemory})
	 * all defer to it instead of each keeping its own copy that can silently drift from the
	 * others, the way a renamed strictness level once already did.
	 */
	public function checkRule(int $entityTypeId, SearchRule $rule, ?int $userId = null): RuleApplicability
	{
		$fieldsById = array_column($this->getFields($entityTypeId, $userId), null, 'id');

		$missingFieldIds = $rule->findMissingFields(array_keys($fieldsById));

		$violations = [];
		foreach ($rule->getConditions() as $condition)
		{
			if (!isset($fieldsById[$condition->fieldId]))
			{
				// Already reported through $missingFieldIds: a vanished field has no
				// allowedStrictness left to check a level against.
				continue;
			}

			$allowed = $fieldsById[$condition->fieldId]['allowedStrictness'];
			if (!in_array($condition->strictness->value, $allowed, true))
			{
				$violations[] = new StrictnessViolation($condition->fieldId, $allowed);
			}
		}

		return new RuleApplicability($missingFieldIds, $violations);
	}

	public function hasInaccessibleFields(int $entityTypeId, SearchRule $rule, int $userId): bool
	{
		$inaccessibleFields = array_fill_keys($this->inaccessibleFieldIds($entityTypeId, $userId), true);

		foreach ($rule->getConditions() as $condition)
		{
			if (isset($inaccessibleFields[$condition->fieldId]))
			{
				return true;
			}
		}

		return false;
	}

	/** @return string[] */
	private function inaccessibleFieldIds(int $entityTypeId, int $userId): array
	{
		$systemUnavailableFields = ServiceLocator::getInstance()->get(SurfaceAvailability::class)->unavailableNames(
			EntityType::fromId($entityTypeId),
			null,
			$userId,
			NameDictionary::Canonical,
		);

		return array_values(array_unique([
			...VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId),
			...$systemUnavailableFields,
		]));
	}

	/**
	 * The type's starter rule, narrowed to fields still admitted by the current catalog.
	 *
	 * @return array<int, array{fieldId: string, strictness: string, isOrJoined: bool}>
	 */
	public function getDefaultRule(int $entityTypeId, ?int $userId = null): array
	{
		$nameFieldId = self::DEFAULT_NAME_FIELDS[$entityTypeId] ?? null;
		if ($nameFieldId === null)
		{
			return [];
		}

		return $this->buildOrRule(
			[$nameFieldId, self::FIELD_PHONE, self::FIELD_EMAIL],
			$this->getFieldIds($entityTypeId, $userId),
		);
	}

	/**
	 * Every candidate the type's catalog does not actually have is dropped rather than trusted:
	 * `DEFAULT_NAME_FIELDS` is correct by construction today, but a starter rule must never name a
	 * field the type turns out not to carry, under any future circumstance.
	 *
	 * @param string[] $candidateFieldIds
	 * @param string[] $availableFieldIds
	 * @return array<int, array{fieldId: string, strictness: string, isOrJoined: bool}>
	 */
	private function buildOrRule(array $candidateFieldIds, array $availableFieldIds): array
	{
		$fieldIds = array_values(array_intersect($candidateFieldIds, $availableFieldIds));

		$rule = [];
		foreach ($fieldIds as $index => $fieldId)
		{
			$rule[] = [
				'fieldId' => $fieldId,
				'strictness' => MatchStrictness::NORMALIZED->value,
				'isOrJoined' => $index > 0,
			];
		}

		return $rule;
	}

	private function isAllowedRuleField(Field $field): bool
	{
		if ($this->hasForbiddenSemanticRole($field))
		{
			return false;
		}

		if ($field->isUserField())
		{
			return in_array($field->getUserField()['USER_TYPE_ID'] ?? null, self::ALLOWED_USER_TYPES, true);
		}

		return in_array($field->getType(), self::ALLOWED_TYPES, true);
	}

	private function hasForbiddenSemanticRole(Field $field): bool
	{
		return in_array($field->getName(), self::FORBIDDEN_FIELD_NAMES, true)
			|| str_starts_with($field->getName(), self::PARENT_FIELD_PREFIX)
			|| in_array($field->getType(), self::LINK_TYPES, true)
			|| isset($field->getSettings()['parentEntityTypeId'])
			|| isset($field->getUserField()['SETTINGS']['parentEntityTypeId'])
		;
	}

	/** @return array<int, array{id: string, title: string, type: string, isMultiple: bool, isLowCardinality: bool, allowedStrictness: string[]}> */
	private function syntheticFields(): array
	{
		return [
			[
				'id' => self::FIELD_PHONE,
				'title' => $this->syntheticTitle(Phone::ID, 'CRM_DUPLICATE_SEARCH_FIELD_PHONE'),
				'type' => ValueNormalizer::TYPE_PHONE,
				'isMultiple' => true,
				'isLowCardinality' => false,
				'allowedStrictness' => [MatchStrictness::NORMALIZED->value],
			],
			[
				'id' => self::FIELD_EMAIL,
				'title' => $this->syntheticTitle(Email::ID, 'CRM_DUPLICATE_SEARCH_FIELD_EMAIL'),
				'type' => ValueNormalizer::TYPE_EMAIL,
				'isMultiple' => true,
				'isLowCardinality' => false,
				'allowedStrictness' => [MatchStrictness::NORMALIZED->value],
			],
		];
	}

	private function syntheticTitle(string $multifieldTypeId, string $fallbackMessageCode): string
	{
		$caption = TypeRepository::getTypeCaption($multifieldTypeId);

		return $caption !== '' ? $caption : (string)Loc::getMessage($fallbackMessageCode);
	}

	/** @return array<int, array{id: string, title: string, type: string, isMultiple: bool, isLowCardinality: bool, allowedStrictness: string[]}> */
	private function requisiteFields(): array
	{
		$fields = [];
		foreach (self::REQUISITE_COLUMNS as $fieldId => $column)
		{
			$fields[] = [
				'id' => $fieldId,
				'title' => (string)Loc::getMessage(self::REQUISITE_TITLES[$fieldId]),
				'type' => ValueNormalizer::TYPE_REQUISITE,
				// A card can have more than one requisite (e.g. several legal entities bound to the
				// same contact or company), so this is multi-valued the same way FM.PHONE is.
				'isMultiple' => true,
				'isLowCardinality' => false,
				'allowedStrictness' => [MatchStrictness::NORMALIZED->value],
			];
		}

		return $fields;
	}

	/**
	 * The type of record a link field points at, or null when the field is not a link of this
	 * type. Asked by the result reader, which shows the linked record by name: the value stored
	 * for a link is an identifier, and an identifier tells the user nothing.
	 */
	public function linkTargetTypeOf(int $entityTypeId, string $fieldId): ?int
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		$field = $factory?->getFieldsCollection()->getField($fieldId);
		if ($field === null || !in_array($field->getType(), self::LINK_TYPES, true))
		{
			return null;
		}

		if ($field->getType() === Field::TYPE_CRM_ENTITY)
		{
			// A parent link names its target type in its own field name; nothing else about the
			// field says which type that is.
			$suffix = substr($fieldId, strlen(self::PARENT_FIELD_PREFIX));

			return str_starts_with($fieldId, self::PARENT_FIELD_PREFIX)
				&& preg_match('/^[0-9]+$/D', $suffix) === 1
				? (int)$suffix
				: null;
		}

		return match ($field->getType())
		{
			Field::TYPE_CRM_COMPANY => CCrmOwnerType::Company,
			Field::TYPE_CRM_CONTACT => CCrmOwnerType::Contact,
			Field::TYPE_CRM_LEAD => CCrmOwnerType::Lead,
			Field::TYPE_CRM_DEAL => CCrmOwnerType::Deal,
			Field::TYPE_CRM_QUOTE => CCrmOwnerType::Quote,
			default => null,
		};
	}

	/**
	 * Physical columns to request from Factory::getItems() / the legacy provider so that every
	 * field the rule refers to is available on the returned items. `FM` is added once no matter
	 * how many of the two synthetic fields the rule uses.
	 *
	 * @return string[]
	 */
	public function selectFor(int $entityTypeId, SearchRule $rule): array
	{
		$select = ['ID'];
		foreach ($rule->getFieldIds() as $fieldId)
		{
			array_push($select, ...$this->physicalFieldNames($fieldId));
		}

		return array_values(array_unique($select));
	}

	/**
	 * Original/normalized pairs of one rule field on one item — one pair per element for a
	 * multiple field, not one pair for the whole field. Always a list, even for a single-valued
	 * field: a multifield reader and a plain reader must look the same to the caller.
	 *
	 * A pair is present here as soon as a value was actually entered; dropped only when there was
	 * nothing there at all. Whether an entered value counts as "empty" for a given strictness
	 * level is not this method's decision — that depends on which form of the value the level
	 * compares by ({@see MatchStrictness::valueToCompare()}), known only to the caller.
	 * Values beyond the optional original-length limit are omitted before normalization.
	 *
	 * @return ValuePair[]
	 */
	public function valuesOf(Item $item, string $fieldId, ?int $maxOriginalLength = null): array
	{
		return match (true)
		{
			$fieldId === self::FIELD_PHONE => $this->multifieldValuesOf(
				$item,
				Phone::ID,
				ValueNormalizer::TYPE_PHONE,
				$maxOriginalLength,
			),
			$fieldId === self::FIELD_EMAIL => $this->multifieldValuesOf(
				$item,
				Email::ID,
				ValueNormalizer::TYPE_EMAIL,
				$maxOriginalLength,
			),
			$fieldId === self::FIELD_PERSON_NAME => $this->personNameValuesOf($item, $maxOriginalLength),
			isset(self::REQUISITE_COLUMNS[$fieldId]) => $this->requisiteValuesOf(
				$item,
				self::REQUISITE_COLUMNS[$fieldId],
				$maxOriginalLength,
			),
			default => $this->plainValuesOf($item, $fieldId, $maxOriginalLength),
		};
	}

	/** @return string[] the item's own columns one rule field needs read — usually one, not always */
	private function physicalFieldNames(string $fieldId): array
	{
		if ($fieldId === self::FIELD_PERSON_NAME)
		{
			return self::PERSON_NAME_COLUMNS;
		}

		return [$this->physicalFieldName($fieldId)];
	}

	private function physicalFieldName(string $fieldId): string
	{
		if (in_array($fieldId, [self::FIELD_PHONE, self::FIELD_EMAIL], true))
		{
			return Item::FIELD_NAME_FM;
		}

		// A requisite is not part of the item's own field set, so there is nothing of its own to
		// add to select(): valuesOf() reads it from RequisiteTable by the item's own id, and ID is
		// already unconditionally selected above.
		if (isset(self::REQUISITE_COLUMNS[$fieldId]))
		{
			return Item::FIELD_NAME_ID;
		}

		return $fieldId;
	}

	/**
	 * `Item::get()` of a multiple field — built-in (e.g. OBSERVERS) or a `MULTIPLE => 'Y'` user
	 * field alike — returns an array, not a scalar; a single `(string)` cast of it would silently
	 * read as the literal string "Array" and make every record with that field filled look like a
	 * match for every other. A multiple field therefore yields one pair per element instead.
	 *
	 * @return ValuePair[]
	 */
	private function plainValuesOf(Item $item, string $fieldId, ?int $maxOriginalLength): array
	{
		$raw = $item->get($fieldId);
		if (!is_array($raw))
		{
			return $this->pairFromScalar($raw, $maxOriginalLength);
		}

		$pairs = [];
		foreach ($raw as $element)
		{
			foreach ($this->pairFromScalar($element, $maxOriginalLength) as $pair)
			{
				$pairs[] = $pair;
			}
		}

		return $pairs;
	}

	/**
	 * One value, turned into a pair if it can be meaningfully read as text. A value that is itself
	 * a nested structure — an array element of a multiple field, for instance — cannot, and yields
	 * an empty list rather than the string "Array".
	 *
	 * A boolean is a value in its own right, not emptiness in disguise: `false` ("Available to
	 * everyone: no", "Participates in export: no") must still give two matching records a pair to
	 * agree on. `(bool)` is checked before the empty-string drop below precisely so `false` — whose
	 * chosen form is "0", not "" — never falls into it.
	 *
	 * A `Stringable` object (e.g. `\Bitrix\Main\Type\DateTime`, the actual runtime value behind a
	 * field the CRM field model declares `string`, such as `LAST_COMMUNICATION_TIME`) is read
	 * through its own `__toString()`, the same conversion an implicit `(string)` cast would have
	 * used — a non-stringable object has no such fallback and, like a nested array, contributes
	 * nothing rather than a meaningless value.
	 *
	 * @return ValuePair[]
	 */
	public function pairFromScalar(mixed $raw, ?int $maxOriginalLength = null): array
	{
		$original = match (true)
		{
			is_string($raw) => $raw,
			is_int($raw), is_float($raw) => (string)$raw,
			is_bool($raw) => $raw ? '1' : '0',
			$raw instanceof \Stringable => (string)$raw,
			default => null,
		};

		if ($original === null || $original === '')
		{
			return [];
		}
		if ($this->isOverOriginalLengthLimit($original, $maxOriginalLength))
		{
			return [];
		}

		return [new ValuePair($original, ValueNormalizer::normalize($original, '', $maxOriginalLength))];
	}

	private function isOverOriginalLengthLimit(string $value, ?int $maxOriginalLength): bool
	{
		return $maxOriginalLength !== null && mb_strlen($value, 'UTF-8') > $maxOriginalLength;
	}

	/**
	 * One pass over the multifield's values, one pair per element. Deduplicated by the pair as a
	 * whole — original and normalized form together — not by the normalized form alone: two
	 * differently-written phones that normalize the same way are two distinct original values and
	 * both must survive, for `exact` to be able to tell them apart later.
	 *
	 * @return ValuePair[]
	 */
	private function multifieldValuesOf(
		Item $item,
		string $multifieldTypeId,
		string $normalizerType,
		?int $maxOriginalLength
	): array
	{
		$collection = $item->get(Item::FIELD_NAME_FM);
		if (!$collection instanceof \Bitrix\Crm\Multifield\Collection)
		{
			return [];
		}

		$pairs = [];
		$seen = [];
		foreach ($collection->filterByType($multifieldTypeId)->getAll() as $multifieldValue)
		{
			$raw = $multifieldValue->getValue();
			if ($raw === null || $raw === '')
			{
				continue;
			}
			if ($this->isOverOriginalLengthLimit($raw, $maxOriginalLength))
			{
				continue;
			}

			$normalized = ValueNormalizer::normalize($raw, $normalizerType, $maxOriginalLength);
			$dedupKey = $raw . "\0" . $normalized;
			if (isset($seen[$dedupKey]))
			{
				continue;
			}

			$seen[$dedupKey] = true;
			$pairs[] = new ValuePair($raw, $normalized);
		}

		return $pairs;
	}

	/**
	 * Every value of one requisite column (RQ_INN, RQ_KPP or RQ_OGRN) across every requisite row
	 * bound to the item — a contact or company can have more than one requisite (e.g. several
	 * legal entities attached to the same card, `b_crm_requisite` carries no uniqueness on
	 * (ENTITY_TYPE_ID, ENTITY_ID)), so this reads the same way a multifield does: one pair per row.
	 *
	 * No owner permission check is applied here on purpose — none is needed. This is reached only
	 * for an $item the selection layer already resolved for the acting user
	 * ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\LegacyItemSelector}, the only
	 * selector contact and company ever go through), the same precondition FM.PHONE / FM.EMAIL
	 * already rely on above. Querying RequisiteTable unfiltered by owner would be wrong on its
	 * own, unscoped to an already-permitted item id it is not.
	 *
	 * @return ValuePair[]
	 */
	/**
	 * Whether a type carries a person's name at all. Asked of the field collection rather than
	 * listed by entity type: contact and lead have these boxes today, and a type that grows them
	 * later should get the field without this class being edited again.
	 */
	private function hasPersonName(\Bitrix\Crm\Service\Factory $factory): bool
	{
		$fields = $factory->getFieldsCollection();
		foreach (self::PERSON_NAME_COLUMNS as $column)
		{
			if (!$fields->hasField($column))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * One person, in every form their card can be recognised by ({@see PersonNameForms}).
	 *
	 * All forms share one original — the name as the card holds it — while the normalized halves
	 * differ. That keeps the result screen honest (it shows what is actually written on the card,
	 * not a sorted or abbreviated reconstruction of it) and leaves `exact` meaning what it says:
	 * it compares originals, so it still only agrees with a card written the very same way.
	 *
	 * @return ValuePair[]
	 */
	private function personNameValuesOf(Item $item, ?int $maxOriginalLength): array
	{
		$parts = [];
		foreach (self::PERSON_NAME_COLUMNS as $column)
		{
			$raw = $item->get($column);
			$part = is_scalar($raw) ? (string)$raw : '';
			if ($this->isOverOriginalLengthLimit($part, $maxOriginalLength))
			{
				return [];
			}

			$parts[] = $part;
		}

		$original = trim(implode(' ', array_filter($parts, static fn(string $p): bool => trim($p) !== '')));
		if ($original === '')
		{
			return [];
		}
		if ($this->isOverOriginalLengthLimit($original, $maxOriginalLength))
		{
			return [];
		}

		$pairs = [];
		foreach (PersonNameForms::formsOf($parts[0], $parts[1], $parts[2]) as $shape => $form)
		{
			$pairs[] = new ValuePair($original, $form, $shape);
		}

		return $pairs;
	}

	private function requisiteValuesOf(Item $item, string $column, ?int $maxOriginalLength): array
	{
		$pairs = [];
		$seen = [];
		foreach ($this->requisiteRowsOf($item) as $row)
		{
			$raw = (string)($row[$column] ?? '');
			if ($raw === '')
			{
				continue;
			}
			if ($this->isOverOriginalLengthLimit($raw, $maxOriginalLength))
			{
				continue;
			}

			$normalized = ValueNormalizer::normalize($raw, ValueNormalizer::TYPE_REQUISITE, $maxOriginalLength);
			$dedupKey = $raw . "\0" . $normalized;
			if (isset($seen[$dedupKey]))
			{
				continue;
			}

			$seen[$dedupKey] = true;
			$pairs[] = new ValuePair($raw, $normalized);
		}

		return $pairs;
	}

	/**
	 * Loads the requisites of a whole portion of items at once, for callers that know the portion
	 * up front — {@see SearchRunner}, which passes the one it is about to key. Without it every
	 * record costs its own `b_crm_requisite` round-trip: a rule on RQ.INN over a type of 150 000
	 * companies meant 150 000 of them, while every other heavy read of this feature is batched.
	 *
	 * The cache is replaced, not added to: a pass keys each item once and never returns to it, so
	 * carrying earlier portions along would only grow in memory for the rest of the run.
	 *
	 * @param Item[] $items
	 */
	public function prefetchRequisites(SearchRule $rule, array $items): void
	{
		if (!$this->ruleReadsRequisites($rule))
		{
			return;
		}

		$this->requisiteRowsCache = [];

		$entityIdsByOwnerType = [];
		foreach ($items as $item)
		{
			if (in_array($item->getEntityTypeId(), self::REQUISITE_OWNER_TYPES, true))
			{
				$entityIdsByOwnerType[$item->getEntityTypeId()][] = $item->getId();
			}
		}

		foreach ($entityIdsByOwnerType as $entityTypeId => $entityIds)
		{
			$this->loadRequisiteRows($entityTypeId, array_unique($entityIds));
		}
	}

	private function ruleReadsRequisites(SearchRule $rule): bool
	{
		foreach ($rule->getConditions() as $condition)
		{
			if (isset(self::REQUISITE_COLUMNS[$condition->fieldId]))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Cached for the lifetime of this catalog instance: a rule with two or three requisite
	 * conditions would otherwise re-read the same item's requisites once per condition. Falls back
	 * to a single-item read for callers that did not prefetch the portion.
	 *
	 * @return array<int, array{RQ_INN: string, RQ_KPP: string, RQ_OGRN: string}>
	 */
	private function requisiteRowsOf(Item $item): array
	{
		$cacheKey = $item->getEntityTypeId() . ':' . $item->getId();
		if (!isset($this->requisiteRowsCache[$cacheKey]))
		{
			$this->loadRequisiteRows($item->getEntityTypeId(), [$item->getId()]);
		}

		return $this->requisiteRowsCache[$cacheKey] ?? [];
	}

	/**
	 * Every id asked for gets an entry, including the ones with no requisites at all — otherwise
	 * they would each fall through to a single-item read that finds the same nothing again.
	 *
	 * @param int[] $entityIds
	 */
	private function loadRequisiteRows(int $entityTypeId, array $entityIds): void
	{
		foreach ($entityIds as $entityId)
		{
			$this->requisiteRowsCache[$entityTypeId . ':' . $entityId] = [];
		}

		foreach (array_chunk($entityIds, self::REQUISITE_READ_CHUNK_SIZE) as $chunk)
		{
			$rows = RequisiteTable::query()
				->setSelect([...array_values(self::REQUISITE_COLUMNS), 'ENTITY_ID'])
				->where('ENTITY_TYPE_ID', $entityTypeId)
				->whereIn('ENTITY_ID', $chunk)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$this->requisiteRowsCache[$entityTypeId . ':' . (int)$row['ENTITY_ID']][] = $row;
			}
		}
	}
}
