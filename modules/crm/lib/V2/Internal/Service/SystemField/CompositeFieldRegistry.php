<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\EditorAdapter;
use Bitrix\Crm\Service\ParentFieldManager;
use Bitrix\Crm\UtmTable;
use Bitrix\Crm\V2\Internal\Entity\SystemField\DerivedNames;
use Bitrix\Crm\V2\Internal\Service\Item\FieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldDerivedNames;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * What has to disappear together with a hidden system field: every name the surfaces of CRM show it
 * under, and every composite field of the card whose value it is a part of.
 *
 * Two relations live here and must not be confused:
 *
 * - representations - one field is spelled by many names (a column of a list, a column of an export, a
 *   field of a filter, a key of REST, a key of a tile of a kanban). The field is hidden, all of them go;
 * - parts - a composite field of the card is made of several fields of the registry (the client is a
 *   company and contacts). The composite is hidden as soon as ANY part of it is, and that is a
 *   deliberate difference from the neighbouring check of the card, which calls a composite unavailable
 *   only when every part is ({@see \Bitrix\Crm\Integration\UI\EntityEditor\UnavailableFieldsChecker}):
 *   there the subject is the right to a related entity, here it is a value leaking out.
 *
 * There is no hand-written list of the fields anywhere: the names are read from the sources the rest of
 * CRM already keeps them in, so a field that grows a new representation cannot leave the registry
 * behind quietly.
 *
 * - the dictionaries of the entity type ({@see FieldNameMap}) give the name the old surfaces speak -
 *   the grid, the export, the filter and REST 2.0 all use it;
 * - the field registry of REST v3 ({@see FieldRegistry::getFields()}) gives the camelCase keys, several
 *   of them per field where the factory keeps the values in one column;
 * - the naming rule of the links to a parent entity gives the keys `related*` and `related*Id`
 *   ({@see \Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ItemDtoMapper});
 * - the descriptor of the client field of the card declares its parts in `data.compound`
 *   ({@see EditorAdapter::getClientField()}), and the metadata of an amount declares the currency field
 *   it is shown with (`SETTINGS['currencyFieldName']`) - the map of names hands it over
 *   ({@see FieldNameMap::fieldSettings()}), because it is the one that reads the dictionary of the
 *   factory anyway;
 * - the select of the legacy class of the entity ({@see \CCrmDeal::GetFields()} and its siblings) gives
 *   the aliases of the row the legacy cards are read with: a key read through a join belongs to the
 *   field the join goes by ({@see self::addLegacySelectAliases()}).
 *
 * The composite fields of the legacy cards of a contact and of a company, the fields the factory computes
 * out of others, the collections of the bindings the modern read path loads and the keys a legacy card
 * computes for itself are declared by hand: they live in the code of a component or of a class of a field
 * and are declared by no metadata.
 *
 * Two more sections are declared by hand, each because no source of names covers it. The first is the
 * divergence between the registry of the fields of REST v3 and the schema the surface really publishes
 * ({@see self::REST_V3_KEYS_BESIDE_A_KEY}, {@see self::REST_V3_KEYS_WITHOUT_A_KEY}): the answer is
 * serialized from a generated DTO, and the names it spells differently are known to no dictionary. The
 * second is the keys of a tile of a kanban: the names are literals of the assembly of an item
 * ({@see \Bitrix\Crm\Kanban}), the link to the field appears while the keys of the row are renamed
 * ({@see \Bitrix\Crm\Kanban\Entity::prepareItemCommonFields()}), and the field the date of a tile comes
 * from belongs to the descendant of each entity type. The declaration is guarded by the test instead: a
 * key that shows up in the assembly and is declared nowhere turns it red. The columns of the legacy lists
 * that name a field in their own way are the third such section ({@see self::LEGACY_LIST_COLUMNS}), guarded
 * the same way by the test of those lists: a column of their headers that folds to no field and is not
 * written down as carrying none turns it red.
 *
 * A pair of a tile is not a full cover of the key it names. `price` carries the value of a field of the
 * user when the entity type has one configured ({@see \Bitrix\Crm\Kanban\Entity::getCustomPriceFieldName()}),
 * and that case belongs to the visibility of the fields of the user; the same holds where a tile falls
 * back to a second field of its own (the date of a quote), which is written down next to the
 * declaration.
 *
 * The registry makes no write and reads no setting: it is knowledge about names, and who is allowed to
 * see what is decided elsewhere.
 *
 * @internal
 */
final class CompositeFieldRegistry
{
	private const LAYER_GRID = 'gridColumns';
	private const LAYER_EXPORT = 'exportColumns';
	private const LAYER_FILTER = 'filterFields';
	private const LAYER_REST_V3 = 'restV3Keys';
	private const LAYER_REST_20 = 'rest20Keys';
	private const LAYER_KANBAN = 'kanbanTileKeys';
	private const LAYER_AGGREGATE = 'aggregateFlags';

	/** The column of a list the client field of the card affects, `data.affectedFields` of its descriptor. */
	private const CLIENT_INFO_SUFFIX = '_INFO';

	/**
	 * The parts of the client field of the card. `data.compound` of the descriptor names the company and
	 * the multiple spelling of the contacts; the single spelling stands for the same binding, so hiding
	 * it hides the client as well.
	 *
	 * @var list<string>
	 */
	private const CLIENT_PARTS = [
		Item::FIELD_NAME_COMPANY_ID,
		Item::FIELD_NAME_CONTACT_IDS,
		Item::FIELD_NAME_CONTACT_ID,
	];

	/**
	 * The composite money fields of the card: the amount they show and the name the card gives them. The
	 * second part of such a field - the currency - is not written here but read from the metadata of the
	 * amount, which the map of names keeps from the dictionary of the factory.
	 *
	 * @var array<string, string> canonical name of the amount => name of the field of the card
	 */
	private const MONEY_CARD_FIELDS = [
		Item::FIELD_NAME_OPPORTUNITY => EditorAdapter::FIELD_OPPORTUNITY,
		Item::FIELD_NAME_OPPORTUNITY_ACCOUNT => EditorAdapter::FIELD_ACCOUNT_OPPORTUNITY,
		Item\Company::FIELD_NAME_REVENUE => self::REVENUE_CARD_FIELD,
	];

	/** The money field of the legacy card of a company ({@see \CCrmCompanyDetailsComponent}). */
	private const REVENUE_CARD_FIELD = 'REVENUE_WITH_CURRENCY';

	/**
	 * The parts of the block of the files of a quote card
	 * ({@see \Bitrix\Crm\Service\Factory\Quote::getEditorAdapter()}): one control shows the attached files
	 * out of their identifiers and the type of their storage.
	 *
	 * @var list<string>
	 */
	private const FILES_PARTS = [
		Item\Quote::FIELD_NAME_STORAGE_ELEMENTS,
		Item\Quote::FIELD_NAME_STORAGE_TYPE,
	];

	/**
	 * The client field of the legacy cards of a contact and of a company. It is named after the other side
	 * of the binding it shows, and its descriptor declares the parts in `data.compound` the way the client
	 * field of the other cards does.
	 *
	 * @var array<int, array<string, list<string>>> entityTypeId => name of the field of the card => parts
	 */
	private const LEGACY_CLIENT_CARD_FIELDS = [
		EntityType::CONTACT => ['COMPANY' => [Item::FIELD_NAME_COMPANY_ID, Item\Contact::FIELD_NAME_COMPANY_IDS]],
		EntityType::COMPANY => ['CONTACT' => [Item::FIELD_NAME_CONTACT_IDS, Item::FIELD_NAME_CONTACT_ID]],
	];

	/**
	 * The single and the multiple spelling of one binding. They are two fields of the registry and are
	 * configured one without the other, yet each carries the value of the other - the single one is the
	 * first of the multiple ones. So each is a part of the other: whichever is hidden, both go, with the
	 * aliases of the row and the client field of the card they are parts of.
	 *
	 * @var list<array{string, string}> single spelling, multiple spelling
	 */
	private const BINDING_SPELLINGS = [
		[Item::FIELD_NAME_CONTACT_ID, Item::FIELD_NAME_CONTACT_IDS],
		[Item::FIELD_NAME_COMPANY_ID, Item\Contact::FIELD_NAME_COMPANY_IDS],
	];

	/**
	 * The collections of the bindings to the client the modern read path loads a record with. Every key of
	 * REST v3 the contacts or the companies are asked by (`contactsId`, `contactId`, `contacts`,
	 * `companiesId`, `companies`) becomes the collection on the way to the provider
	 * ({@see \Bitrix\Crm\V2\Internal\Service\Item\ItemFieldMapper}), and the identifiers of the answer are
	 * read out of it - so the collection carries the value of the bindings and is a composite of them. Its
	 * key is the one a closed binding is rejected and cut by.
	 *
	 * @var array<string, list<string>> name of the collection => the bindings it carries
	 */
	private const BINDING_COLLECTIONS = [
		Item::FIELD_NAME_CONTACT_BINDINGS => [Item::FIELD_NAME_CONTACT_IDS, Item::FIELD_NAME_CONTACT_ID],
		Item\Contact::FIELD_NAME_COMPANY_BINDINGS => [
			Item\Contact::FIELD_NAME_COMPANY_IDS,
			Item::FIELD_NAME_COMPANY_ID,
		],
	];

	/**
	 * The fields the factory computes on save out of other fields ({@see \Bitrix\Crm\Field\FullName},
	 * {@see \Bitrix\Crm\Field\BirthdaySort}). Such a field repeats its sources, so it is a composite of
	 * them. The full name counts the second name in: its view on a legacy card, the formatted name, is
	 * built from all three.
	 *
	 * @var array<string, list<string>> computed field => the fields it is computed from
	 */
	private const COMPUTED_FIELDS = [
		Item::FIELD_NAME_FULL_NAME => [
			Item::FIELD_NAME_NAME,
			Item::FIELD_NAME_SECOND_NAME,
			Item::FIELD_NAME_LAST_NAME,
		],
		Item::FIELD_NAME_BIRTHDAY_SORT => [Item::FIELD_NAME_BIRTHDATE],
	];

	/**
	 * The keys a legacy card computes for its values out of a field, beside the row of the query.
	 *
	 * @var array<string, list<string>> canonical name => keys of the values of the card
	 */
	private const LEGACY_CARD_VALUE_KEYS = [
		Item::FIELD_NAME_FULL_NAME => ['FORMATTED_NAME'],
		// The name of the bound contact a legacy list formats out of the aliases of its row.
		Item::FIELD_NAME_CONTACT_ID => ['CONTACT_FORMATTED_NAME'],
	];

	/**
	 * The legacy classes whose select describes the row the legacy cards, lists and exports read an entity
	 * from.
	 *
	 * @var array<int, class-string>
	 */
	private const LEGACY_SELECT_SOURCES = [
		EntityType::DEAL => \CCrmDeal::class,
		EntityType::LEAD => \CCrmLead::class,
		EntityType::CONTACT => \CCrmContact::class,
		EntityType::COMPANY => \CCrmCompany::class,
		EntityType::QUOTE => \CCrmQuote::class,
	];

	/**
	 * The columns of the legacy lists ({@see \CCrmViewHelper} and the components `crm.<entity>.list`) that
	 * show a field under a name of their own. The lists assemble their headers as literal arrays and no
	 * metadata names these columns, so they are declared here; the rest of the columns of those lists are
	 * the legacy names and the aliases of the row, which the other sources already give. The export of a
	 * list is built from the same headers, so each column is a column of the export as well.
	 *
	 * @var array<string, list<string>> canonical or composite name => columns of a list
	 */
	private const LEGACY_LIST_COLUMNS = [
		Item::FIELD_NAME_CREATED_BY => ['CREATED_BY'],
		Item::FIELD_NAME_UPDATED_BY => ['MODIFY_BY'],
		Item::FIELD_NAME_ASSIGNED => ['ASSIGNED_BY'],
		Item::FIELD_NAME_MOVED_BY => ['MOVED_BY'],
		EditorAdapter::FIELD_OPPORTUNITY => ['SUM'],
		self::ADDRESS_FIELD => ['FULL_ADDRESS'],
		self::LEGAL_ADDRESS_FIELD => ['FULL_REG_ADDRESS'],
	];

	/**
	 * The columns of the legacy lists named after the entity type they belong to: `DEAL_CLIENT`,
	 * `LEAD_FORMATTED_NAME`. The client field of the legacy card of a contact and of a company is shown the
	 * same way, under its own name after the name of the entity type (`CONTACT_COMPANY`).
	 *
	 * @var array<string, string> canonical or composite name => suffix after the name of the entity type
	 */
	private const LEGACY_LIST_COLUMNS_OF_THE_ENTITY = [
		EditorAdapter::FIELD_CLIENT => '_CLIENT',
		Item::FIELD_NAME_FULL_NAME => '_FORMATTED_NAME',
	];

	/**
	 * The composite columns of the legacy lists: one column shows several bindings at once (the links of
	 * a quote to its client, lead and deal), so it is hidden as soon as any of them is.
	 *
	 * @var array<int, array<string, list<string>>> entityTypeId => column => parts
	 */
	private const LEGACY_LIST_COMPOSITES = [
		EntityType::QUOTE => [
			'ENTITIES_LINKS' => [
				Item::FIELD_NAME_CONTACT_ID,
				Item::FIELD_NAME_CONTACT_IDS,
				Item::FIELD_NAME_COMPANY_ID,
				Item::FIELD_NAME_LEAD_ID,
				Item\Quote::FIELD_NAME_DEAL_ID,
			],
		],
	];

	/** The address of a contact, a company and a lead, and the legal address of a company. */
	private const ADDRESS_FIELD = 'ADDRESS';
	private const LEGAL_ADDRESS_FIELD = 'ADDRESS_LEGAL';

	/** The primary key of the table of the entity; the alias of the table is a constant of the legacy class. */
	private const LEGACY_PRIMARY_KEY = 'ID';

	/** The key of the metadata of a field that names the currency field of an amount. */
	private const CURRENCY_FIELD_SETTING = 'currencyFieldName';

	/**
	 * The keys of a tile of a kanban, one canonical name at a time.
	 *
	 * `contactType` belongs to the composite client and not to the company and the contact separately:
	 * the value comes from whichever of the two is filled in, so a pair on each of them would leave the
	 * key belonging to two fields at once. On the composite the rule of the parts does the same job -
	 * the contact or the company is hidden, the mark of the owner of the communication goes with it.
	 *
	 * @var array<string, list<string>> canonical name => keys of the tile
	 */
	private const KANBAN_TILE_KEYS = [
		Item::FIELD_NAME_OPPORTUNITY => ['price', 'price_formatted', 'entity_price'],
		Item::FIELD_NAME_CURRENCY_ID => ['currency', 'entity_currency'],
		Item::FIELD_NAME_TITLE => ['name'],
		Item::FIELD_NAME_ASSIGNED => ['assignedBy'],
		Item::FIELD_NAME_UPDATED_BY => ['modifyById'],
		Item::FIELD_NAME_CREATED_TIME => ['dateCreate'],
		Item::FIELD_NAME_CONTACT_ID => ['contactId'],
		Item::FIELD_NAME_COMPANY_ID => ['companyId'],
		Item::FIELD_NAME_STAGE_ID => ['columnId'],
		EditorAdapter::FIELD_CLIENT => ['contactType'],
	];

	/**
	 * The names the dialog of the fields of a kanban and the set of a tile give the views of a field no source
	 * of names spells: the moment and the author of the last activity are shown by switches of their own.
	 * The dialog speaks the dictionary of the filter, so the names join that layer.
	 *
	 * @var array<string, list<string>> canonical name => names of the dialog of the fields
	 */
	private const KANBAN_FIELD_NAMES = [
		Item::FIELD_NAME_LAST_ACTIVITY_TIME => ['LAST_ACTIVITY_BY_TIME'],
		Item::FIELD_NAME_LAST_ACTIVITY_BY => ['LAST_ACTIVITY_BY_USER_AVATAR'],
	];

	/** The date of a tile: the key itself is common, the field behind it belongs to the entity type. */
	private const KANBAN_TILE_DATE_KEY = 'date';

	/**
	 * The field the date of a tile is taken from. A deal and a lead show the moment of creation, an
	 * entity type built on the smart process API does the same, and a quote shows the date it begins on -
	 * falling back to the moment of creation when no date of beginning is filled in. That fall-back is
	 * left uncovered knowingly: a key belongs to one field, and the field of the quote is the date it
	 * begins on.
	 *
	 * An entity type that is not here has no date on its tile at all - the kanban of a contact and of a
	 * company fills no such row.
	 *
	 * @var array<int, string> entityTypeId => canonical name
	 */
	private const KANBAN_TILE_DATE_FIELDS = [
		EntityType::DEAL => Item::FIELD_NAME_CREATED_TIME,
		EntityType::LEAD => Item::FIELD_NAME_CREATED_TIME,
		EntityType::QUOTE => Item::FIELD_NAME_BEGIN_DATE,
	];

	/** The prefix and the suffix the keys of REST v3 of a link to a parent entity are built with. */
	private const RELATED_PREFIX = 'related';
	private const RELATED_ID_SUFFIX = 'Id';

	/**
	 * The keys REST v3 publishes beside a key of the field registry, measured against the schema of the
	 * endpoint 09.09.2026. The registry of the fields of V2 is not the source the surface publishes: the
	 * answer is serialized from the generated DTO, and where the two spell the same field differently the
	 * key of the DTO reaches nobody through the registry. Three shapes of divergence live here:
	 *
	 * - a renamed field - the registry says `beginDate`, the DTO publishes `beginTime`;
	 * - the twin of an identifier - the registry keeps one of the pair (`industry`, `honorific`,
	 *   `observers`) and the DTO publishes both the value and the identifier next to it;
	 * - a related entity shown next to the identifier that points at it (`company` next to `companyId`),
	 *   declared on the DTO by `Bitrix\Rest\V3\Attribute\RelationToOne` and `...\RelationToMany`. Such an
	 *   object carries the data of the entity whose field is closed, so it goes with the field: a closed
	 *   `companyId` that leaves `company` in the schema hides nothing.
	 *
	 * The key of the table is the key of the registry, not the canonical name: it is what makes a row
	 * belong to the entity types that really have the field, whatever each of them calls it (`stageId` is
	 * `STAGE_ID` of a deal and of a lead, and no field of a company). A row whose key the entity type
	 * does not know adds nothing.
	 *
	 * @var array<string, list<string>> key of the field registry => keys the schema publishes beside it
	 */
	private const REST_V3_KEYS_BESIDE_A_KEY = [
		'beginDate' => ['beginTime'],
		'closeDate' => ['closeTime'],
		'birthdate' => ['birthdayTime'],
		'honorific' => ['honorificId'],
		'industry' => ['industryId'],
		'employees' => ['employeesId'],
		'observers' => ['observersId'],
		'assignedById' => ['assignedBy'],
		'categoryId' => ['category'],
		'companyId' => ['company'],
		'createdById' => ['createdBy'],
		'currencyId' => ['currency'],
		'lastActivityById' => ['lastActivityBy'],
		'leadId' => ['lead'],
		'movedById' => ['movedBy'],
		'myCompanyId' => ['myCompany'],
		'previousStageId' => ['previousStage'],
		'quoteId' => ['quote'],
		'sourceId' => ['source'],
		'stageId' => ['stage'],
		'stageSemanticId' => ['stageSemantic'],
		'typeId' => ['type'],
		'updatedById' => ['updatedBy'],
		'webformId' => ['webform'],
	];

	/**
	 * The keys of REST v3 of a field the registry of the fields has no key for at all: the bindings to
	 * the client are kept in the registry as `contactBindings` and `companyBindings`, which stand for the
	 * rows of the binding table and not for the field the setting is addressed by, and the last
	 * communication reaches the schema as a block of times rather than as a field of its own. The collections
	 * themselves go with the bindings they carry as composites ({@see self::BINDING_COLLECTIONS}).
	 *
	 * These rows are keyed by the canonical name, because there is no key to hang them on. Without them
	 * closing the field takes nothing out of the schema - the field has no name on this surface, and the
	 * names it is really shown under belong to nobody.
	 *
	 * @var array<string, list<string>> canonical name => keys of REST v3 the schema publishes for it
	 */
	private const REST_V3_KEYS_WITHOUT_A_KEY = [
		Item::FIELD_NAME_CONTACT_ID => ['contactId', 'contact'],
		Item::FIELD_NAME_CONTACT_IDS => ['contactsId', 'contacts'],
		Item\Contact::FIELD_NAME_COMPANY_IDS => ['companiesId', 'companies'],
		Item::FIELD_LAST_COMMUNICATION_TIME => ['lastCommunication'],
	];

	/**
	 * Where the keys of a field the entity type does not have go instead. A company publishes the single
	 * contact of the client and keeps no field `CONTACT_ID` of its own: without this the names of the
	 * single spelling would belong to nobody, and closing the contacts of a company would leave the
	 * first of them in the answer.
	 *
	 * @var array<string, string> canonical name the entity type lacks => the name that takes its keys
	 */
	private const REST_V3_KEYS_FALL_BACK_TO = [
		Item::FIELD_NAME_CONTACT_ID => Item::FIELD_NAME_CONTACT_IDS,
	];

	private readonly FieldNameMap $fieldNameMap;

	/** @var list<DerivedNamesProvider> */
	private readonly array $providers;

	/** @var array<int, array<string, DerivedNames>> entityTypeId => canonicalName => names */
	private array $derivedNames = [];

	/** @var array<int, array<string, string>> entityTypeId => derivedName => canonicalName */
	private array $canonicalByDerived = [];

	/** @var array<int, array<string, list<string>>> entityTypeId => compositeName => canonical names of the parts */
	private array $parts = [];

	/** @var array<int, array<string, list<string>>> entityTypeId => name of a part => composite names */
	private array $compositesByPart = [];

	/** @var array<int, array<string, true>> entityTypeId => names of the composite blocks of the card */
	private array $cardBlocks = [];

	/**
	 * @param list<DerivedNamesProvider>|null $providers the built-in list when omitted
	 */
	public function __construct(?FieldNameMap $fieldNameMap = null, ?array $providers = null)
	{
		$this->fieldNameMap = $fieldNameMap ?? ServiceLocator::getInstance()->get(FieldNameMap::class);
		$this->providers = $providers ?? self::builtInProviders();
	}

	/**
	 * The names the field is shown under. A field the registry knows nothing about answers with an empty
	 * set, and that is the defensive default: the registry declares what it knows and never guesses.
	 */
	public function getDerivedNames(EntityType $entityType, string $canonicalName): DerivedNames
	{
		return $this->derivedNames[$this->load($entityType)][$canonicalName] ?? new DerivedNames();
	}

	/**
	 * The field a derived name belongs to. A name that addresses a field of its own folds to itself and
	 * never to a field that merely shows it.
	 */
	public function getCanonicalNameByDerived(EntityType $entityType, string $derivedName): ?string
	{
		$entityTypeId = $this->load($entityType);

		if (isset($this->derivedNames[$entityTypeId][$derivedName]))
		{
			return $derivedName;
		}

		if (isset($this->canonicalByDerived[$entityTypeId][$derivedName]))
		{
			return $this->canonicalByDerived[$entityTypeId][$derivedName];
		}

		foreach ($this->providers as $provider)
		{
			$canonicalName = $provider->getCanonicalNameByDerived($entityType, $derivedName);
			if ($canonicalName !== null)
			{
				return $canonicalName;
			}
		}

		return $this->fieldNameMap->toCanonical($entityType, $derivedName);
	}

	/**
	 * The fields a composite field of the card is made of; an empty list for a field that is not
	 * composite.
	 *
	 * @return list<string>
	 */
	public function getParts(EntityType $entityType, string $canonicalName): array
	{
		return $this->parts[$this->load($entityType)][$canonicalName] ?? [];
	}

	/**
	 * The parts of a composite block a card shows as one field - the client, the client of a contact and
	 * of a company, an amount with its currency, the utm tags, the files of a quote. The administrator
	 * meets such a block in the card and configures it there, so a setting of the block is a setting of all
	 * of its parts. Any other name, a composite of another kind among them (a collection of bindings, a
	 * computed field, a column of a legacy list), answers with an empty list: no card shows it as a field to
	 * configure.
	 *
	 * @return list<string>
	 */
	public function getCardBlockParts(EntityType $entityType, string $name): array
	{
		$entityTypeId = $this->load($entityType);

		return isset($this->cardBlocks[$entityTypeId][$name]) ? $this->getParts($entityType, $name) : [];
	}

	/**
	 * The parts of the client field of the card a copy takes from its source when the client is hidden.
	 * A hidden part takes the visible ones out of the form along with it: with the company hidden the
	 * contacts do not reach the form either, and the other way round. The single spelling of the contacts
	 * is left out where the multiple one is there - both stand for the same bindings.
	 *
	 * @param list<string> $unavailableCanonicalNames
	 * @return list<string>
	 */
	public function partsOfTheHiddenClient(EntityType $entityType, array $unavailableCanonicalNames): array
	{
		if (!in_array(EditorAdapter::FIELD_CLIENT, $unavailableCanonicalNames, true))
		{
			return [];
		}

		$parts = $this->getParts($entityType, EditorAdapter::FIELD_CLIENT);
		if (in_array(Item::FIELD_NAME_CONTACT_IDS, $parts, true))
		{
			$parts = array_diff($parts, [Item::FIELD_NAME_CONTACT_ID]);
		}

		return array_values($parts);
	}

	/**
	 * Every name of every layer that has to disappear once these fields are hidden: the fields
	 * themselves, the composite fields any of them is a part of, and all the representations of both.
	 *
	 * @param list<string> $unavailableCanonicalNames
	 * @return list<string>
	 */
	public function expandUnavailable(EntityType $entityType, array $unavailableCanonicalNames): array
	{
		$entityTypeId = $this->load($entityType);

		$hiddenFields = [];
		foreach ($unavailableCanonicalNames as $canonicalName)
		{
			$hiddenFields[$canonicalName] = true;

			foreach ($this->compositesByPart[$entityTypeId][$canonicalName] ?? [] as $compositeName)
			{
				$hiddenFields[$compositeName] = true;
			}
		}

		$names = [];
		foreach (array_keys($hiddenFields) as $canonicalName)
		{
			$names[$canonicalName] = true;
			foreach ($this->getDerivedNames($entityType, $canonicalName)->all() as $derivedName)
			{
				$names[$derivedName] = true;
			}
		}

		return array_keys($names);
	}

	/**
	 * The providers the foundation is built with. A block that owns names of its own adds its provider
	 * here as one line and changes nothing else; the order is the order they are asked in, and the first
	 * answer wins.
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
		if (!isset($this->derivedNames[$entityTypeId]))
		{
			$this->build($entityType, $entityTypeId);
		}

		return $entityTypeId;
	}

	private function build(EntityType $entityType, int $entityTypeId): void
	{
		$layers = [];
		foreach ($this->fieldNameMap->canonicalNames($entityType) as $canonicalName)
		{
			$layers[$canonicalName] = $this->namesOfTheOldLayers($entityType, $canonicalName);
		}

		$this->addRestV3Keys($entityType, $layers);
		$this->addParentLinkKeys($entityType, $layers);
		$this->addLegacySelectAliases($entityType, $layers);

		$parts = $this->addCardComposites($entityType, $layers);

		$this->addKanbanTileKeys($entityType, $layers);
		$this->addNamesOfTheProviders($entityType, $layers);

		$this->derivedNames[$entityTypeId] = $this->toDerivedNames($entityType, $layers);
		$this->canonicalByDerived[$entityTypeId] = self::reverseIndex($this->derivedNames[$entityTypeId]);
		$this->parts[$entityTypeId] = $parts;
		$this->compositesByPart[$entityTypeId] = self::compositesByPart($parts);
		$this->cardBlocks[$entityTypeId] = self::cardBlocks($entityType, $parts);
	}

	/**
	 * The composites of the card among the composites of the entity type ({@see self::getCardBlockParts()}).
	 *
	 * @param array<string, list<string>> $parts
	 * @return array<string, true>
	 */
	private static function cardBlocks(EntityType $entityType, array $parts): array
	{
		$names = [
			EditorAdapter::FIELD_CLIENT,
			EditorAdapter::FIELD_UTM,
			EditorAdapter::FIELD_FILES,
			...array_values(self::MONEY_CARD_FIELDS),
			...array_keys(self::LEGACY_CLIENT_CARD_FIELDS[$entityType->getId()] ?? []),
		];

		$blocks = [];
		foreach ($names as $name)
		{
			if (($parts[$name] ?? []) !== [])
			{
				$blocks[$name] = true;
			}
		}

		return $blocks;
	}

	/**
	 * The old surfaces of CRM speak the dictionary of the entity itself, so the grid, the export, the
	 * filter and REST 2.0 all show the field under its legacy name.
	 *
	 * @return array<string, list<string>> layer => names
	 */
	private function namesOfTheOldLayers(EntityType $entityType, string $canonicalName): array
	{
		$legacyName = $this->fieldNameMap->toLegacy($entityType, $canonicalName) ?? $canonicalName;

		return [
			self::LAYER_GRID => [$legacyName],
			self::LAYER_EXPORT => [$legacyName],
			self::LAYER_FILTER => [$legacyName],
			self::LAYER_REST_20 => [$legacyName],
		];
	}

	/**
	 * The keys of REST v3, read from the registry of the fields of the entity type. Several keys per
	 * field are normal there and are exactly what has to be collected: all the multifields of an entity
	 * sit on the single column `FM`, and each of them is a key of its own.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addRestV3Keys(EntityType $entityType, array &$layers): void
	{
		foreach (FieldRegistry::getInstance($entityType)->getFields() as $restV3Key => $descriptor)
		{
			$canonicalName = $this->fieldNameMap->toCanonical($entityType, $descriptor->ormName);
			if ($canonicalName === null || !isset($layers[$canonicalName]))
			{
				continue;
			}

			$layers[$canonicalName][self::LAYER_REST_V3][] = $restV3Key;
		}

		$this->addDivergentRestV3Keys($entityType, $layers);
	}

	/**
	 * The names the schema of REST v3 publishes and the registry of the fields does not, as
	 * {@see self::REST_V3_KEYS_BESIDE_A_KEY} and {@see self::REST_V3_KEYS_WITHOUT_A_KEY} declare them.
	 *
	 * The declaration is guarded by the test of the metadata of the fields of REST v3, which builds the
	 * published names from the endpoint and the addressable ones from this registry: a name the schema
	 * grows and nothing here covers turns it red, and so does a row that declares a divergence the
	 * registry of the fields turns out to give by itself.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addDivergentRestV3Keys(EntityType $entityType, array &$layers): void
	{
		foreach (self::REST_V3_KEYS_BESIDE_A_KEY as $knownKey => $publishedKeys)
		{
			$canonicalName = $this->fieldNameMap->toCanonical($entityType, $knownKey);
			if ($canonicalName === null || !isset($layers[$canonicalName]))
			{
				continue;
			}

			foreach ($publishedKeys as $publishedKey)
			{
				$layers[$canonicalName][self::LAYER_REST_V3][] = $publishedKey;
			}
		}

		foreach (self::REST_V3_KEYS_WITHOUT_A_KEY as $canonicalName => $publishedKeys)
		{
			$ownerName = isset($layers[$canonicalName])
				? $canonicalName
				: (self::REST_V3_KEYS_FALL_BACK_TO[$canonicalName] ?? null)
			;
			if ($ownerName === null || !isset($layers[$ownerName]))
			{
				continue;
			}

			foreach ($publishedKeys as $publishedKey)
			{
				$layers[$ownerName][self::LAYER_REST_V3][] = $publishedKey;
			}
		}
	}

	/**
	 * The links to a parent entity are named by a rule rather than declared: REST v3 shows the link
	 * itself as `related<Code>Id` and the entity behind it as `related<Code>`.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addParentLinkKeys(EntityType $entityType, array &$layers): void
	{
		foreach (array_keys($layers) as $canonicalName)
		{
			if (!ParentFieldManager::isParentFieldName($canonicalName))
			{
				continue;
			}

			$parentEntityTypeId = ParentFieldManager::getEntityTypeIdFromFieldName($canonicalName);
			if (!EntityType::isValid($parentEntityTypeId))
			{
				continue;
			}

			$code = EntityType::fromId($parentEntityTypeId)->getCode();
			if ($code === null)
			{
				continue;
			}

			$layers[$canonicalName][self::LAYER_REST_V3][] = self::RELATED_PREFIX . $code . self::RELATED_ID_SUFFIX;
			$layers[$canonicalName][self::LAYER_REST_V3][] = self::RELATED_PREFIX . $code;
		}
	}

	/**
	 * The composite fields of the card, with the parts each of them is assembled from. A composite is
	 * added only when the entity type has the fields it is made of: the card of a contact carries no
	 * amount, and a name nothing stands behind would fold a key into a field that does not exist.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 * @return array<string, list<string>> composite name => canonical names of its parts
	 */
	private function addCardComposites(EntityType $entityType, array &$layers): array
	{
		$parts = [];

		$clientParts = array_values(array_filter(
			self::CLIENT_PARTS,
			static fn (string $partName): bool => isset($layers[$partName]),
		));
		if ($clientParts !== [])
		{
			$parts[EditorAdapter::FIELD_CLIENT] = $clientParts;
			$layers[EditorAdapter::FIELD_CLIENT][self::LAYER_GRID][] =
				EditorAdapter::FIELD_CLIENT . self::CLIENT_INFO_SUFFIX;
		}

		foreach (self::MONEY_CARD_FIELDS as $amountName => $cardFieldName)
		{
			if (!isset($layers[$amountName]))
			{
				continue;
			}

			$currencyName = $this->currencyFieldName($entityType, $amountName);
			if ($currencyName === null || !isset($layers[$currencyName]))
			{
				continue;
			}

			$parts[$cardFieldName] = [$amountName, $currencyName];
			$layers[$cardFieldName] ??= [];
		}

		self::addComposite($parts, $layers, EditorAdapter::FIELD_UTM, UtmTable::getCodeList());
		// Only the quote has the fields of the storage, so only its card gets the block.
		self::addComposite($parts, $layers, EditorAdapter::FIELD_FILES, self::FILES_PARTS);

		foreach (self::LEGACY_CLIENT_CARD_FIELDS[$entityType->getId()] ?? [] as $cardFieldName => $partNames)
		{
			self::addComposite($parts, $layers, $cardFieldName, $partNames);
		}

		foreach (self::COMPUTED_FIELDS as $computedName => $partNames)
		{
			if (isset($layers[$computedName]))
			{
				self::addComposite($parts, $layers, $computedName, $partNames);
			}
		}

		foreach (self::BINDING_COLLECTIONS as $collectionName => $partNames)
		{
			if (isset($layers[$collectionName]))
			{
				self::addComposite($parts, $layers, $collectionName, $partNames);
			}
		}

		$this->addLegacyListColumns($entityType, $parts, $layers);

		foreach (self::LEGACY_CARD_VALUE_KEYS as $canonicalName => $valueKeys)
		{
			if (isset($layers[$canonicalName]))
			{
				$layers[$canonicalName][self::LAYER_FILTER] = [
					...($layers[$canonicalName][self::LAYER_FILTER] ?? []),
					...$valueKeys,
				];
			}
		}

		return self::withBindingSpellings($parts, $layers);
	}

	/**
	 * The columns of the legacy lists that name a field or a composite of the card in their own way, and
	 * the composite columns of those lists. A column of a field the entity type lacks is not declared.
	 *
	 * @param array<string, list<string>> $parts
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addLegacyListColumns(EntityType $entityType, array &$parts, array &$layers): void
	{
		// The legacy lists are the lists of the entity types read by a legacy class; the others have none.
		if (!isset(self::LEGACY_SELECT_SOURCES[$entityType->getId()]))
		{
			return;
		}

		$columnsByName = self::LEGACY_LIST_COLUMNS;
		$entityName = \CCrmOwnerType::ResolveName($entityType->getId());
		foreach (self::LEGACY_LIST_COLUMNS_OF_THE_ENTITY as $name => $suffix)
		{
			$columnsByName[$name][] = $entityName . $suffix;
		}
		foreach (array_keys(self::LEGACY_CLIENT_CARD_FIELDS[$entityType->getId()] ?? []) as $cardFieldName)
		{
			$columnsByName[$cardFieldName][] = $entityName . '_' . $cardFieldName;
		}

		foreach (self::LEGACY_LIST_COMPOSITES[$entityType->getId()] ?? [] as $column => $partNames)
		{
			self::addComposite($parts, $layers, $column, $partNames);
			$columnsByName[$column][] = $column;
		}

		foreach ($columnsByName as $name => $columns)
		{
			if (!isset($layers[$name]))
			{
				continue;
			}

			foreach ($columns as $column)
			{
				$layers[$name][self::LAYER_GRID][] = $column;
				$layers[$name][self::LAYER_EXPORT][] = $column;
			}
		}
	}

	/**
	 * Both spellings of a binding are parts of each other and of every composite either of them is a part
	 * of: the parts are unfolded one step only, so a composite made of the single spelling would otherwise
	 * stay while the multiple one is hidden.
	 *
	 * @param array<string, list<string>> $parts
	 * @param array<string, array<string, list<string>>> $layers
	 * @return array<string, list<string>>
	 */
	private static function withBindingSpellings(array $parts, array $layers): array
	{
		foreach (self::BINDING_SPELLINGS as $spellings)
		{
			[$singleName, $multipleName] = $spellings;
			if (!isset($layers[$singleName], $layers[$multipleName]))
			{
				continue;
			}

			foreach ($parts as $compositeName => $partNames)
			{
				if (array_intersect($spellings, $partNames) !== [])
				{
					$parts[$compositeName] = array_values(array_unique([...$partNames, ...$spellings]));
				}
			}

			$parts[$singleName] = [$multipleName];
			$parts[$multipleName] = [$singleName];
		}

		return $parts;
	}

	/**
	 * A composite made of the parts the entity type has; none of them there - no composite.
	 *
	 * @param array<string, list<string>> $parts
	 * @param array<string, array<string, list<string>>> $layers
	 * @param list<string> $partNames
	 */
	private static function addComposite(array &$parts, array &$layers, string $compositeName, array $partNames): void
	{
		$presentParts = array_values(array_filter(
			$partNames,
			static fn (string $partName): bool => isset($layers[$partName]),
		));
		if ($presentParts === [])
		{
			return;
		}

		$parts[$compositeName] = $presentParts;
		$layers[$compositeName] ??= [];
	}

	/**
	 * The aliases of the row of the legacy query. The legacy cards, lists and exports select an entity
	 * with every key its legacy class declares, and a key read through a join repeats the field the join
	 * goes by: `COMPANY_TITLE` of a deal is its company, `CREATED_BY_NAME` its creator. That field is the
	 * column of the entity the condition of the join names; a join by the primary key (an address) belongs
	 * to the only field among its keys. A key without a join that reads another column is a second name of
	 * that column (`ASSIGNED_BY`). A key that is a field of its own never becomes a view of another one.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addLegacySelectAliases(EntityType $entityType, array &$layers): void
	{
		$className = self::LEGACY_SELECT_SOURCES[$entityType->getId()] ?? null;
		if ($className === null)
		{
			return;
		}

		$tableAlias = (string)$className::TABLE_ALIAS;
		$keysByJoin = [];
		foreach ($className::GetFields() as $key => $description)
		{
			if (!is_string($key) || !is_array($description))
			{
				continue;
			}

			$join = (string)($description['FROM'] ?? '');
			if ($join !== '')
			{
				$keysByJoin[$join][] = $key;

				continue;
			}

			$column = self::columnOfTheEntity($tableAlias, (string)($description['FIELD'] ?? ''));
			if ($column !== null && $column !== $key)
			{
				$this->addLegacyAlias($entityType, $layers, $column, $key);
			}
		}

		foreach ($keysByJoin as $join => $keys)
		{
			$ownerName = self::columnTheJoinGoesBy($tableAlias, $join) ?? $this->theOnlyFieldAmong($entityType, $keys);
			if ($ownerName === null)
			{
				continue;
			}

			foreach ($keys as $key)
			{
				$this->addLegacyAlias($entityType, $layers, $ownerName, $key);
			}
		}
	}

	/**
	 * The legacy dictionary is the name of the field plus its fields of a filter, and the legacy query
	 * filters by every key of its row - so that is the layer an alias of the row belongs to. A legacy list
	 * shows a key of its row as a column of the same name (the parts of an address, the title of the
	 * company of a deal), and its export does the same, so the alias is a column of both as well. REST 2.0
	 * reads a record with the same legacy query ({@see \CCrmContactRestProxy}) and answers, filters and sorts
	 * by the keys of its row, so the alias is a key of that transport too.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addLegacyAlias(EntityType $entityType, array &$layers, string $ownerName, string $key): void
	{
		$canonicalName = $this->fieldNameMap->toCanonical($entityType, $ownerName);
		if ($canonicalName === null || !isset($layers[$canonicalName]))
		{
			return;
		}

		$fieldOfTheKey = $this->fieldNameMap->toCanonical($entityType, $key);
		if ($fieldOfTheKey !== null && $fieldOfTheKey !== $canonicalName)
		{
			return;
		}

		$layers[$canonicalName][self::LAYER_FILTER][] = $key;
		$layers[$canonicalName][self::LAYER_GRID][] = $key;
		$layers[$canonicalName][self::LAYER_EXPORT][] = $key;
		$layers[$canonicalName][self::LAYER_REST_20][] = $key;
	}

	/**
	 * @param list<string> $keys
	 */
	private function theOnlyFieldAmong(EntityType $entityType, array $keys): ?string
	{
		$fields = [];
		foreach ($keys as $key)
		{
			$canonicalName = $this->fieldNameMap->toCanonical($entityType, $key);
			if ($canonicalName !== null)
			{
				$fields[$canonicalName] = true;
			}
		}

		return count($fields) === 1 ? (string)array_key_first($fields) : null;
	}

	private static function columnOfTheEntity(string $tableAlias, string $expression): ?string
	{
		$pattern = '/^' . preg_quote($tableAlias, '/') . '\.([A-Z0-9_]+)$/';

		return preg_match($pattern, $expression, $match) === 1 ? $match[1] : null;
	}

	/** The one column of the entity the condition of a join names, other than the primary key. */
	private static function columnTheJoinGoesBy(string $tableAlias, string $join): ?string
	{
		preg_match_all('/\b' . preg_quote($tableAlias, '/') . '\.([A-Z0-9_]+)\b/', $join, $matches);
		$columns = array_values(array_diff(array_unique($matches[1]), [self::LEGACY_PRIMARY_KEY]));

		return count($columns) === 1 ? $columns[0] : null;
	}

	/**
	 * The currency field an amount is shown with, as the metadata of the field declares it. The metadata
	 * comes from the map of names: it reads the dictionary of the factory to build itself and keeps the
	 * settings of the fields from that read, so the registry costs no second rebuild of the dictionary.
	 */
	private function currencyFieldName(EntityType $entityType, string $canonicalName): ?string
	{
		$settings = $this->fieldNameMap->fieldSettings($entityType, $canonicalName);
		$currencyName = $settings[self::CURRENCY_FIELD_SETTING] ?? null;

		return is_string($currencyName) && $currencyName !== '' ? $currencyName : null;
	}

	/**
	 * The declared keys of a tile, reduced to the fields the entity type has. A possibility switched off
	 * leaves no field behind - a smart process without stages has no column of a kanban to key by - and a
	 * pair on a name the entity type does not know would fold the key into nothing. The names of the dialog
	 * of the fields ({@see self::KANBAN_FIELD_NAMES}) are reduced the same way.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addKanbanTileKeys(EntityType $entityType, array &$layers): void
	{
		foreach (self::KANBAN_TILE_KEYS as $canonicalName => $tileKeys)
		{
			if (!isset($layers[$canonicalName]))
			{
				continue;
			}

			foreach ($tileKeys as $tileKey)
			{
				$layers[$canonicalName][self::LAYER_KANBAN][] = $tileKey;
			}
		}

		$dateFieldName = self::kanbanTileDateField($entityType);
		if ($dateFieldName !== null && isset($layers[$dateFieldName]))
		{
			$layers[$dateFieldName][self::LAYER_KANBAN][] = self::KANBAN_TILE_DATE_KEY;
		}

		foreach (self::KANBAN_FIELD_NAMES as $canonicalName => $names)
		{
			if (isset($layers[$canonicalName]))
			{
				$layers[$canonicalName][self::LAYER_FILTER] = [
					...($layers[$canonicalName][self::LAYER_FILTER] ?? []),
					...$names,
				];
			}
		}
	}

	private static function kanbanTileDateField(EntityType $entityType): ?string
	{
		if ($entityType->isSmartProcessBasedApproach())
		{
			return Item::FIELD_NAME_CREATED_TIME;
		}

		return self::KANBAN_TILE_DATE_FIELDS[$entityType->getId()] ?? null;
	}

	/**
	 * The canonical names the providers add. Their derived names are asked for later, once every source
	 * of the foundation has spoken.
	 *
	 * @param array<string, array<string, list<string>>> $layers
	 */
	private function addNamesOfTheProviders(EntityType $entityType, array &$layers): void
	{
		foreach ($this->providers as $provider)
		{
			foreach ($provider->canonicalNames($entityType) as $canonicalName)
			{
				$layers[$canonicalName] ??= [];
			}
		}
	}

	/**
	 * @param array<string, array<string, list<string>>> $layers
	 * @return array<string, DerivedNames>
	 */
	private function toDerivedNames(EntityType $entityType, array $layers): array
	{
		$derivedNames = [];
		foreach ($layers as $canonicalName => $names)
		{
			$derivedNames[$canonicalName] = $this->askProviders($entityType, $canonicalName)
				?? new DerivedNames(
					gridColumns: self::layer($names, self::LAYER_GRID),
					exportColumns: self::layer($names, self::LAYER_EXPORT),
					filterFields: self::layer($names, self::LAYER_FILTER),
					restV3Keys: self::layer($names, self::LAYER_REST_V3),
					rest20Keys: self::layer($names, self::LAYER_REST_20),
					kanbanTileKeys: self::layer($names, self::LAYER_KANBAN),
					aggregateFlags: self::layer($names, self::LAYER_AGGREGATE),
				)
			;
		}

		return $derivedNames;
	}

	private function askProviders(EntityType $entityType, string $canonicalName): ?DerivedNames
	{
		foreach ($this->providers as $provider)
		{
			if (!$provider->supports($entityType, $canonicalName))
			{
				continue;
			}

			$derivedNames = $provider->getDerivedNames($entityType, $canonicalName);
			if ($derivedNames !== null)
			{
				return $derivedNames;
			}
		}

		return null;
	}

	/**
	 * @param array<string, list<string>> $names
	 * @return list<string>
	 */
	private static function layer(array $names, string $layer): array
	{
		return array_values(array_unique($names[$layer] ?? []));
	}

	/**
	 * A derived name belongs to exactly one field. A name that addresses a field of its own is left out:
	 * it folds to itself, and the field that also shows it has no claim on it.
	 *
	 * The keys of a tile are indexed last and only where the name is still free. A tile is the one layer
	 * with no dictionary of field names behind it - its keys are fixed, heterogeneous and partly not
	 * names of fields at all - so the same word means one thing there and another one in a layer that
	 * does have a dictionary: `name` is the title on a tile of a lead and the first name of the lead in
	 * REST v3. The layer that names fields wins, because folding a name is what its callers do; a tile is
	 * served the other way round, by {@see self::expandUnavailable()}, which needs no folding at all.
	 *
	 * @param array<string, DerivedNames> $derivedNames
	 * @return array<string, string> derivedName => canonicalName
	 */
	private static function reverseIndex(array $derivedNames): array
	{
		$index = [];
		foreach ([false, true] as $tileKeys)
		{
			foreach ($derivedNames as $canonicalName => $names)
			{
				$layer = $tileKeys ? $names->kanbanTileKeys : array_diff($names->all(), $names->kanbanTileKeys);
				foreach ($layer as $derivedName)
				{
					if (isset($derivedNames[$derivedName]))
					{
						continue;
					}

					$index[$derivedName] ??= $canonicalName;
				}
			}
		}

		return $index;
	}

	/**
	 * @param array<string, list<string>> $parts
	 * @return array<string, list<string>> name of a part => composite names
	 */
	private static function compositesByPart(array $parts): array
	{
		$composites = [];
		foreach ($parts as $compositeName => $partNames)
		{
			foreach ($partNames as $partName)
			{
				$composites[$partName][] = $compositeName;
			}
		}

		return $composites;
	}
}
