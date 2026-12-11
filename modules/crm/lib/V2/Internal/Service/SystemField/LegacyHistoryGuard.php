<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\SystemField;

use Bitrix\Crm\Activity\Provider\Call;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Activity\Provider\OpenLine;
use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\Binding\EntityBinding;
use Bitrix\Crm\EventRelationsTable;
use Bitrix\Crm\Item;
use Bitrix\Crm\Multifield\Type\Im;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\Activity\Call as TimelineCallItem;
use Bitrix\Crm\Service\Timeline\Item\Activity\Email as TimelineEmailItem;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Model\Activity\ActivityCommunicationTable;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

/**
 * The history of changes without the events about a field closed to the reader ([P4.T4]): the timeline
 * ({@see \Bitrix\Crm\Service\Timeline\Repository::getHistoryItemsPage()}, which the mobile history reads
 * too) and the old tab of the history (`crm.event.view`).
 *
 * An event goes whole, with the old and the new value. Only the reading is cut: the record stays in the
 * storage, and the day the setting is lifted the history is whole again - an audit is not recalled by a
 * setting. The owner of the field is the entity type of the record the event is about, whatever card
 * shows the history (decision 59).
 *
 * Two shapes of an event name the field it is about:
 *
 * - a change of a field names it - `SETTINGS.FIELD` of an entry of the timeline, `ENTITY_FIELD` of a row of
 *   the old tab. The name is looked up among the names closed to the reader (API-60): in the legacy
 *   dictionary, which the legacy entities write, and in the canonical one, which the entities on the
 *   engine of a factory write;
 * - a change of a multifield names no field at all: {@see \CCrmFieldMulti::CompareFields()} writes the row
 *   with an empty `ENTITY_FIELD` and puts the kind of the value into the caption ("Added field "Work
 *   phone""), and the value itself into the text. Such a row is told by its caption, assembled here from
 *   the very phrases the product writes it with, for the types closed to the reader (API-30). The caption is
 *   written in the language of the author of the change, so it is assembled in every active language of the
 *   portal; a caption of a phrase the product has since reworded is not recognized - the product keeps no
 *   other trace of the type in the row.
 *
 * An event of a binding names no field either: the old tab shows the other side of the binding in its row,
 * and the row goes when the binding field of the record is closed. The other side is another row of the same
 * event, so this one is told by the query of the page ({@see self::visibleEventIds()}) and not by a single
 * row ({@see self::isEventClosed()}).
 *
 * **One instance serves one page of the history**: the answer is remembered per entity type, pipeline and
 * reader, so the storage is read once per page and never per event.
 *
 * Nothing is thrown. With the switch of the availability off nothing is hidden and the storage is not
 * asked; administrators are released by the service of the availability itself.
 *
 * @internal
 */
final class LegacyHistoryGuard
{
	/** The phrases {@see \CCrmFieldMulti::CompareFields()} writes the caption of a change of a multifield with. */
	private const MULTIFIELD_CAPTION_CODES = [
		'CRM_CF_FIELD_ADD',
		'CRM_CF_FIELD_DELETE',
		'CRM_CF_FIELD_MODIFY_TYPE',
		'CRM_CF_FIELD_MODIFY_VALUE',
	];

	private const CAPTION_FIELD_PLACEHOLDER = '#FIELD_NAME#';

	/**
	 * The reader of a message built once for everybody who listens (a push): no setting addresses it and no
	 * exemption releases it, so every field that carries a setting is closed to it.
	 */
	public const READER_UNKNOWN = 0;

	/**
	 * The key of an entry that lost its author to a setting ({@see self::withoutAuthor()}): the heading tells the
	 * author is hidden, unlike an entry no user wrote. It names nobody.
	 */
	public const AUTHOR_HIDDEN_KEY = 'IS_AUTHOR_HIDDEN';

	/** The digits in a row a subject of an activity is told to carry a telephone number by. */
	private const PHONE_DIGITS_TOLD_BY = 7;

	/** The letters of a part of the name of a client a subject of an activity is told to name the client by. */
	public const NAME_LETTERS_TOLD_BY = 4;

	/**
	 * The values of the fields of a record the entry of its creation keeps in its settings: the key of the
	 * settings => the names of the field ({@see \Bitrix\Crm\Timeline\LeadController::onCreate()}).
	 */
	private const CREATION_SNAPSHOTS = [
		'SOURCE_ID' => [Item::FIELD_NAME_SOURCE_ID],
	];

	/** The records that hold the values of the communications - the multifields: a lead, a contact, a company. */
	private const HOLDERS_OF_COMMUNICATIONS = [\CCrmOwnerType::Lead, \CCrmOwnerType::Contact, \CCrmOwnerType::Company];

	/** `ENTITY_FIELD` of the rows of the old tab of the history written about the activities of a record. */
	private const EVENT_FIELD_OF_ACTIVITIES = 'ACTIVITIES';

	/**
	 * The codes of the phrases {@see \CCrmActivity} captions a row about a call with: its creation, a change of a
	 * field, a file, its removal. The rows about a value of a communication are cut by the value
	 * ({@see self::withoutClosedCommunicationValues()}).
	 */
	private const CAPTIONS_OF_CALL = [
		'CRM_ACTIVITY_CALL_ADD',
		'CRM_ACTIVITY_CALL_REMOVE',
		'CRM_ACTIVITY_CALL_FILE_ADD',
		'CRM_ACTIVITY_CALL_FILE_REMOVE',
		'CRM_ACTIVITY_FILE_ADD_CALL',
		'CRM_ACTIVITY_FILE_REMOVE_CALL',
		'CRM_ACTIVITY_CHANGE_CALL_SUBJECT',
		'CRM_ACTIVITY_CHANGE_CALL_START',
		'CRM_ACTIVITY_CHANGE_CALL_START_TIME',
		'CRM_ACTIVITY_CHANGE_CALL_END',
		'CRM_ACTIVITY_CHANGE_CALL_END_TIME',
		'CRM_ACTIVITY_CHANGE_CALL_COMPLETED',
		'CRM_ACTIVITY_CHANGE_CALL_PRIORITY',
		'CRM_ACTIVITY_CHANGE_CALL_NOTIFY',
		'CRM_ACTIVITY_CHANGE_CALL_DESCRIPTION',
		'CRM_ACTIVITY_CHANGE_CALL_DIRECTION',
		'CRM_ACTIVITY_CHANGE_CALL_RESPONSIBLE_ID',
	];

	/**
	 * The codes of the phrases {@see \CCrmActivity::RegisterCommunicationEvent()} writes a row about the value of
	 * a communication with: the type of the value, the event and the kind of the activity.
	 */
	private const COMMUNICATION_EVENT_CODE = '/^CRM_ACTIVITY_COMM_([A-Z]+)_(ADD|REMOVE)_/';

	private const EVENT_NAME_PLACEHOLDER = '#NAME#';

	/** The longest value a communication of an activity keeps: a longer text of a row is no such value. */
	private const COMMUNICATION_VALUE_LENGTH = 256;

	/**
	 * The fields of a record the entry of its creation repeats by itself: its author is the one who created the
	 * record, and its time is the time the record was created at ({@see \Bitrix\Crm\Timeline\CreationEntry}).
	 */
	private const CREATOR_FIELD = [Item::FIELD_NAME_CREATED_BY, 'CREATED_BY_ID'];
	private const CREATION_TIME_FIELD = [Item::FIELD_NAME_CREATED_TIME, 'DATE_CREATE'];

	/**
	 * The field of a record that holds the record it was created from: the entity type of `SETTINGS.BASE` of
	 * the entry of the creation => the names of the field (the controllers of a deal, a contact and a company).
	 */
	private const BASE_FIELDS = [
		\CCrmOwnerType::Lead => [Item::FIELD_NAME_LEAD_ID],
	];

	/**
	 * The fields of the source of a conversion the records created by it become the values of: the entity type
	 * of a record in `SETTINGS.ENTITIES` of the entry of the conversion => the names of the field. A record
	 * that becomes no value of the source (the deal of a lead, the quote of a deal) is in no field and stays.
	 */
	private const CONVERSION_FIELDS = [
		\CCrmOwnerType::Contact => [Item::FIELD_NAME_CONTACT_ID, Item::FIELD_NAME_CONTACT_IDS],
		\CCrmOwnerType::Company => [Item::FIELD_NAME_COMPANY_ID],
	];

	/**
	 * What {@see \CCrmOwnerType::PrepareEntityInfo()} reads of the fields of a record into its description: the
	 * entity type => the key of the description => the names of the fields it is made of.
	 */
	private const ENTITY_INFO_FIELDS = [
		\CCrmOwnerType::Contact => [
			'LEGEND' => [Item::FIELD_NAME_COMPANY_ID, 'COMPANY_TITLE'],
			'POST' => ['POST'],
			'IMAGE_FILE_ID' => [Item\Contact::FIELD_NAME_PHOTO],
		],
		\CCrmOwnerType::Company => [
			'LEGEND' => [Item::FIELD_NAME_TYPE_ID, 'COMPANY_TYPE', Item\Company::FIELD_NAME_INDUSTRY],
			'IMAGE_FILE_ID' => [Item\Company::FIELD_NAME_LOGO],
		],
		\CCrmOwnerType::Deal => [
			'LEGEND' => [Item::FIELD_NAME_CREATED_TIME, 'DATE_CREATE'],
		],
	];

	private readonly LegacySurfaceGuard $surfaceGuard;
	private readonly MultifieldAvailability $multifields;

	/** @var array<string, array<string, true>> */
	private array $closedFieldNames = [];

	/** @var array<string, array<string, true>> */
	private array $closedMultifieldCaptions = [];

	/** @var array<int, array<string, int>> */
	private array $bindingFields = [];

	/** @var array<string, array<string, string>>|null */
	private ?array $multifieldPhrases = null;

	/** @var array<string, int|null> */
	private array $recordCategoryIds = [];

	/** @var list<string>|null the templates of a caption of a row about a call, of every language, for the process */
	private static ?array $templatesOfCallCaption = null;

	/** The one expression all the templates are tried by, each marked by its number; empty with no template. */
	private static string $patternOfCallCaption = '';

	/** @var array<string, array<string, true>> "the reader|the entity type|the identifier" => the closed types */
	private array $closedCommunicationTypes = [];

	/** @var array<string, string>|null the pattern of a caption => the type of the value */
	private ?array $communicationEventPatterns = null;

	/** @var array<string, bool> {@see self::mayCloseAnythingTo()} by the generation of the settings and the reader */
	private array $mayCloseAnythingTo = [];

	/** @var array<string, bool> {@see self::closesAClientInTheSearchIndexOf()} by the reader and the generation */
	private array $closesAClientInTheSearchIndex = [];

	/** @var array<int, FormActivityConcealment> the cut of the owners of the activities, by the reader */
	private array $ownerConcealments = [];

	public function __construct(?LegacySurfaceGuard $surfaceGuard = null, ?MultifieldAvailability $multifields = null)
	{
		$this->surfaceGuard = $surfaceGuard ?? new LegacySurfaceGuard();
		$this->multifields = $multifields ?? ServiceLocator::getInstance()->get(MultifieldAvailability::class);
	}

	/**
	 * Whether anything at all may be closed to the reader in the history of these entity types - the cheap
	 * question a surface asks before it changes the way it reads a page.
	 *
	 * @param list<int> $entityTypeIds
	 */
	public function mayCloseAnything(array $entityTypeIds, int $readerId): bool
	{
		foreach ($entityTypeIds as $entityTypeId)
		{
			if (!EntityType::isValid($entityTypeId))
			{
				continue;
			}

			$entityType = EntityType::fromId($entityTypeId);
			if (
				$this->closedFieldNames($entityType, null, $readerId) !== []
				|| $this->closedMultifieldCaptions($entityType, null, $readerId) !== []
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The pipeline of the record the filter of the old tab is about: a scalar `ENTITY_TYPE` and `ENTITY_ID`, the
	 * way the tab of a card builds the filter and saves it for its counter. Null for several records or for an
	 * entity type without pipelines - the union. The page and the counter take it here, so they cut alike.
	 *
	 * @param array<string, mixed> $filter the filter of {@see \CCrmEvent::GetListEx()}
	 */
	public function categoryIdOf(array $filter): ?int
	{
		$entityTypeName = $filter['ENTITY_TYPE'] ?? null;
		$entityId = $filter['ENTITY_ID'] ?? null;
		if (!is_string($entityTypeName) || !is_numeric($entityId) || (int)$entityId <= 0)
		{
			return null;
		}

		$factory = Container::getInstance()->getFactory(\CCrmOwnerType::ResolveID($entityTypeName));
		if (!$factory?->isCategoriesSupported())
		{
			return null;
		}

		return $factory->getItemCategoryId((int)$entityId);
	}

	/**
	 * A row of the old tab of the history ({@see \CCrmEvent::GetListEx()}): `ENTITY_TYPE` - the name of the
	 * entity type, `ENTITY_FIELD` and `EVENT_NAME`. The pipeline of the record, when the surface knows it;
	 * null closes by the union over the pipelines.
	 *
	 * @param array<string, mixed> $event
	 */
	public function isEventClosed(array $event, ?int $categoryId, int $readerId): bool
	{
		$entityTypeId = \CCrmOwnerType::ResolveID((string)($event['ENTITY_TYPE'] ?? ''));
		if (!EntityType::isValid($entityTypeId))
		{
			return false;
		}

		$entityType = EntityType::fromId($entityTypeId);
		$fieldName = (string)($event['ENTITY_FIELD'] ?? '');
		if ($fieldName !== '')
		{
			return isset($this->closedFieldNames($entityType, $categoryId, $readerId)[$fieldName]);
		}

		$caption = (string)($event['EVENT_NAME'] ?? '');

		return $caption !== '' && isset($this->closedMultifieldCaptions($entityType, $categoryId, $readerId)[$caption]);
	}

	/**
	 * The identifiers of the rows of the old tab one page shows, counted after the cut: the rows the reader
	 * may see are skipped and taken, so a page is as long as it says and the next one starts where it
	 * ended. One query of the page, whatever its number and however many closed rows lie before it: the
	 * rows closed to the reader are left out by the query itself ({@see self::withoutClosedEvents()}).
	 *
	 * @param array<string, string> $order
	 * @param array<string, mixed> $filter the filter of {@see \CCrmEvent::GetListEx()}
	 * @return list<int>
	 */
	public function visibleEventIds(
		array $order,
		array $filter,
		int $skip,
		int $take,
		?int $categoryId,
		int $readerId,
	): array
	{
		if ($take <= 0)
		{
			return [];
		}

		$cursor = \CCrmEvent::GetListEx(
			$order,
			$this->withoutClosedEvents($filter, $categoryId, $readerId),
			false,
			false,
			['ID'],
			['QUERY_OPTIONS' => ['LIMIT' => $take, 'OFFSET' => max(0, $skip)]],
		);

		$ids = [];
		while (is_object($cursor) && ($event = $cursor->Fetch()))
		{
			$ids[] = (int)$event['ID'];
		}

		return $ids;
	}

	/**
	 * The number of the rows of the old tab the reader may see - the counter of the list after the cut, one
	 * counting query as the list without the cut has.
	 *
	 * @param array<string, mixed> $filter the filter of {@see \CCrmEvent::GetListEx()}
	 */
	public function countVisibleEvents(array $filter, ?int $categoryId, int $readerId): int
	{
		$count = \CCrmEvent::GetListEx([], $this->withoutClosedEvents($filter, $categoryId, $readerId), []);

		return is_numeric($count) ? (int)$count : 0;
	}

	/**
	 * The filter of {@see \CCrmEvent::GetListEx()} narrowed to the rows {@see self::isEventClosed()} leaves
	 * open: for every entity type with anything closed to the reader, a row of that type is kept when it
	 * names an open field, or names none and carries a caption of no closed type of a multifield. A surface
	 * that pages the rows by itself (the old mobile history) reads by it.
	 *
	 * The names are compared by the collation of the storage, which is case-insensitive: a query closes at
	 * least what the check of a single row closes, never less.
	 *
	 * @param array<string, mixed> $filter
	 * @return array<string, mixed>
	 */
	public function withoutClosedEvents(array $filter, ?int $categoryId, int $readerId): array
	{
		$closedNamesByType = [];
		$isEventJoined = false;
		foreach ($this->entityTypesOf($filter) as $entityType)
		{
			$fieldNames = array_keys($this->closedFieldNames($entityType, $categoryId, $readerId));
			$captions = array_keys($this->closedMultifieldCaptions($entityType, $categoryId, $readerId));
			if ($fieldNames === [] && $captions === [])
			{
				continue;
			}

			$openRow = [];
			if ($fieldNames !== [])
			{
				$openRow['__INNER_FILTER_FIELD'] = [
					'LOGIC' => 'OR',
					'ENTITY_FIELD' => '',
					'!@ENTITY_FIELD' => array_map('strval', $fieldNames),
				];
			}
			if ($captions !== [])
			{
				$openRow['__INNER_FILTER_CAPTION'] = [
					'LOGIC' => 'OR',
					'!ENTITY_FIELD' => '',
					'EVENT_NAME' => '',
					'!@EVENT_NAME' => array_map('strval', $captions),
				];
				// The caption is a column of the event, so the query joins the table of the events.
				$isEventJoined = true;
			}

			$filter['__INNER_FILTER_SYSTEM_FIELDS_' . $entityType->getId()] = [
				'LOGIC' => 'OR',
				'!=ENTITY_TYPE' => \CCrmOwnerType::ResolveName($entityType->getId()),
				'__INNER_FILTER_OPEN_ROW' => $openRow,
			];
			$closedNamesByType[] = [$entityType, array_flip($fieldNames)];
		}

		foreach ($closedNamesByType as [$entityType, $closedNames])
		{
			$closedBindingCondition = $this->closedBindingCondition($entityType, $closedNames, $isEventJoined);
			if ($closedBindingCondition !== null)
			{
				$filter['__CONDITIONS'] = [
					...(is_array($filter['__CONDITIONS'] ?? null) ? $filter['__CONDITIONS'] : []),
					['SQL' => $closedBindingCondition],
				];
			}
		}

		return $filter;
	}

	/**
	 * An event of a binding ({@see \CCrmEvent::TYPE_LINK}, {@see \CCrmEvent::TYPE_UNLINK}) names no field: it
	 * is one event with a row for each side, and the tab shows the other side - its type and its title - in
	 * the row of a side. The row of a record is closed when a field binding the record to the entity type
	 * of the other side is closed to the reader ({@see self::bindingFieldsOf()}). Two fields binding to one
	 * type (the client company and the own one) cannot be told apart by the event: either closed closes it.
	 *
	 * The event of the other side is the event of the row itself. A query joining the table of the events asks
	 * the type of the row first and looks for the other side of a binding only; a query without the join looks
	 * for the other side first, by the index of the relations, and reads the event only when there is one.
	 *
	 * @param array<string, int> $closedNames
	 * @param bool $isEventJoined whether the query joins the table of the events as `CE`
	 * @return string|null the condition of the query keeping the other rows, null when nothing is closed
	 */
	private function closedBindingCondition(EntityType $entityType, array $closedNames, bool $isEventJoined): ?string
	{
		$boundTypeNames = [];
		foreach ($this->bindingFieldsOf($entityType) as $fieldName => $boundTypeId)
		{
			if (isset($closedNames[$fieldName]))
			{
				$boundTypeNames[$boundTypeId] = (string)\CCrmOwnerType::ResolveName($boundTypeId);
			}
		}

		$boundTypeNames = array_filter($boundTypeNames, static fn (string $name): bool => $name !== '');
		if ($boundTypeNames === [])
		{
			return null;
		}

		$sqlHelper = Application::getConnection()->getSqlHelper();
		$quote = static fn (string $value): string => "'" . $sqlHelper->forSql($value) . "'";
		$entityTypeName = $quote(\CCrmOwnerType::ResolveName($entityType->getId()));
		$boundTypes = implode(', ', array_map($quote, array_values($boundTypeNames)));
		$relationTypes = implode(', ', [(int)\CCrmEvent::TYPE_LINK, (int)\CCrmEvent::TYPE_UNLINK]);

		$noOtherSide = 'NOT EXISTS (SELECT 1 FROM b_crm_event_relations CER_BOUND'
			. ' WHERE CER_BOUND.EVENT_ID = CER.EVENT_ID AND CER_BOUND.ID <> CER.ID'
			. " AND CER_BOUND.ENTITY_TYPE IN ({$boundTypes}))";
		$keptRow = $isEventJoined
			? "CE.EVENT_TYPE IS NULL OR CE.EVENT_TYPE NOT IN ({$relationTypes}) OR {$noOtherSide}"
			: "{$noOtherSide} OR NOT EXISTS (SELECT 1 FROM b_crm_event CE_BOUND"
				. " WHERE CE_BOUND.ID = CER.EVENT_ID AND CE_BOUND.EVENT_TYPE IN ({$relationTypes}))"
		;

		return "(CER.ENTITY_TYPE IS NULL OR CER.ENTITY_TYPE <> {$entityTypeName} OR {$keptRow})";
	}

	/**
	 * The fields of a record the product writes the events of a binding by, each with the entity type of the
	 * other side - the very sources of {@see \Bitrix\Crm\Relation\Registrar}: every field of the factory whose
	 * description names the type of its parent (`SETTINGS.parentEntityTypeId`, the parent fields of the
	 * relations among them), and the multiple bindings of the contacts and of the companies. A field goes
	 * under its common name and under the one of the entity.
	 *
	 * @return array<string, int>
	 */
	private function bindingFieldsOf(EntityType $entityType): array
	{
		$entityTypeId = $entityType->getId();
		if (isset($this->bindingFields[$entityTypeId]))
		{
			return $this->bindingFields[$entityTypeId];
		}

		$fields = [];
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory)
		{
			foreach ($factory->getFieldsInfo() as $fieldName => $description)
			{
				$boundTypeId = (int)($description['SETTINGS']['parentEntityTypeId'] ?? 0);
				if (\CCrmOwnerType::IsDefined($boundTypeId) && $boundTypeId !== \CCrmOwnerType::Order)
				{
					$fields[(string)$fieldName] = $boundTypeId;
					$fields[$factory->getEntityFieldNameByMap((string)$fieldName)] = $boundTypeId;
				}
			}

			$multipleBindings = [
				Item::FIELD_NAME_CONTACT_IDS => \CCrmOwnerType::Contact,
				Item\Contact::FIELD_NAME_COMPANY_IDS => \CCrmOwnerType::Company,
			];
			foreach ($multipleBindings as $fieldName => $boundTypeId)
			{
				if ($factory->isFieldExists($fieldName))
				{
					$fields[$fieldName] = $boundTypeId;
					$fields[EntityBinding::resolveEntityFieldName($boundTypeId)] = $boundTypeId;
				}
			}
		}

		return $this->bindingFields[$entityTypeId] = $fields;
	}

	/**
	 * The entity types the rows of the filter may be about: the ones it names, or every type of the CRM when
	 * it names none.
	 *
	 * @param array<string, mixed> $filter
	 * @return list<EntityType>
	 */
	private function entityTypesOf(array $filter): array
	{
		$names = [];
		foreach (['ENTITY_TYPE', '=ENTITY_TYPE', '@ENTITY_TYPE'] as $key)
		{
			if (isset($filter[$key]))
			{
				$names = [...$names, ...(array)$filter[$key]];
			}
		}

		$entityTypeIds = array_map(static fn ($name): int => \CCrmOwnerType::ResolveID((string)$name), $names);
		if ($entityTypeIds === [])
		{
			$entityTypeIds = [
				\CCrmOwnerType::Lead,
				\CCrmOwnerType::Deal,
				\CCrmOwnerType::Contact,
				\CCrmOwnerType::Company,
				\CCrmOwnerType::Quote,
			];
			foreach (Container::getInstance()->getTypesMap()->getFactories() as $factory)
			{
				$entityTypeIds[] = $factory->getEntityTypeId();
			}
		}

		$entityTypes = [];
		foreach (array_unique($entityTypeIds) as $entityTypeId)
		{
			if (EntityType::isValid($entityTypeId))
			{
				$entityTypes[] = EntityType::fromId($entityTypeId);
			}
		}

		return $entityTypes;
	}

	/**
	 * A row of the timeline as the storage gives it (`TYPE_ID`, `SETTINGS`, `ASSOCIATED_ENTITY_TYPE_ID`). An
	 * entry about a change of a field is closed with the field; every other entry is left alone.
	 *
	 * @param array<string, mixed> $entry
	 * @param int $ownerTypeId the entity type the timeline is shown for
	 * @param int|null $ownerCategoryId its pipeline - the one an entry about the owner itself is cut by
	 */
	public function isTimelineEntryClosed(array $entry, int $ownerTypeId, ?int $ownerCategoryId, int $readerId): bool
	{
		if ((int)($entry['TYPE_ID'] ?? 0) !== TimelineType::MODIFICATION)
		{
			return false;
		}

		$settings = is_array($entry['SETTINGS'] ?? null) ? $entry['SETTINGS'] : [];
		$fieldName = (string)($settings['FIELD'] ?? '');
		$entityTypeId = (int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0) ?: $ownerTypeId;
		if ($fieldName === '' || !EntityType::isValid($entityTypeId))
		{
			return false;
		}

		$categoryId = $entityTypeId === $ownerTypeId ? $ownerCategoryId : null;

		return isset($this->closedFieldNames(EntityType::fromId($entityTypeId), $categoryId, $readerId)[$fieldName]);
	}

	/**
	 * A row of the timeline as the storage gives it, without the snapshots of the fields closed to the reader
	 * ({@see self::CREATION_SNAPSHOTS}, {@see self::BASE_FIELDS}, {@see self::CONVERSION_FIELDS}). The entry is
	 * about an event and stays; only the line with the value goes. Called before the display data of the page
	 * is assembled: the controllers of the timeline read the settings there and nowhere else.
	 *
	 * The entry of the creation of a record is a snapshot by itself ({@see self::CREATOR_FIELD},
	 * {@see self::CREATION_TIME_FIELD}): it stays where it is without its author (`AUTHOR_ID` of nobody) and
	 * without its time (`CREATED` kept as a key and emptied).
	 *
	 * @param array<string, mixed> $entry
	 * @param int $ownerTypeId the entity type the timeline is shown for
	 * @param int|null $ownerCategoryId its pipeline - the one an entry about the owner itself is cut by
	 * @param int $readerId {@see self::READER_UNKNOWN} for a message built once for everybody
	 * @return array<string, mixed>
	 */
	public function withoutClosedSnapshots(array $entry, int $ownerTypeId, ?int $ownerCategoryId, int $readerId): array
	{
		$typeId = (int)($entry['TYPE_ID'] ?? 0);
		if ($typeId !== TimelineType::CREATION && $typeId !== TimelineType::CONVERSION)
		{
			return $entry;
		}

		$entry = $this->withoutClosedAuthorOfConversion($entry, $readerId);
		$associatedTypeId = (int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0) ?: $ownerTypeId;
		$entityTypeId = self::recordTypeIdOf($associatedTypeId);
		if (!EntityType::isValid($entityTypeId))
		{
			return $entry;
		}

		// A template is told by no pipeline of the card: it is cut by the union over the pipelines.
		$isAboutOwnerType = $associatedTypeId === $ownerTypeId && $associatedTypeId === $entityTypeId;
		$categoryId = $isAboutOwnerType ? $ownerCategoryId : null;
		$isAnyClosed = fn (array $fieldNames): bool => $this->isAnyFieldClosed(
			EntityType::fromId($entityTypeId),
			$categoryId,
			$readerId,
			$fieldNames,
		);

		if ($typeId === TimelineType::CREATION)
		{
			if ((int)($entry['AUTHOR_ID'] ?? 0) > 0 && $isAnyClosed(self::CREATOR_FIELD))
			{
				$entry = self::withoutAuthor($entry);
			}

			if (isset($entry['CREATED']) && $isAnyClosed(self::CREATION_TIME_FIELD))
			{
				$entry['CREATED'] = null;
			}
		}

		$settings = $entry['SETTINGS'] ?? null;
		if (!is_array($settings) || $settings === [])
		{
			return $entry;
		}

		if ($typeId === TimelineType::CREATION)
		{
			foreach (self::CREATION_SNAPSHOTS as $key => $fieldNames)
			{
				if (isset($settings[$key]) && $isAnyClosed($fieldNames))
				{
					unset($settings[$key]);
				}
			}

			$baseTypeId = is_array($settings['BASE'] ?? null) ? (int)($settings['BASE']['ENTITY_TYPE_ID'] ?? 0) : 0;
			if (isset(self::BASE_FIELDS[$baseTypeId]) && $isAnyClosed(self::BASE_FIELDS[$baseTypeId]))
			{
				unset($settings['BASE']);
			}
		}
		elseif (is_array($settings['ENTITIES'] ?? null))
		{
			$settings['ENTITIES'] = array_values(array_filter(
				$settings['ENTITIES'],
				static function ($created) use ($isAnyClosed): bool {
					$createdTypeId = is_array($created) ? (int)($created['ENTITY_TYPE_ID'] ?? 0) : 0;

					return !isset(self::CONVERSION_FIELDS[$createdTypeId])
						|| !$isAnyClosed(self::CONVERSION_FIELDS[$createdTypeId])
					;
				},
			));
		}

		$entry['SETTINGS'] = $settings;

		return $entry;
	}

	/**
	 * The entry of a conversion without its author when the author is a value closed to the reader: the author
	 * is the one who created the records of the conversion, and goes when `CREATED_BY` of any of them is closed
	 * to the reader in the pipeline of that record. The entry stays, with its time.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private function withoutClosedAuthorOfConversion(array $entry, int $readerId): array
	{
		if (
			(int)($entry['TYPE_ID'] ?? 0) !== TimelineType::CONVERSION
			|| (int)($entry['AUTHOR_ID'] ?? 0) <= 0
		)
		{
			return $entry;
		}

		foreach (self::recordsCreatedBy($entry) as ['ENTITY_TYPE_ID' => $createdTypeId, 'ENTITY_ID' => $createdId])
		{
			$recordTypeId = self::recordTypeIdOf($createdTypeId);
			$entityType = EntityType::fromId($recordTypeId);
			if ($this->closedFieldNames($entityType, null, $readerId) === [])
			{
				continue;
			}

			// A template is told by no pipeline: it is cut by the union over the pipelines, as a reader not known.
			$categoryId = $readerId === self::READER_UNKNOWN || $recordTypeId !== $createdTypeId
				? null
				: $this->categoryIdOfRecord($recordTypeId, $createdId)
			;
			if ($this->isAnyFieldClosed($entityType, $categoryId, $readerId, self::CREATOR_FIELD))
			{
				$entry = self::withoutAuthor($entry);

				break;
			}
		}

		return $entry;
	}

	/**
	 * The entry without its author, marked as one whose author is hidden ({@see self::AUTHOR_HIDDEN_KEY}).
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private static function withoutAuthor(array $entry): array
	{
		$entry['AUTHOR_ID'] = 0;
		$entry[self::AUTHOR_HIDDEN_KEY] = true;

		return $entry;
	}

	/**
	 * The records the entries of conversions of a page were made of, for {@see self::readPipelinesOfRecords()}.
	 *
	 * @param array<int|string, array<string, mixed>> $entries
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	public static function recordsCreatedByConversions(array $entries): array
	{
		return array_merge([], ...array_map(self::recordsCreatedBy(...), array_values($entries)));
	}

	/**
	 * The records of the CRM an entry of a conversion was made of (`SETTINGS.ENTITIES`), whatever the reader sees.
	 *
	 * @param array<string, mixed> $entry
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private static function recordsCreatedBy(array $entry): array
	{
		$created = $entry['SETTINGS']['ENTITIES'] ?? null;
		if ((int)($entry['TYPE_ID'] ?? 0) !== TimelineType::CONVERSION || !is_array($created))
		{
			return [];
		}

		$records = [];
		foreach ($created as $record)
		{
			$entityTypeId = is_array($record) ? (int)($record['ENTITY_TYPE_ID'] ?? 0) : 0;
			if (EntityType::isValid(self::recordTypeIdOf($entityTypeId)))
			{
				$records[] = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => (int)($record['ENTITY_ID'] ?? 0)];
			}
		}

		return $records;
	}

	/**
	 * The entity types an entry of a conversion is told to be made of by its stored settings, so that a query
	 * leaves out by itself the entries whose author is closed ({@see self::withoutClosedAuthorOfConversion()}).
	 *
	 * @param list<array<string, mixed>> $closedCreations {@see self::closedCreationsOf()}
	 * @return list<int> the entity types whose records are created by a conversion with a closed author
	 */
	public static function typesOfClosedAuthorsOfConversions(array $closedCreations): array
	{
		$typeIds = [];
		foreach ($closedCreations as $group)
		{
			if (!empty($group['IS_AUTHOR_CLOSED']) && ($group['ENTITY_IDS'] ?? null) !== [])
			{
				$typeIds[(int)($group['ENTITY_TYPE_ID'] ?? 0)] = true;
			}
		}

		return array_keys($typeIds);
	}

	/**
	 * An entry of the timeline with its display data assembled, without what the assembly read of the fields
	 * closed to the reader: the description of the record the entry is about
	 * ({@see self::ENTITY_INFO_FIELDS}), which an entry of an old layout gives to the page as it is, and in an
	 * entry of an activity its closed client, an owner that is such a client, the content of its call and the
	 * addresses of closed types ({@see self::withoutClosedValuesOfActivity()}).
	 *
	 * @param array<string, mixed> $entry
	 * @param int $ownerTypeId the entity type the timeline is shown for
	 * @param int|null $ownerCategoryId its pipeline
	 * @return array<string, mixed>
	 */
	public function withoutClosedDisplayValues(
		array $entry,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
	): array
	{
		return $this->withoutClosedValuesOfCommunicationsOfEntry(
			$this->displayValuesCut($entry, $ownerTypeId, $ownerCategoryId, $readerId, []),
			$readerId,
		);
	}

	/**
	 * {@see self::withoutClosedValuesOfCommunications()} for an entry about an activity.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private function withoutClosedValuesOfCommunicationsOfEntry(array $entry, int $readerId): array
	{
		if (
			(int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0) === \CCrmOwnerType::Activity
			&& is_array($entry['ASSOCIATED_ENTITY'] ?? null)
		)
		{
			$entry['ASSOCIATED_ENTITY'] = $this->withoutClosedValuesOfCommunications(
				$entry['ASSOCIATED_ENTITY'],
				$readerId,
			);
		}

		return $entry;
	}

	/**
	 * @param array<string, mixed> $entry
	 * @param array<string, true> $namedClients {@see self::keysOf()} of the records the reader named himself
	 * @param list<array<string, mixed>>|\Closure|null $records the records an entry about an activity is bound to
	 * @return array<string, mixed>
	 */
	private function displayValuesCut(
		array $entry,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
		array $namedClients,
		array|\Closure|null $records = null,
	): array
	{
		$associated = $entry['ASSOCIATED_ENTITY'] ?? null;
		if (!is_array($associated))
		{
			return $entry;
		}

		$associatedTypeId = (int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0);
		if ($associatedTypeId === \CCrmOwnerType::Activity)
		{
			$entry['ASSOCIATED_ENTITY'] = $this->activityCut(
				$associated,
				$ownerTypeId,
				$ownerCategoryId,
				$readerId,
				$namedClients,
				$records,
			);

			return $entry;
		}

		if (!isset(self::ENTITY_INFO_FIELDS[$associatedTypeId]) || !EntityType::isValid($associatedTypeId))
		{
			return $entry;
		}

		$categoryId = $associatedTypeId === $ownerTypeId ? $ownerCategoryId : null;
		foreach (self::ENTITY_INFO_FIELDS[$associatedTypeId] as $key => $fieldNames)
		{
			if (
				!empty($associated[$key])
				&& $this->isAnyFieldClosed(EntityType::fromId($associatedTypeId), $categoryId, $readerId, $fieldNames)
			)
			{
				$entry['ASSOCIATED_ENTITY'][$key] = match (true) {
					is_bool($associated[$key]) => false,
					is_int($associated[$key]) => 0,
					default => '',
				};
			}
		}

		return $entry;
	}

	/**
	 * The fields of an activity the timeline shows - a row of {@see \CCrmActivity::GetList()} or the model
	 * assembled from it.
	 *
	 * @param array<string, mixed> $activity
	 * @param int $ownerTypeId the entity type the timeline is shown for
	 * @param int|null $ownerCategoryId its pipeline
	 * @return array<string, mixed>
	 */
	public function withoutClosedValuesOfActivity(
		array $activity,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
	): array
	{
		return $this->withoutClosedValuesOfCommunications(
			$this->activityCut($activity, $ownerTypeId, $ownerCategoryId, $readerId, []),
			$readerId,
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 * @param array<string, true> $namedClients {@see self::keysOf()} of the records the reader named himself
	 * @param list<array<string, mixed>>|\Closure|null $records the records the activity is bound to (`ENTITY_TYPE_ID`,
	 * `ENTITY_ID`); null - read when its owner is a client
	 * @return array<string, mixed>
	 */
	private function activityCut(
		array $activity,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
		array $namedClients,
		array|\Closure|null $records = null,
	): array
	{
		if (!EntityType::isValid($ownerTypeId))
		{
			return $activity;
		}

		$activity = $this->withoutClosedClient($activity, $ownerTypeId, $ownerCategoryId, $readerId, $namedClients);
		$activity = $this->withoutOwnerOfClient($activity, $readerId, $namedClients, $records);

		return $this->withoutContentOfClosedCall($activity, $ownerTypeId, $ownerCategoryId, $readerId);
	}

	/**
	 * A call of a record whose client (a contact, a company) is closed to the reader keeps its kind, its dates, its
	 * direction and its settings; its subject is the name of its kind, and its description and its files (the record
	 * of the talk) are empty - the cut of a row ({@see FormActivityConcealment::closedContentIdsOf()}) for an entry.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	private function withoutContentOfClosedCall(
		array $activity,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
	): array
	{
		if (
			!FormActivityConcealment::isCall($activity)
			|| (
				!$this->isClientClosed($ownerTypeId, $ownerCategoryId, \CCrmOwnerType::Contact, $readerId)
				&& !$this->isClientClosed($ownerTypeId, $ownerCategoryId, \CCrmOwnerType::Company, $readerId)
			)
		)
		{
			return $activity;
		}

		foreach (['DESCRIPTION', 'DESCRIPTION_RAW', 'DESCRIPTION_HTML', 'DESCRIPTION_BBCODE'] as $key)
		{
			if (array_key_exists($key, $activity))
			{
				$activity[$key] = '';
			}
		}
		foreach (['STORAGE_ELEMENT_IDS', 'FILES', 'WEBDAV_ELEMENTS', 'DISK_FILES', 'MEDIA_FILE_INFO'] as $key)
		{
			if (array_key_exists($key, $activity))
			{
				$activity[$key] = is_string($activity[$key]) && $activity[$key] !== '' ? serialize([]) : [];
			}
		}
		if (is_string($activity['SUBJECT'] ?? null) && $activity['SUBJECT'] !== '')
		{
			$activity['SUBJECT'] = self::kindOfActivity($activity);
		}

		return $activity;
	}

	/**
	 * The owner of an activity is the one its reader is given ({@see FormActivityConcealment::withoutOwnerOfClient()}):
	 * a client closed to him owns nothing he is shown, and the heading of the owner is the one of the owner given.
	 *
	 * @param array<string, mixed> $activity
	 * @param array<string, true> $namedClients {@see self::keysOf()} of the records the reader named himself
	 * @param list<array<string, mixed>>|\Closure|null $records {@see self::activityCut()}
	 * @return array<string, mixed>
	 */
	private function withoutOwnerOfClient(
		array $activity,
		int $readerId,
		array $namedClients,
		array|\Closure|null $records,
	): array
	{
		$ownerTypeId = (int)($activity['OWNER_TYPE_ID'] ?? 0);
		$ownerId = (int)($activity['OWNER_ID'] ?? 0);
		if (
			$ownerId <= 0
			|| (int)($activity['ID'] ?? 0) <= 0
			|| !in_array($ownerTypeId, [\CCrmOwnerType::Contact, \CCrmOwnerType::Company], true)
		)
		{
			return $activity;
		}

		$bindings = null;
		foreach (($records instanceof \Closure ? $records() : $records) ?? [] as $record)
		{
			$bindings[] = [
				'OWNER_TYPE_ID' => (int)($record['ENTITY_TYPE_ID'] ?? 0),
				'OWNER_ID' => (int)($record['ENTITY_ID'] ?? 0),
			];
		}
		$namedRecords = [];
		foreach (array_keys($namedClients) as $key)
		{
			[$typeId, $id] = explode('|', (string)$key) + [0, 0];
			$namedRecords[] = ['ENTITY_TYPE_ID' => (int)$typeId, 'ENTITY_ID' => (int)$id];
		}

		$this->ownerConcealments[$readerId] ??= new FormActivityConcealment($readerId);
		$given = $this->ownerConcealments[$readerId]->withoutOwnerOfClient($activity, $bindings, $namedRecords);
		$givenTypeId = (int)($given['OWNER_TYPE_ID'] ?? 0);
		$givenId = (int)($given['OWNER_ID'] ?? 0);
		if ($givenTypeId === $ownerTypeId && $givenId === $ownerId)
		{
			return $activity;
		}

		$info = [];
		$isKnown = $givenId > 0 && \CCrmOwnerType::TryGetEntityInfo($givenTypeId, $givenId, $info, false);
		foreach (['OWNER_TITLE' => 'TITLE', 'OWNER_URL' => 'SHOW_URL'] as $key => $infoKey)
		{
			if (array_key_exists($key, $given))
			{
				$given[$key] = $isKnown ? (string)($info[$infoKey] ?? '') : '';
			}
		}

		return $given;
	}

	/**
	 * The client an activity names (a call, a message, a chat): the first communication of the activity, the
	 * way {@see \CCrmActivity::PrepareCommunicationInfos()} describes it. A contact or a company is the value
	 * of the client field of the owner; with that field closed to the reader the entry stays and names a
	 * hidden client - the very shape the product gives to a client the reader has no right to read, without
	 * the identifier, the address of the card and the value of the communication.
	 *
	 * A client the reader named himself (the record of the card he opened, a record he lists the entries of) is
	 * no value he learns from the entry, and stays. A subject the product made of the hidden client goes with it
	 * ({@see self::isSubjectAboutClient()}): the entry stays under the name of the kind of the activity.
	 *
	 * @param array<string, mixed> $activity
	 * @param array<string, true> $namedClients {@see self::keysOf()} of the records the reader named himself
	 * @return array<string, mixed>
	 */
	private function withoutClosedClient(
		array $activity,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
		array $namedClients,
	): array
	{
		$hiddenClients = [];
		$hidden = function (array $communication) use (
			$ownerTypeId,
			$ownerCategoryId,
			$readerId,
			$namedClients,
			&$hiddenClients,
		): array {
			$key = (int)($communication['ENTITY_TYPE_ID'] ?? 0) . '|' . (int)($communication['ENTITY_ID'] ?? 0);
			if (isset($namedClients[$key]))
			{
				return $communication;
			}

			$cut = $this->hiddenCommunication($communication, $ownerTypeId, $ownerCategoryId, $readerId);
			if ($cut !== $communication)
			{
				$hiddenClients[] = $communication;
			}

			return $cut;
		};

		if (is_array($activity['COMMUNICATION'] ?? null))
		{
			$activity['COMMUNICATION'] = $hidden($activity['COMMUNICATION']);
		}

		// The window of an activity lists every communication of it.
		if (is_array($activity['COMMUNICATIONS'] ?? null))
		{
			foreach ($activity['COMMUNICATIONS'] as $key => $communication)
			{
				if (is_array($communication))
				{
					$activity['COMMUNICATIONS'][$key] = $hidden($communication);
				}
			}
		}

		return self::withoutSubjectAboutClients($activity, $hiddenClients);
	}

	/**
	 * Whether the subject of an activity names its client. The product makes a subject of the client by itself:
	 * an open line - the name of the chat, which is the name of the client, a robot - the name of the client into
	 * the subject of a meeting. Such a subject is told by what it carries: the name of the client or its number.
	 * A call is closed with its client whatever its subject ({@see FormActivityConcealment::closedContentIdsOf()}).
	 * The subject of a letter is the text of its author and is not looked at.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>> $clients the communications of the clients hidden from the reader
	 */
	private static function isSubjectAboutClient(array $activity, array $clients): bool
	{
		$subject = (string)$activity['SUBJECT'];
		$typeId = (int)($activity['TYPE_ID'] ?? 0);
		$providerId = (string)($activity['PROVIDER_ID'] ?? '');
		if ($subject === '' || $typeId === \CCrmActivityType::Email || $providerId === Email::getId())
		{
			return false;
		}

		// The content of a call with its client hidden is closed the way the one of a letter is: its subject too.
		if ($providerId === OpenLine::getId() || FormActivityConcealment::isCall($activity))
		{
			return true;
		}

		$subjectDigits = (string)preg_replace('/\D+/', '', $subject);

		foreach ($clients as $client)
		{
			// The name is formatted anew on every reading: a part of it tells it as well as the whole. The quotes
			// and the other marks around a word of it are no part of the word; the marks inside it are.
			foreach (preg_split('/\s+/u', trim((string)($client['TITLE'] ?? ''))) ?: [] as $word)
			{
				$word = (string)preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
				// A word of the name is told as a word: a longer word that contains it is the text of the author.
				$asWord = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu';
				if (mb_strlen($word) >= self::NAME_LETTERS_TOLD_BY && preg_match($asWord, $subject) === 1)
				{
					return true;
				}
			}

			// The same number is written with another code of the country and other separators.
			$digits = substr((string)preg_replace('/\D+/', '', (string)($client['VALUE'] ?? '')), -10);
			if (strlen($digits) >= self::PHONE_DIGITS_TOLD_BY && str_contains($subjectDigits, $digits))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The name of the kind of an activity ("Incoming call") - the subject an entry stays under when its own
	 * subject names what is closed to the reader. A letter is named by its direction, the way the timeline titles
	 * it: the name of its provider ("Write a letter") reads as a task.
	 *
	 * @internal
	 * @param array<string, mixed> $activity `TYPE_ID`, `PROVIDER_ID`, `PROVIDER_TYPE_ID`, `DIRECTION`
	 */
	public static function kindOfActivity(array $activity): string
	{
		$provider = \CCrmActivity::GetActivityProviderSafelyByDisabled($activity);
		if ($provider === null)
		{
			return self::hiddenClientTitle();
		}

		$direction = (int)($activity['DIRECTION'] ?? \CCrmActivityDirection::Undefined);
		if (is_a($provider, Email::class, true))
		{
			Loc::loadMessages((string)(new \ReflectionClass(TimelineEmailItem::class))->getFileName());

			return (string)Loc::getMessage(match ($direction)
			{
				\CCrmActivityDirection::Incoming => 'CRM_TIMELINE_TITLE_EMAIL_INCOMING',
				\CCrmActivityDirection::Outgoing => 'CRM_TIMELINE_TITLE_EMAIL_OUTGOING',
				default => 'CRM_TIMELINE_TITLE_EMAIL_UNKNOWN',
			});
		}

		$name = (string)$provider::getTypeName($activity['PROVIDER_TYPE_ID'] ?? null, $direction);
		if ($name === '')
		{
			$name = (string)$provider::getName();
		}

		return $name !== '' ? $name : self::hiddenClientTitle();
	}

	/**
	 * @param array<string, mixed> $communication
	 * @return array<string, mixed>
	 */
	private function hiddenCommunication(
		array $communication,
		int $ownerTypeId,
		?int $ownerCategoryId,
		int $readerId,
	): array
	{
		if (
			!empty($communication['IS_HIDDEN'])
			|| !$this->isClientClosed(
				$ownerTypeId,
				$ownerCategoryId,
				(int)($communication['ENTITY_TYPE_ID'] ?? 0),
				$readerId,
			)
		)
		{
			return $communication;
		}

		return [
			'ENTITY_ID' => 0,
			'ENTITY_TYPE_ID' => 0,
			'TYPE' => (string)($communication['TYPE'] ?? ''),
			'IS_HIDDEN' => true,
			'TITLE' => self::hiddenClientTitle(),
		];
	}

	/**
	 * An activity without the values of its communications whose type (an e-mail, a messenger) is closed to the
	 * reader in the record that holds the value ({@see self::withoutClosedValue()}). The rule is about the holder
	 * alone: whatever record the activity is shown in, and whether anything of that record is closed or not.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	private function withoutClosedValuesOfCommunications(array $activity, int $readerId): array
	{
		$hidden = [];
		if (is_array($activity['COMMUNICATION'] ?? null))
		{
			$activity['COMMUNICATION'] = $this->withoutClosedValue($activity['COMMUNICATION'], $readerId, $hidden);
		}

		if (is_array($activity['COMMUNICATIONS'] ?? null))
		{
			foreach ($activity['COMMUNICATIONS'] as $key => $communication)
			{
				if (is_array($communication))
				{
					$activity['COMMUNICATIONS'][$key] = $this->withoutClosedValue($communication, $readerId, $hidden);
				}
			}
		}

		if ($hidden !== [] && $readerId === self::READER_UNKNOWN)
		{
			// The message of everybody loses a value some of its readers may see.
			LegacyRowConcealment::noteClosedToEverybody();
		}

		return self::withoutSubjectAboutAddresses($activity, $hidden);
	}

	/**
	 * An activity without a subject that carries an address hidden from the reader while the client itself is
	 * shown to him: the row stays under the name of the kind of the activity. Unlike a hidden client
	 * ({@see self::withoutSubjectAboutClients()}), a hidden address is told by its value alone - neither the kind
	 * of the activity nor the name of the client is a reason, the reader sees both.
	 *
	 * @param array<string, mixed> $activity `SUBJECT`, and `TYPE_ID`, `PROVIDER_ID`, `DIRECTION` where known
	 * @param list<array<string, mixed>> $hiddenAddresses `VALUE` of the communications whose value is hidden
	 * @return array<string, mixed>
	 */
	public static function withoutSubjectAboutAddresses(array $activity, array $hiddenAddresses): array
	{
		$subject = $activity['SUBJECT'] ?? null;
		$typeId = (int)($activity['TYPE_ID'] ?? 0);
		if (
			!is_string($subject)
			|| $subject === ''
			|| $typeId === \CCrmActivityType::Email
			|| (string)($activity['PROVIDER_ID'] ?? '') === Email::getId()
		)
		{
			return $activity;
		}

		$subjectDigits = (string)preg_replace('/\D+/', '', $subject);
		foreach ($hiddenAddresses as $address)
		{
			$value = trim((string)($address['VALUE'] ?? ''));
			// The same number is written with another code of the country and other separators.
			$digits = substr((string)preg_replace('/\D+/', '', $value), -10);
			if (
				(mb_strlen($value) >= self::NAME_LETTERS_TOLD_BY && mb_stripos($subject, $value) !== false)
				|| (strlen($digits) >= self::PHONE_DIGITS_TOLD_BY && str_contains($subjectDigits, $digits))
			)
			{
				$activity['SUBJECT'] = self::kindOfActivity($activity);

				break;
			}
		}

		return $activity;
	}

	/**
	 * A communication of a client the reader may see, without its value when the type of the value (an e-mail, a
	 * messenger) is closed to the reader in the record that holds it - the record of the card as well: a closed
	 * value is shown to nobody it is closed to. The client stays named; a subject made of the value goes with it.
	 *
	 * @param array<string, mixed> $communication
	 * @param list<array<string, mixed>> $hidden the communications hidden from the reader so far, added to
	 * @return array<string, mixed>
	 */
	private function withoutClosedValue(array $communication, int $readerId, array &$hidden): array
	{
		$holderTypeId = (int)($communication['ENTITY_TYPE_ID'] ?? 0);
		$holderId = (int)($communication['ENTITY_ID'] ?? 0);
		$type = mb_strtoupper((string)($communication['TYPE'] ?? ''));
		if (
			$type === ''
			|| !empty($communication['IS_HIDDEN'])
			|| !isset($this->closedCommunicationTypesOf($holderTypeId, $holderId, $readerId)[$type])
		)
		{
			return $communication;
		}

		$hidden[] = ['VALUE' => (string)($communication['VALUE'] ?? '')];
		unset($communication['SOURCE']);

		return ['VALUE' => '', 'FORMATTED_VALUE' => ''] + $communication;
	}

	/**
	 * {@see self::closedCommunicationTypesOfHolders()} of one holder, remembered: a page reads its holders at once
	 * ({@see self::readCommunicationTypesOfHolders()}), and a holder it has not read is read when it is met.
	 *
	 * @return array<string, true>
	 */
	private function closedCommunicationTypesOf(int $holderTypeId, int $holderId, int $readerId): array
	{
		if ($holderId <= 0 || !in_array($holderTypeId, self::HOLDERS_OF_COMMUNICATIONS, true))
		{
			return [];
		}

		$this->readCommunicationTypesOfHolders(
			[['ENTITY_TYPE_ID' => $holderTypeId, 'ENTITY_ID' => $holderId]],
			$readerId,
		);

		return $this->closedCommunicationTypes[$readerId . '|' . $holderTypeId . '|' . $holderId] ?? [];
	}

	/**
	 * Reads the types of the communications closed to the reader in the holders a page is going to be cut by -
	 * all at once, so that no entry of the page reads its holder by itself.
	 *
	 * @param array<int|string, mixed> $holders `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 */
	public function readCommunicationTypesOfHolders(array $holders, int $readerId): void
	{
		$unknown = [];
		foreach ($holders as $holder)
		{
			$holderTypeId = is_array($holder) ? (int)($holder['ENTITY_TYPE_ID'] ?? 0) : 0;
			$holderId = is_array($holder) ? (int)($holder['ENTITY_ID'] ?? 0) : 0;
			$key = $readerId . '|' . $holderTypeId . '|' . $holderId;
			if (
				$holderId > 0
				&& in_array($holderTypeId, self::HOLDERS_OF_COMMUNICATIONS, true)
				&& !isset($this->closedCommunicationTypes[$key])
			)
			{
				$unknown[$key] = ['ENTITY_TYPE_ID' => $holderTypeId, 'ENTITY_ID' => $holderId];
			}
		}

		if ($unknown === [])
		{
			return;
		}

		$closed = $this->closedCommunicationTypesOfHolders(array_values($unknown), $readerId);
		foreach ($unknown as $key => $holder)
		{
			$holderKey = $holder['ENTITY_TYPE_ID'] . '|' . $holder['ENTITY_ID'];
			$this->closedCommunicationTypes[$key] = $closed[$holderKey] ?? [];
		}
	}

	/**
	 * The rows of the old tab of the history ({@see \CCrmEvent::GetListEx()}) without the values of the
	 * communications closed to the reader. The product writes a row about an activity added to a record with the
	 * value it was held with - a phone, an e-mail ({@see \CCrmActivity::RegisterCommunicationEvent()}) - and
	 * names in the row neither the activity nor the record that holds the value. The holders are found by the
	 * value among the communications of the activities of the record, in one query for the page, and the rule is
	 * the one of a recipient ({@see self::closedRecipients()}): a client of a closed type, or a closed type of
	 * the value. A value whose holder is found no more (the activity is deleted) is closed as to the most
	 * restricted reader: whenever a client or a type of a value is closed to the reader at all. The row stays.
	 *
	 * Whether a row carries a value, and of which type, is told by the value: by the communication that holds it,
	 * and without a holder by its shape ({@see self::typeOfValue()}). The caption of the row - a phrase that may
	 * have been written in another wording, in another language or by another code - is asked last, for a value of
	 * no shape nobody holds; the other rows about the activities of a record keep a text of their own and stay.
	 *
	 * @param array<int|string, array<string, mixed>> $events
	 * @return array<int|string, array<string, mixed>>
	 */
	public function withoutClosedCommunicationValues(array $events, int $readerId): array
	{
		// The rows of the page are looked through in memory: a page with no row about an activity asks nothing.
		$valuesByRecord = [];
		foreach ($events as $key => $event)
		{
			$value = trim((string)($event['EVENT_TEXT_1'] ?? ''));
			$entityTypeId = \CCrmOwnerType::ResolveID((string)($event['ENTITY_TYPE'] ?? ''));
			$entityId = (int)($event['ENTITY_ID'] ?? 0);
			if (
				($event['ENTITY_FIELD'] ?? null) === self::EVENT_FIELD_OF_ACTIVITIES
				&& $value !== ''
				&& mb_strlen($value) <= self::COMMUNICATION_VALUE_LENGTH
				&& $entityId > 0
				&& EntityType::isValid($entityTypeId)
			)
			{
				$valuesByRecord[$entityTypeId . '|' . $entityId][$key] = mb_strtolower($value);
			}
		}

		if ($valuesByRecord === [])
		{
			return $events;
		}

		// Asked before anything is read: the switch, the reader and a portal without settings cost nothing.
		if ($events === [] || !$this->mayCloseAnythingTo($readerId))
		{
			return $events;
		}

		$holders = $this->holdersOfValues($valuesByRecord);
		$records = [];
		foreach (array_keys($valuesByRecord) as $recordKey)
		{
			[$entityTypeId, $entityId] = array_map('intval', explode('|', $recordKey));
			$records[$recordKey] = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $entityId];
		}
		// The pipelines of the records of the page and of their holders are read at once, never per record.
		$this->readPipelinesOfRecords($records, $readerId);
		$holdersOfThePage = [];
		foreach ($holders as $holdersOfRecord)
		{
			foreach ($holdersOfRecord as $holdersOfValue)
			{
				array_push($holdersOfThePage, ...$holdersOfValue);
			}
		}
		$this->readPipelinesOfHolders($holdersOfThePage, $readerId);

		foreach ($valuesByRecord as $recordKey => $values)
		{
			$record = $records[$recordKey];
			$recipients = [];
			$closed = [];
			$isHeldByNobodyClosed = [];
			foreach ($values as $key => $value)
			{
				foreach ($holders[$recordKey][$value] ?? [] as $index => $holder)
				{
					$recipients[$key . '#' . $index] = $holder;
				}

				// A row of another kind keeps a text of its own there: it is no value of anybody, and stays.
				$type = isset($holders[$recordKey][$value])
					? null
					: self::typeOfValue($value)
						?? $this->typeOfCommunicationEvent((string)($events[$key]['EVENT_NAME'] ?? ''))
				;
				if ($type !== null)
				{
					$closed[$key] = $isHeldByNobodyClosed[$type] ??= $this->isCommunicationClosedSomewhere(
						$record['ENTITY_TYPE_ID'],
						$record['ENTITY_ID'],
						$type,
						$readerId,
					);
				}
			}

			foreach (array_keys($this->closedRecipients($recipients, [$record], $readerId)) as $recipientKey)
			{
				$closed[substr((string)$recipientKey, 0, (int)strrpos((string)$recipientKey, '#'))] = true;
			}

			foreach (array_keys(array_filter($closed)) as $key)
			{
				$events[$key]['EVENT_NAME'] = self::withoutValue(
					(string)($events[$key]['EVENT_NAME'] ?? ''),
					(string)$events[$key]['EVENT_TEXT_1'],
				);
				$events[$key]['EVENT_TEXT_1'] = '';
			}
		}

		return $events;
	}

	/**
	 * The rows of the old tab of the history ({@see \CCrmEvent::GetListEx()}) without what a letter or a call closed
	 * to the reader says. The product writes a row about a letter ({@see \CCrmEvent::TYPE_EMAIL}) and a row about a
	 * call (its creation, a change of a field, a file, its removal - {@see \CCrmActivity::createAddEvent()},
	 * `RegisterUpdateEvent()`) for every record the activity is bound to, with its subject, its description, its
	 * parties, and names no activity in it: a row about a call is told by its caption, written by the templates of
	 * a call. The letter or the call of such a row is closed when a record of the row - one of the records the
	 * activity is bound to - has a client closed to the reader, the rule of a closed letter and call
	 * ({@see FormActivityConcealment::closedContentIdsOf()}). The row stays with its date; its text is the one the
	 * feed shows for a closed letter or call, a row about a letter gives no file, and a caption that names a call by
	 * its subject names it by its kind.
	 *
	 * @param array<int|string, array<string, mixed>> $events `EVENT_TYPE`, `EVENT_NAME`, `ENTITY_FIELD` and
	 *     `EVENT_REL_ID` (the event) of each
	 * @return array<int|string, array<string, mixed>>
	 */
	public function withoutClosedLetterEvents(array $events, int $readerId): array
	{
		$eventIds = [];
		$activityKeys = [];
		foreach ($events as $key => $event)
		{
			if (!is_array($event) || (int)($event['EVENT_REL_ID'] ?? 0) <= 0)
			{
				continue;
			}

			if ((int)($event['EVENT_TYPE'] ?? 0) === \CCrmEvent::TYPE_EMAIL)
			{
				$eventIds[$key] = (int)$event['EVENT_REL_ID'];
			}
			elseif (($event['ENTITY_FIELD'] ?? null) === self::EVENT_FIELD_OF_ACTIVITIES)
			{
				$activityKeys[$key] = true;
			}
		}

		// Asked before anything is read or a caption is told: a page with no such row and a reader nothing is
		// closed to cost nothing.
		if (($eventIds === [] && $activityKeys === []) || !$this->mayCloseAnythingTo($readerId))
		{
			return $events;
		}

		$callKeys = [];
		foreach (array_keys($activityKeys) as $key)
		{
			if (self::isCaptionOfCall((string)($events[$key]['EVENT_NAME'] ?? '')))
			{
				$eventIds[$key] = (int)$events[$key]['EVENT_REL_ID'];
				$callKeys[$key] = true;
			}
		}
		if ($eventIds === [])
		{
			return $events;
		}

		$recordsByEvent = [];
		$records = [];
		$relations = EventRelationsTable::query()
			->setSelect(['EVENT_ID', 'ENTITY_TYPE', 'ENTITY_ID'])
			->whereIn('EVENT_ID', array_values(array_unique($eventIds)))
			->fetchAll()
		;
		foreach ($relations as $relation)
		{
			$record = [
				'ENTITY_TYPE_ID' => \CCrmOwnerType::ResolveID((string)$relation['ENTITY_TYPE']),
				'ENTITY_ID' => (int)$relation['ENTITY_ID'],
			];
			$recordsByEvent[(int)$relation['EVENT_ID']][] = $record;
			$records[$record['ENTITY_TYPE_ID'] . '|' . $record['ENTITY_ID']] = $record;
		}
		// The pipelines of the records of the page are read at once, never per record.
		$this->readPipelinesOfRecords(array_values($records), $readerId);

		$closedEventIds = [];
		foreach ($recordsByEvent as $eventId => $recordsOfEvent)
		{
			foreach ($recordsOfEvent as $record)
			{
				$closedTypeIds = $this->closedClientTypeIdsOfRecord(
					$record['ENTITY_TYPE_ID'],
					$record['ENTITY_ID'],
					$readerId,
				);
				if ($closedTypeIds !== [])
				{
					$closedEventIds[$eventId] = true;

					break;
				}
			}
		}

		if ($closedEventIds === [])
		{
			return $events;
		}

		Loc::loadMessages((string)(new \ReflectionClass(TimelineEmailItem::class))->getFileName());
		Loc::loadMessages((string)(new \ReflectionClass(TimelineCallItem::class))->getFileName());
		$letterText = (string)Loc::getMessage('CRM_TIMELINE_BLOCK_EMAIL_CLOSED');
		$callText = (string)Loc::getMessage('CRM_TIMELINE_BLOCK_CALL_CLOSED');
		foreach ($eventIds as $key => $eventId)
		{
			if (!isset($closedEventIds[$eventId]))
			{
				continue;
			}

			$events[$key]['EVENT_TEXT_2'] = '';
			if (isset($callKeys[$key]))
			{
				$events[$key]['EVENT_TEXT_1'] = $callText;
				$events[$key]['EVENT_NAME'] = self::captionOfCallNamedByKind((string)$events[$key]['EVENT_NAME']);

				continue;
			}

			$events[$key]['EVENT_TEXT_1'] = $letterText;
			if (array_key_exists('FILES', $events[$key]))
			{
				$events[$key]['FILES'] = is_array($events[$key]['FILES']) ? [] : '';
			}
		}

		return $events;
	}

	/**
	 * Whether a caption of a row of the history is one of the captions of a row about a call.
	 */
	private static function isCaptionOfCall(string $caption): bool
	{
		return $caption !== '' && self::templateOfCallCaption($caption) !== null;
	}

	/** The caption of a row about a call with the name of the kind of a call in place of its subject. */
	private static function captionOfCallNamedByKind(string $caption): string
	{
		$template = self::templateOfCallCaption($caption);
		if ($template === null || !str_contains($template, '#NAME#'))
		{
			return $caption;
		}

		$kind = self::kindOfActivity(['TYPE_ID' => \CCrmActivityType::Call, 'PROVIDER_ID' => Call::getId()]);

		return str_replace('#NAME#', $kind, $template);
	}

	/**
	 * The template of a caption of a row about a call the caption is written by. A row is written in the language of
	 * the hit that wrote it (its author, a robot, the telephony), so the templates of every language of the portal
	 * are tried, the one of the hit first - all in one expression, the first template that fits is the answer.
	 */
	private static function templateOfCallCaption(string $caption): ?string
	{
		if (self::$templatesOfCallCaption === null)
		{
			// The phrases are the ones of the file of the base class (the one of the database has none).
			$file = (string)(new \ReflectionClass(\CAllCrmActivity::class))->getFileName();
			$templates = [];
			foreach (self::languagesOfThePortal() as $languageId)
			{
				$messages = Loc::loadLanguageFile($file, $languageId);
				foreach (self::CAPTIONS_OF_CALL as $code)
				{
					$template = (string)($messages[$code] ?? '');
					if ($template !== '')
					{
						$templates[$template] = true;
					}
				}
			}
			self::$templatesOfCallCaption = array_keys($templates);
			$alternatives = [];
			foreach (self::$templatesOfCallCaption as $number => $template)
			{
				$quoted = str_replace('\#NAME\#', '.*', preg_quote((string)$template, '/'));
				$alternatives[] = $quoted . '(*MARK:' . $number . ')';
			}
			self::$patternOfCallCaption = $alternatives === [] ? '' : '/^(?:' . implode('|', $alternatives) . ')$/su';
		}

		if (self::$patternOfCallCaption === '' || preg_match(self::$patternOfCallCaption, $caption, $matches) !== 1)
		{
			return null;
		}

		$template = self::$templatesOfCallCaption[(int)($matches['MARK'] ?? -1)] ?? null;

		return $template === null ? null : (string)$template;
	}

	/** @return list<string> the language of the hit, then the active languages of the portal */
	private static function languagesOfThePortal(): array
	{
		$languageIds = [(string)Loc::getCurrentLang()];
		$rows = LanguageTable::getList([
			'select' => ['LID'],
			'filter' => ['=ACTIVE' => 'Y'],
			'cache' => ['ttl' => 86400],
		]);
		while ($row = $rows->fetch())
		{
			$languageIds[] = (string)$row['LID'];
		}

		return array_values(array_unique(array_filter($languageIds)));
	}

	/**
	 * The communications that hold the values, among the ones of the activities bound to the records. Every
	 * activity repeats the holder of the value it was held with, so a holder is read and kept once per record and
	 * value, however long the history of the record is.
	 *
	 * @param array<string, array<int|string, string>> $valuesByRecord "the entity type|the identifier" => the values
	 * @return array<string, array<string, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int, TYPE: string}>>>
	 */
	private function holdersOfValues(array $valuesByRecord): array
	{
		$ofRecords = Query::filter()->logic(ConditionTree::LOGIC_OR);
		$values = [];
		foreach ($valuesByRecord as $recordKey => $valuesOfRecord)
		{
			[$entityTypeId, $entityId] = array_map('intval', explode('|', $recordKey));
			$ofRecords->where(
				Query::filter()->where('BINDING.OWNER_TYPE_ID', $entityTypeId)->where('BINDING.OWNER_ID', $entityId),
			);
			$values += array_fill_keys($valuesOfRecord, true);
		}

		$rows = ActivityCommunicationTable::query()
			->setSelect([
				'TYPE',
				'VALUE',
				'ENTITY_TYPE_ID',
				'ENTITY_ID',
				'RECORD_TYPE_ID' => 'BINDING.OWNER_TYPE_ID',
				'RECORD_ID' => 'BINDING.OWNER_ID',
			])
			->setDistinct()
			->registerRuntimeField(new Reference(
				'BINDING',
				ActivityBindingTable::class,
				Join::on('this.ACTIVITY_ID', 'ref.ACTIVITY_ID'),
				['join_type' => Join::TYPE_INNER],
			))
			->whereIn('VALUE', array_map('strval', array_keys($values)))
			->where($ofRecords)
			->fetchAll()
		;

		$holders = [];
		foreach ($rows as $row)
		{
			$recordKey = (int)$row['RECORD_TYPE_ID'] . '|' . (int)$row['RECORD_ID'];
			$holder = [
				'ENTITY_TYPE_ID' => (int)$row['ENTITY_TYPE_ID'],
				'ENTITY_ID' => (int)$row['ENTITY_ID'],
				'TYPE' => (string)$row['TYPE'],
			];
			// The values are compared in lower case, and two spellings of one value may come back as two rows.
			$holders[$recordKey][mb_strtolower(trim((string)$row['VALUE']))][implode('|', $holder)] = $holder;
		}

		foreach ($holders as $recordKey => $holdersOfRecord)
		{
			$holders[$recordKey] = array_map('array_values', $holdersOfRecord);
		}

		return $holders;
	}

	/**
	 * Whether a value nobody is known to hold may be a closed one: a client of some type is closed to the reader
	 * in the record, or the type of the value is closed to him in some pipeline of some record that holds values.
	 */
	private function isCommunicationClosedSomewhere(int $entityTypeId, int $entityId, string $type, int $readerId): bool
	{
		if ($this->closedClientTypeIdsOfRecord($entityTypeId, $entityId, $readerId) !== [])
		{
			return true;
		}

		foreach (self::HOLDERS_OF_COMMUNICATIONS as $holderTypeId)
		{
			$closedTypes = $this->multifields->unavailableTypeIds(EntityType::fromId($holderTypeId), null, $readerId);
			if (in_array($type, $closedTypes, true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The type of a value nobody is known to hold, told by its shape: an address of the mail, a number, an address
	 * of a messenger of an open line, a link. Null for a text of no such shape.
	 */
	public static function typeOfValue(string $value): ?string
	{
		$digits = (string)preg_replace('/\D+/', '', $value);

		return match (true)
		{
			preg_match('/^[^\s@]+@[^\s@]+$/u', $value) === 1 => \CCrmFieldMulti::EMAIL,
			preg_match('/^\+?[\d\s()\-]+$/', $value) === 1 && strlen($digits) >= self::PHONE_DIGITS_TOLD_BY
				=> \CCrmFieldMulti::PHONE,
			preg_match('/^[a-z0-9_.\-]+\|\S/i', $value) === 1 => \CCrmFieldMulti::IM,
			preg_match('#^(?:https?:)?//\S+$#i', $value) === 1 => \CCrmFieldMulti::WEB,
			default => null,
		};
	}

	/**
	 * The type of the value a row of the old tab was written about, told by the caption of the row: the product
	 * writes it with a phrase of its own that names the type ("A phone is added to the call "#NAME#""), in the
	 * language of the one who held the activity. Null for a row of another kind.
	 */
	private function typeOfCommunicationEvent(string $caption): ?string
	{
		if ($this->communicationEventPatterns === null)
		{
			$this->communicationEventPatterns = [];
			$file = (string)(new \ReflectionMethod(\CCrmActivity::class, 'RegisterCommunicationEvent'))->getFileName();
			$languageIds = array_column(
				LanguageTable::query()->setSelect(['LID'])->setCacheTtl(3600)->fetchAll(),
				'LID',
			);
			foreach (array_unique([Loc::getCurrentLang(), ...$languageIds]) as $languageId)
			{
				foreach ((array)Loc::loadLanguageFile($file, (string)$languageId) as $code => $phrase)
				{
					if (!is_string($phrase) || !preg_match(self::COMMUNICATION_EVENT_CODE, (string)$code, $match))
					{
						continue;
					}

					$parts = array_map(
						static fn (string $part): string => preg_quote($part, '/'),
						explode(self::EVENT_NAME_PLACEHOLDER, $phrase),
					);
					$this->communicationEventPatterns['/^' . implode('.*', $parts) . '$/su'] = $match[1];
				}
			}
		}

		foreach ($this->communicationEventPatterns as $pattern => $type)
		{
			if (preg_match($pattern, $caption))
			{
				return $type;
			}
		}

		return null;
	}

	/**
	 * A caption of a row without the value the row is cut of: the product puts the subject of the activity into
	 * the caption, and the telephony makes the subject of a call of the number.
	 */
	private static function withoutValue(string $caption, string $value): string
	{
		$value = trim($value);
		$caption = $value === '' ? $caption : str_ireplace($value, '', $caption);
		$digits = substr((string)preg_replace('/\D+/', '', $value), -10);
		if (strlen($digits) < self::PHONE_DIGITS_TOLD_BY)
		{
			return $caption;
		}

		return (string)preg_replace_callback(
			'/\+?\d[\d\s()\-]{5,}\d/',
			static fn (array $match): string => str_contains((string)preg_replace('/\D+/', '', $match[0]), $digits)
				? ''
				: $match[0]
			,
			$caption,
		);
	}

	/**
	 * Whether a client of the given entity type (a contact, a company) is closed to the reader in a record: the
	 * client field of the record that holds such a client is. Asked by the type of the client, never by its
	 * identifier - for the cards of the timeline that read the client of an activity or of an entry while they
	 * are drawn (an activity of a to-do, a letter, a booking, a document).
	 */
	public function isClientClosed(int $ownerTypeId, ?int $ownerCategoryId, int $clientTypeId, int $readerId): bool
	{
		return isset(self::CONVERSION_FIELDS[$clientTypeId])
			&& EntityType::isValid($ownerTypeId)
			&& $this->isAnyFieldClosed(
				EntityType::fromId($ownerTypeId),
				$ownerCategoryId,
				$readerId,
				self::CONVERSION_FIELDS[$clientTypeId],
			)
		;
	}

	/**
	 * {@see self::isClientClosed()} for an activity shown outside a card: the client is closed when it is closed
	 * in any record the activity is bound to.
	 *
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID` of the bindings of the activity
	 */
	public function isClientClosedInSomeBinding(array $bindings, int $clientTypeId, int $readerId): bool
	{
		$probe = ['COMMUNICATION' => ['ENTITY_TYPE_ID' => $clientTypeId]];
		$cut = $this->withoutClosedValuesOfBoundActivity($probe, $bindings, $readerId);

		return !empty($cut['COMMUNICATION']['IS_HIDDEN']);
	}

	/**
	 * {@see self::isClientClosed()} for a card that reads the client of an entry while it is drawn: the client is
	 * closed when it is closed in any record the entry is bound to, the record of the card among them - the way
	 * the communication of an activity is cut ({@see self::withoutClosedValuesOfActivityOfRecords()}). A client
	 * the reader named himself (the record of the card he opened) is no value he learns from the entry, and stays.
	 *
	 * @param list<array<string, mixed>> $records the records the entry is bound to (`ENTITY_TYPE_ID`, `ENTITY_ID`)
	 * @param int $clientId 0 when the entry does not tell which record its client is
	 * @param list<array<string, mixed>> $namedRecords the records the reader named himself
	 */
	public function isClientClosedInSomeRecord(
		array $records,
		int $clientTypeId,
		int $clientId,
		int $readerId,
		array $namedRecords = [],
	): bool
	{
		if (!isset(self::CONVERSION_FIELDS[$clientTypeId]))
		{
			return false;
		}

		if ($clientId > 0 && isset(self::keysOf($namedRecords)[$clientTypeId . '|' . $clientId]))
		{
			return false;
		}

		foreach ($this->ownersOf([], $records, $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			if ($this->isClientClosed($ownerTypeId, $ownerCategoryId, $clientTypeId, $readerId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * An activity read past the timeline, without a subject the product made of a client hidden from the reader
	 * ({@see self::isSubjectAboutClient()}): the row stays under the name of the kind of the activity.
	 *
	 * @param array<string, mixed> $activity `SUBJECT`, and `TYPE_ID`, `PROVIDER_ID`, `DIRECTION` where known
	 * @param list<array<string, mixed>> $hiddenClients `TITLE` and `VALUE` of the communications hidden from him
	 * @return array<string, mixed>
	 */
	public static function withoutSubjectAboutClients(array $activity, array $hiddenClients): array
	{
		if (
			$hiddenClients !== []
			&& is_string($activity['SUBJECT'] ?? null)
			&& self::isSubjectAboutClient($activity, $hiddenClients)
		)
		{
			$activity['SUBJECT'] = self::kindOfActivity($activity);
		}

		return $activity;
	}

	/**
	 * The types of the clients (a contact, a company) of a record closed to the reader: the client field of the
	 * record that holds such a client is closed in the pipeline of the record. Asked by the surfaces that offer
	 * the client of a record as the one an activity is composed for (a message, a letter, a call): a client the
	 * reader may not see is no one he may write to from the record. Costs nothing to a reader nothing is hidden
	 * from.
	 *
	 * @return array<int, true> the entity types of the closed clients
	 */
	public function closedClientTypeIdsOfRecord(int $entityTypeId, int $entityId, int $readerId): array
	{
		if (!EntityType::isValid($entityTypeId) || !$this->mayCloseAnythingTo($readerId))
		{
			return [];
		}

		$record = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $entityId];
		$closed = [];
		foreach (array_keys(self::CONVERSION_FIELDS) as $clientTypeId)
		{
			if ($this->isClientClosedInSomeRecord([$record], $clientTypeId, 0, $readerId))
			{
				$closed[$clientTypeId] = true;
			}
		}

		return $closed;
	}

	/**
	 * The types of the multifield (an e-mail, a phone, a messenger, a site) closed to the reader in the records
	 * that hold them (a lead, a contact, a company), every record by its own pipeline; a reader not known is
	 * answered by the union over the pipelines. A value of such a type is neither shown to the reader nor used
	 * by him: it is no address he may write to or call. Costs nothing to a reader nothing is hidden from, and
	 * one query per entity type while the pipelines of the type close different types.
	 *
	 * @param array<int|string, mixed> $holders `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @return array<string, array<string, true>> "the entity type|the identifier" => the closed types
	 */
	public function closedCommunicationTypesOfHolders(array $holders, int $readerId): array
	{
		if (!$this->mayCloseAnythingTo($readerId))
		{
			return [];
		}

		$closed = [];
		foreach (self::idsByEntityType($holders) as $entityTypeId => $entityIds)
		{
			$typeIdsByHolder = $this->multifields->unavailableTypeIdsByElement(
				EntityType::fromId($entityTypeId),
				$entityIds,
				$readerId,
				fn (array $ids): array => $readerId === self::READER_UNKNOWN
					? []
					: $this->categoryIdsOfRecords($entityTypeId, $ids)
				,
			);
			foreach ($typeIdsByHolder as $entityId => $typeIds)
			{
				$closed[$entityTypeId . '|' . $entityId] = array_fill_keys($typeIds, true);
			}
		}

		return $closed;
	}

	/**
	 * Reads the pipelines of the holders of the addresses a page is going to be cut by
	 * ({@see self::closedRecipients()}), so that no record of the page reads the pipelines of its holders by itself.
	 * They are read by the very question the cut asks ({@see self::closedCommunicationTypesOfHolders()}): one query
	 * per entity type, only while the pipelines of the type close different types of an address, and none for a
	 * reader nothing is hidden from.
	 *
	 * @param array<int|string, mixed> $holders `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 */
	public function readPipelinesOfHolders(array $holders, int $readerId): void
	{
		$this->closedCommunicationTypesOfHolders($holders, $readerId);
	}

	/**
	 * The one rule of a recipient: which of the recipients the reader may neither be offered nor address from
	 * the records he composes for. A recipient is closed when
	 * - it is a contact or a company and the client field that holds such a client is closed to the reader in
	 *   one of the records, unless it is one of the records itself (the reader named it), or
	 * - the type of its address (`TYPE`: an e-mail, a phone, a messenger) is closed to the reader in the record
	 *   that holds the address - named by the reader or not: a closed value is no address to anybody, or
	 * - it was reached through another record (`VIA_ENTITY_TYPE_ID`, `VIA_ENTITY_ID`: the contacts of the
	 *   company of the record) whose client field that holds it is closed to the reader.
	 * An address without a record is what the reader typed himself, and stays. The answer is given by the type,
	 * never by the value, so it tells nothing about the value.
	 *
	 * @param array<int|string, mixed> $recipients `ENTITY_TYPE_ID`, `ENTITY_ID` and `TYPE` of each
	 * @param array<int|string, mixed> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of the records composed for
	 * @param array<int, true> $closedClientTypeIds the types of the clients known to be closed already (of the
	 *     activity the new one continues)
	 * @return array<int|string, true> the keys of the closed recipients
	 */
	public function closedRecipients(
		array $recipients,
		array $records,
		int $readerId,
		array $closedClientTypeIds = [],
	): array
	{
		if (!$this->mayCloseAnythingTo($readerId))
		{
			return [];
		}

		foreach (self::idsByEntityType($records) as $entityTypeId => $entityIds)
		{
			foreach ($entityIds as $entityId)
			{
				$closedClientTypeIds += $this->closedClientTypeIdsOfRecord($entityTypeId, $entityId, $readerId);
			}
		}

		$named = self::keysOf($records);
		$closedTypes = $this->closedCommunicationTypesOfHolders($recipients, $readerId);
		$closedThrough = [];
		$closed = [];
		foreach ($recipients as $key => $recipient)
		{
			$typeId = is_array($recipient) ? (int)($recipient['ENTITY_TYPE_ID'] ?? 0) : 0;
			$id = is_array($recipient) ? (int)($recipient['ENTITY_ID'] ?? 0) : 0;
			if ($id <= 0)
			{
				continue;
			}

			$holder = $typeId . '|' . $id;
			$viaTypeId = (int)($recipient['VIA_ENTITY_TYPE_ID'] ?? 0);
			$viaId = (int)($recipient['VIA_ENTITY_ID'] ?? 0);
			$via = $viaTypeId . '|' . $viaId;
			if ($viaId > 0 && !isset($named[$holder]))
			{
				$closedThrough[$via] ??= $this->closedClientTypeIdsOfRecord($viaTypeId, $viaId, $readerId);
			}
			if (
				(isset($closedClientTypeIds[$typeId]) && !isset($named[$holder]))
				|| isset($closedTypes[$holder][mb_strtoupper((string)($recipient['TYPE'] ?? ''))])
				|| ($viaId > 0 && !isset($named[$holder]) && isset($closedThrough[$via][$typeId]))
			)
			{
				$closed[$key] = true;
			}
		}

		return $closed;
	}

	/**
	 * Whether a client of the given type, reached through a record that holds it in its own client field (the
	 * company of a contact, the contacts of a company), is closed to the reader there - the rule of a recipient
	 * reached through another record ({@see self::closedRecipients()}).
	 */
	public function isClientClosedThrough(int $throughTypeId, int $throughId, int $clientTypeId, int $readerId): bool
	{
		return $throughId > 0
			&& isset($this->closedClientTypeIdsOfRecord($throughTypeId, $throughId, $readerId)[$clientTypeId]);
	}

	/**
	 * The records the old editor names (`entityType` - the name of the type, `entityId`, `entityDescription`):
	 * the company of a contact is a value of the contact, and goes from its description when the company field
	 * is closed to the reader in the contact. The pipelines of the contacts are read at once.
	 *
	 * @param array<int|string, mixed> $items
	 * @return array<int|string, mixed> the keys are kept
	 */
	public function withoutClosedCompaniesOfContacts(array $items, int $readerId): array
	{
		if (!$this->mayCloseAnythingTo($readerId))
		{
			return $items;
		}

		$described = [];
		foreach ($items as $key => $item)
		{
			if (
				is_array($item)
				&& (string)($item['entityDescription'] ?? '') !== ''
				&& mb_strtoupper((string)($item['entityType'] ?? '')) === \CCrmOwnerType::ContactName
			)
			{
				$described[$key] = (int)($item['entityId'] ?? 0);
			}
		}
		$this->readPipelinesOfRecords(
			array_map(
				static fn (int $id): array => ['ENTITY_TYPE_ID' => \CCrmOwnerType::Contact, 'ENTITY_ID' => $id],
				array_values($described),
			),
			$readerId,
		);
		foreach ($described as $key => $contactId)
		{
			if ($this->isClientClosedThrough(\CCrmOwnerType::Contact, $contactId, \CCrmOwnerType::Company, $readerId))
			{
				$items[$key]['entityDescription'] = '';
			}
		}

		return $items;
	}

	/**
	 * @param list<int> $entityIds
	 * @return array<int, int> the identifier of a record => its pipeline; a record without one is absent
	 */
	private function categoryIdsOfRecords(int $entityTypeId, array $entityIds): array
	{
		$categoryIds = [];
		foreach ($this->idsByPipeline($entityTypeId, $entityIds) as $categoryId => $idsOfPipeline)
		{
			$categoryIds += array_fill_keys($idsOfPipeline, $categoryId);
		}

		return $categoryIds;
	}

	/** The name the product gives to a client the reader may not see. */
	public static function hiddenClientTitle(): string
	{
		Loc::loadMessages((string)(new \ReflectionClass(\CCrmActivity::class))->getFileName());

		return (string)Loc::getMessage('CRM_ACTIVITY_HIDDEN_CLIENT');
	}

	/**
	 * Whether a field of a record is closed to the reader in the pipeline of the record - for the cards of the
	 * timeline that read a value of another record while they are drawn (the photo of the contact of a call,
	 * the dates of the past deals of a client).
	 */
	public function isFieldClosed(int $entityTypeId, ?int $categoryId, string $fieldName, int $readerId): bool
	{
		return EntityType::isValid($entityTypeId)
			&& $this->isAnyFieldClosed(EntityType::fromId($entityTypeId), $categoryId, $readerId, [$fieldName])
		;
	}

	/**
	 * The names of the fields closed to the reader in some pipeline, by entity type - what a surface that lists
	 * the entries of many records narrows the changes it has to look at by. Empty for an administrator, with
	 * the switch off and on a portal that configured nothing.
	 *
	 * @param int[] $entityTypeIds
	 * @return array<int, list<string>>
	 */
	public function fieldNamesClosedInSomePipeline(array $entityTypeIds, int $readerId): array
	{
		$namesByType = [];
		foreach (array_unique(array_map('intval', $entityTypeIds)) as $entityTypeId)
		{
			if (!EntityType::isValid($entityTypeId))
			{
				continue;
			}

			$entityType = EntityType::fromId($entityTypeId);
			$names = array_keys($this->closedFieldNames($entityType, null, $readerId));
			if ($names !== [])
			{
				$namesByType[$entityType->getId()] = array_map('strval', $names);
			}
		}

		return $namesByType;
	}

	/**
	 * What a list no card owns leaves out, told the way its query can leave it out by itself: the changes of
	 * the fields closed to the reader, as groups "the records of this entity type - these names". The list is
	 * of the entries bound to the records of the filter, and an entry about a change is cut by the record it is
	 * about (decision 59), which may be another record than the ones of the filter - the history of a lead is
	 * bound to the deal made of it.
	 *
	 * A record of the filter is cut by its own pipeline: the pipelines are read in one query per entity type.
	 * Any other record is cut by the union over the pipelines of its type, which closes no less. Every entity
	 * type that carries a setting is in the answer, and none is asked about separately.
	 *
	 * Empty for an administrator, with the switch off and on a portal that configured nothing.
	 *
	 * @param list<array<string, mixed>> $records the records of the filter (`ENTITY_TYPE_ID`, `ENTITY_ID`)
	 * @return list<array{
	 *     ENTITY_TYPE_ID: int,
	 *     ENTITY_IDS: list<int>|null,
	 *     EXCEPT_ENTITY_IDS: list<int>,
	 *     FIELD_NAMES: list<string>,
	 * }> a group is about the records listed, or - with null - about every record but the excepted ones
	 */
	public function closedChangesOfList(array $records, int $readerId): array
	{
		$idsByType = self::idsByEntityType($records);
		$changes = [];
		foreach ($this->entityTypeIdsWithAnySetting() as $entityTypeId)
		{
			$entityType = EntityType::fromId($entityTypeId);
			$closedSomewhere = array_keys($this->closedFieldNames($entityType, null, $readerId));
			if ($closedSomewhere === [])
			{
				continue;
			}

			$idsOfKnownPipelines = [];
			$idsByPipeline = $readerId === self::READER_UNKNOWN
				? []
				: $this->idsByPipeline($entityTypeId, $idsByType[$entityTypeId] ?? [])
			;
			foreach ($idsByPipeline as $categoryId => $entityIds)
			{
				$idsOfKnownPipelines = [...$idsOfKnownPipelines, ...$entityIds];
				$closedHere = array_keys($this->closedFieldNames($entityType, (int)$categoryId, $readerId));
				if ($closedHere !== [])
				{
					$changes[] = [
						'ENTITY_TYPE_ID' => $entityTypeId,
						'ENTITY_IDS' => $entityIds,
						'EXCEPT_ENTITY_IDS' => [],
						'FIELD_NAMES' => array_map('strval', $closedHere),
					];
				}
			}

			$changes[] = [
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_IDS' => null,
				'EXCEPT_ENTITY_IDS' => $idsOfKnownPipelines,
				'FIELD_NAMES' => array_map('strval', $closedSomewhere),
			];
		}

		return $changes;
	}

	/**
	 * {@see self::closedChangesOfList()} told about the entries of a creation: the groups of the records whose
	 * entry of the creation is answered without its author or without its time
	 * ({@see self::withoutClosedSnapshots()}). A list filtered or ordered by what such an entry lost leaves the
	 * entry out by its query. The template of a recurring deal is told by the union over the pipelines of the deals.
	 *
	 * @param list<array<string, mixed>> $closedChanges
	 * @return list<array{
	 *     ENTITY_TYPE_ID: int,
	 *     ENTITY_IDS: list<int>|null,
	 *     EXCEPT_ENTITY_IDS: list<int>,
	 *     IS_AUTHOR_CLOSED: bool,
	 *     IS_TIME_CLOSED: bool,
	 * }>
	 */
	public static function closedCreationsOf(array $closedChanges): array
	{
		$creations = [];
		foreach ($closedChanges as $group)
		{
			$names = array_map('strval', (array)($group['FIELD_NAMES'] ?? []));
			$creation = [
				'ENTITY_TYPE_ID' => (int)($group['ENTITY_TYPE_ID'] ?? 0),
				'ENTITY_IDS' => $group['ENTITY_IDS'] ?? null,
				'EXCEPT_ENTITY_IDS' => (array)($group['EXCEPT_ENTITY_IDS'] ?? []),
				'IS_AUTHOR_CLOSED' => array_intersect(self::CREATOR_FIELD, $names) !== [],
				'IS_TIME_CLOSED' => array_intersect(self::CREATION_TIME_FIELD, $names) !== [],
			];
			if (!$creation['IS_AUTHOR_CLOSED'] && !$creation['IS_TIME_CLOSED'])
			{
				continue;
			}

			$creations[] = $creation;
			if ($creation['ENTITY_TYPE_ID'] === \CCrmOwnerType::Deal && $creation['ENTITY_IDS'] === null)
			{
				$template = ['ENTITY_TYPE_ID' => \CCrmOwnerType::DealRecurring, 'EXCEPT_ENTITY_IDS' => []];
				$creations[] = $template + $creation;
			}
		}

		return $creations;
	}

	/**
	 * Reads the pipelines of the records a page of bound entries is going to be cut by, in one query per entity
	 * type, so that {@see self::withoutClosedSnapshotsOfBoundEntry()} and
	 * {@see self::withoutClosedDisplayValuesOfBoundEntry()} called for every entry of the page read none. Only
	 * the entries that carry anything to cut are looked at, and only the entity types something is closed in.
	 *
	 * @param array<int|string, array<string, mixed>> $entries the rows of the page, each with its `BINDINGS`
	 */
	public function readPipelinesOfBoundEntries(array $entries, int $readerId): void
	{
		if ($readerId === self::READER_UNKNOWN)
		{
			return;
		}

		$ruledTypeIds = array_fill_keys($this->entityTypeIdsWithAnySetting(), true);
		if ($ruledTypeIds === [])
		{
			return;
		}

		$records = [];
		foreach ($entries as $entry)
		{
			$associatedTypeId = (int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0);
			if (!self::carriesSnapshots($entry) && !self::carriesDisplayValues($associatedTypeId))
			{
				continue;
			}

			$records = [...$records, ...self::recordsCreatedBy($entry)];

			if (EntityType::isValid($associatedTypeId))
			{
				$records[] = [
					'ENTITY_TYPE_ID' => $associatedTypeId,
					'ENTITY_ID' => (int)($entry['ASSOCIATED_ENTITY_ID'] ?? 0),
				];
			}
			elseif (is_array($entry['BINDINGS'] ?? null))
			{
				$records = [...$records, ...array_values($entry['BINDINGS'])];
			}
		}

		foreach (self::idsByEntityType($records) as $entityTypeId => $entityIds)
		{
			if (
				isset($ruledTypeIds[$entityTypeId])
				&& $this->closedFieldNames(EntityType::fromId($entityTypeId), null, $readerId) !== []
			)
			{
				$this->idsByPipeline($entityTypeId, $entityIds);
			}
		}
	}

	/**
	 * Whether an entry keeps the values {@see self::withoutClosedSnapshots()} cuts: only the entries of a
	 * creation and of a conversion do, in their settings - and the entry of the creation of a record of the CRM
	 * by itself, in its author and its time.
	 *
	 * @param array<string, mixed> $entry
	 */
	private static function carriesSnapshots(array $entry): bool
	{
		$typeId = (int)($entry['TYPE_ID'] ?? 0);
		if ($typeId === TimelineType::CREATION && self::isAboutRecord($entry))
		{
			return true;
		}

		return ($typeId === TimelineType::CREATION || $typeId === TimelineType::CONVERSION)
			&& is_array($entry['SETTINGS'] ?? null)
			&& $entry['SETTINGS'] !== []
		;
	}

	/**
	 * The entity type whose fields an entry about a record repeats: the template of a recurring deal is a deal.
	 */
	private static function recordTypeIdOf(int $associatedTypeId): int
	{
		return $associatedTypeId === \CCrmOwnerType::DealRecurring ? \CCrmOwnerType::Deal : $associatedTypeId;
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	private static function isAboutRecord(array $entry): bool
	{
		return EntityType::isValid(self::recordTypeIdOf((int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0)));
	}

	/** Whether {@see self::withoutClosedDisplayValues()} cuts anything of an entry about such an entity. */
	private static function carriesDisplayValues(int $associatedTypeId): bool
	{
		return $associatedTypeId === \CCrmOwnerType::Activity || isset(self::ENTITY_INFO_FIELDS[$associatedTypeId]);
	}

	/**
	 * The entity types of the CRM that carry any setting, asked about all at once: the memory of the service
	 * answers a repeated question, and a portal that configured nothing answers with an empty list.
	 *
	 * @return list<int>
	 */
	private function entityTypeIdsWithAnySetting(): array
	{
		$entityTypeIds = [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
			...EntityType::getSmartProcessBasedStaticEntityTypeIds(),
		];
		$dynamicTypes = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadStages' => false,
			'isLoadCategories' => false,
		])->getTypes();
		foreach ($dynamicTypes as $dynamicType)
		{
			$entityTypeIds[] = (int)$dynamicType->getEntityTypeId();
		}

		return ServiceLocator::getInstance()->get(AvailabilityService::class)->entityTypeIdsWithAnySetting(
			$entityTypeIds,
		);
	}

	/**
	 * @param array<int|string, mixed> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @return array<int, list<int>> the entity type => the identifiers of its records
	 */
	private static function idsByEntityType(array $records): array
	{
		$idsByType = [];
		foreach ($records as $record)
		{
			$entityTypeId = is_array($record) ? (int)($record['ENTITY_TYPE_ID'] ?? 0) : 0;
			$entityId = is_array($record) ? (int)($record['ENTITY_ID'] ?? 0) : 0;
			if ($entityId > 0 && EntityType::isValid($entityTypeId))
			{
				$idsByType[$entityTypeId][$entityId] = $entityId;
			}
		}

		return array_map('array_values', $idsByType);
	}

	/**
	 * The records of one entity type by their pipelines, the pipelines not known yet read in one query and
	 * remembered for {@see self::categoryIdOfRecord()}. A record that is gone and a record of an entity type
	 * without pipelines are in no group.
	 *
	 * @param list<int> $entityIds
	 * @return array<int, list<int>> the pipeline => the identifiers of its records
	 */
	private function idsByPipeline(int $entityTypeId, array $entityIds): array
	{
		$factory = $entityIds === [] ? null : Container::getInstance()->getFactory($entityTypeId);
		if (!$factory?->isCategoriesSupported())
		{
			return [];
		}

		$unknownIds = array_values(array_filter(
			$entityIds,
			fn (int $entityId): bool => !array_key_exists($entityTypeId . '|' . $entityId, $this->recordCategoryIds),
		));
		$categoryField = $factory->getEntityFieldNameByMap(Item::FIELD_NAME_CATEGORY_ID);
		$dataClass = $factory->getDataClass();
		if ($unknownIds !== [] && $dataClass::getEntity()->hasField($categoryField))
		{
			$rows = $dataClass::getList([
				'select' => ['ID', $categoryField],
				'filter' => ['@ID' => $unknownIds],
			]);
			while ($row = $rows->fetch())
			{
				if ($row[$categoryField] !== null)
				{
					$this->recordCategoryIds[$entityTypeId . '|' . (int)$row['ID']] = (int)$row[$categoryField];
				}
			}

			// A record that is gone is asked about no more: it is cut by the union over the pipelines.
			foreach ($unknownIds as $entityId)
			{
				$this->recordCategoryIds[$entityTypeId . '|' . $entityId] ??= null;
			}
		}

		$idsByPipeline = [];
		foreach ($entityIds as $entityId)
		{
			$categoryId = $this->recordCategoryIds[$entityTypeId . '|' . $entityId] ?? null;
			if ($categoryId !== null)
			{
				$idsByPipeline[$categoryId][] = $entityId;
			}
		}

		return $idsByPipeline;
	}

	/**
	 * {@see self::isTimelineEntryClosed()} for a surface no card owns - the REST list of the entries, a push to
	 * a tag: an entry about a change of a field is cut by the record it is about, in the pipeline of that record.
	 *
	 * @param array<string, mixed> $entry
	 * @param int $readerId {@see self::READER_UNKNOWN} for a message built once for everybody
	 */
	public function isBoundEntryClosed(array $entry, int $readerId): bool
	{
		if ((int)($entry['TYPE_ID'] ?? 0) !== TimelineType::MODIFICATION)
		{
			return false;
		}

		foreach ($this->ownersOf($entry, [], $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			if ($this->isTimelineEntryClosed($entry, $ownerTypeId, $ownerCategoryId, $readerId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * {@see self::withoutClosedSnapshots()} for a surface no card owns ({@see self::ownersOf()}).
	 *
	 * @param array<string, mixed> $entry
	 * @param list<array<string, mixed>>|\Closure(): list<array<string, mixed>> $bindings the records the entry
	 * is bound to (`ENTITY_TYPE_ID`, `ENTITY_ID`), or the way to read them when they are needed
	 * @param int $readerId {@see self::READER_UNKNOWN} for a message built once for everybody
	 * @return array<string, mixed>
	 */
	public function withoutClosedSnapshotsOfBoundEntry(array $entry, array|\Closure $bindings, int $readerId): array
	{
		// Asked before the owners: their pipelines are not read for an entry that keeps no snapshot.
		if (!self::carriesSnapshots($entry))
		{
			return $entry;
		}

		// The author of a conversion is cut by the records it created, whatever the source owns.
		$entry = $this->withoutClosedAuthorOfConversion($entry, $readerId);
		foreach ($this->ownersOf($entry, $bindings, $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			$entry = $this->withoutClosedSnapshots($entry, $ownerTypeId, $ownerCategoryId, $readerId);
		}

		return $entry;
	}

	/**
	 * {@see self::withoutClosedDisplayValues()} for a surface no card owns ({@see self::ownersOf()}).
	 *
	 * @param array<string, mixed> $entry
	 * @param list<array<string, mixed>>|\Closure(): list<array<string, mixed>> $bindings
	 * @param int $readerId {@see self::READER_UNKNOWN} for a message built once for everybody
	 * @param list<array<string, mixed>> $namedRecords the records the reader named himself (`ENTITY_TYPE_ID`,
	 * `ENTITY_ID`): the record of the card he opened, the records he lists the entries of. Such a record is no
	 * hidden client of the entry
	 * @return array<string, mixed>
	 */
	public function withoutClosedDisplayValuesOfBoundEntry(
		array $entry,
		array|\Closure $bindings,
		int $readerId,
		array $namedRecords = [],
	): array
	{
		if (
			!is_array($entry['ASSOCIATED_ENTITY'] ?? null)
			|| !self::carriesDisplayValues((int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0))
		)
		{
			return $entry;
		}

		if ($bindings instanceof \Closure)
		{
			// Read once: by the owners, and by the owner of the activity when it is a client.
			$read = $bindings;
			$bound = null;
			$bindings = static function () use ($read, &$bound): array {
				return $bound ??= $read();
			};
		}

		$namedClients = self::keysOf($namedRecords);
		foreach ($this->ownersOf($entry, $bindings, $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			$entry = $this->displayValuesCut(
				$entry,
				$ownerTypeId,
				$ownerCategoryId,
				$readerId,
				$namedClients,
				$bindings,
			);
		}

		return $this->withoutClosedValuesOfCommunicationsOfEntry($entry, $readerId);
	}

	/**
	 * {@see self::withoutClosedValuesOfActivity()} for an activity a card lists by itself, past the entries of
	 * the history (the planned activities): cut by every record the activity is bound to, as everywhere else.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>> $records the records the activity is bound to (`ENTITY_TYPE_ID`,
	 * `ENTITY_ID`), the record of the card among them
	 * @param list<array<string, mixed>> $namedRecords the records the reader named himself - the one of the card
	 * @return array<string, mixed>
	 */
	public function withoutClosedValuesOfActivityOfRecords(
		array $activity,
		array $records,
		int $readerId,
		array $namedRecords = [],
	): array
	{
		$namedClients = self::keysOf($namedRecords);
		foreach ($this->ownersOf([], $records, $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			$activity = $this->activityCut(
				$activity,
				$ownerTypeId,
				$ownerCategoryId,
				$readerId,
				$namedClients,
				$records,
			);
		}

		return $this->withoutClosedValuesOfCommunications($activity, $readerId);
	}

	/**
	 * Whether anything at all may be closed to the reader: the switch is on, the reader is none the settings
	 * never hide anything from, and some entity type carries a setting. Asked before a surface reads anything
	 * to cut by, it costs an administrator and a switched off portal no query.
	 *
	 * Three questions, the cheapest first. The administrator of the portal the hit is served to is known by his
	 * session and is released at once, with no read. Then the settings: the answer is shared by every reader, and
	 * a portal that configured nothing stops here. The rights of an employee are read from his roles, so they are
	 * asked last - a read a portal without settings would pay for nothing.
	 */
	public function mayCloseAnythingTo(int $readerId): bool
	{
		if (!(new SystemFieldFeature())->isAvailabilityEnabled())
		{
			return false;
		}

		// A list asks about every record of its page: the answer is kept while the settings are the same.
		$key = AvailabilityService::memoryGeneration() . '|' . $readerId;

		return $this->mayCloseAnythingTo[$key] ??= !self::isAdministratorOfTheHit($readerId)
			&& $this->entityTypeIdsWithAnySetting() !== []
			&& !ServiceLocator::getInstance()->get(AvailabilityService::class)->isExemptFromHiding($readerId)
		;
	}

	/**
	 * Whether the search index of a record of the type carries a value closed to the reader though no field of the
	 * record itself is: the index of a deal, of a quote and of an invoice is made of the names and the addresses of
	 * its clients as well. Any field closed in any pipeline of a contact or a company counts - the pipeline of the
	 * client is not read for it. No query for a reader {@see self::mayCloseAnythingTo()} releases.
	 */
	public function closesAClientInTheSearchIndexOf(int $entityTypeId, int $readerId): bool
	{
		if (
			!in_array($entityTypeId, [\CCrmOwnerType::Deal, \CCrmOwnerType::Quote, \CCrmOwnerType::Invoice], true)
			|| !$this->mayCloseAnythingTo($readerId)
		)
		{
			return false;
		}

		$key = $readerId . '|' . AvailabilityService::memoryGeneration();
		if (!isset($this->closesAClientInTheSearchIndex[$key]))
		{
			$this->closesAClientInTheSearchIndex[$key] = false;
			foreach ([EntityType::contact(), EntityType::company()] as $clientType)
			{
				$namesByCategory = $this->surfaceGuard->namesByCategory(
					$clientType,
					null,
					$readerId,
					NameDictionary::Canonical,
				);
				if (array_filter($namesByCategory) !== [])
				{
					$this->closesAClientInTheSearchIndex[$key] = true;
					break;
				}
			}
		}

		return $this->closesAClientInTheSearchIndex[$key];
	}

	/**
	 * Whether the reader is the user of the hit and an administrator of the portal: told by the session alone.
	 * Any other reader is asked about in full ({@see AvailabilityService::isExemptFromHiding()}).
	 */
	private static function isAdministratorOfTheHit(int $readerId): bool
	{
		global $USER;

		return $readerId > 0
			&& $USER instanceof \CUser
			&& (int)$USER->GetID() === $readerId
			&& $USER->IsAdmin()
		;
	}

	/**
	 * The pipeline of a record a surface knows already (the record of a card), so that it is not read anew.
	 */
	public function rememberPipeline(int $entityTypeId, int $entityId, ?int $categoryId): void
	{
		$this->recordCategoryIds[$entityTypeId . '|' . $entityId] = $categoryId;
	}

	/**
	 * Reads the pipelines of the records a page is going to be cut by, in one query per entity type something is
	 * closed in, so that no cut of the page reads the pipeline of a record by itself.
	 *
	 * @param array<int|string, mixed> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 */
	public function readPipelinesOfRecords(array $records, int $readerId): void
	{
		if ($readerId === self::READER_UNKNOWN)
		{
			return;
		}

		foreach (self::idsByEntityType($records) as $entityTypeId => $entityIds)
		{
			if ($this->closedFieldNames(EntityType::fromId($entityTypeId), null, $readerId) !== [])
			{
				$this->idsByPipeline($entityTypeId, $entityIds);
			}
		}
	}

	/**
	 * The records an entry is bound to, as a list no card owns gives them to its reader, without the bindings
	 * that tell a client closed to him. A contact or a company bound next to a record whose client field is
	 * closed to the reader is the value of that field, and goes. A client the reader named himself (he lists
	 * the entries of that very contact) stays, and then the record that keeps it as a closed client goes,
	 * unless the reader named it too: the answer never joins by itself a record and its closed client.
	 *
	 * What is left is what the reader could tell without the bindings: an entry listed for two records he
	 * named is bound to both.
	 *
	 * @param list<array<string, mixed>> $bindings `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @param list<array<string, mixed>> $namedRecords the records the reader lists the entries of
	 * @return list<array<string, mixed>>
	 */
	public function withoutBindingsOfClosedClients(array $bindings, array $namedRecords, int $readerId): array
	{
		$closers = [];
		foreach ($bindings as $binding)
		{
			$ownerTypeId = is_array($binding) ? (int)($binding['ENTITY_TYPE_ID'] ?? 0) : 0;
			$ownerId = is_array($binding) ? (int)($binding['ENTITY_ID'] ?? 0) : 0;
			if (
				!EntityType::isValid($ownerTypeId)
				|| $this->closedFieldNames(EntityType::fromId($ownerTypeId), null, $readerId) === []
			)
			{
				continue;
			}

			$categoryId = $readerId === self::READER_UNKNOWN
				? null
				: $this->categoryIdOfRecord($ownerTypeId, $ownerId)
			;
			foreach (array_keys(self::CONVERSION_FIELDS) as $clientTypeId)
			{
				if ($this->isClientClosed($ownerTypeId, $categoryId, $clientTypeId, $readerId))
				{
					$closers[$clientTypeId][$ownerTypeId . '|' . $ownerId] = true;
				}
			}
		}

		if ($closers === [])
		{
			return $bindings;
		}

		$named = self::keysOf($namedRecords);
		$dropped = [];
		foreach ($bindings as $binding)
		{
			$typeId = is_array($binding) ? (int)($binding['ENTITY_TYPE_ID'] ?? 0) : 0;
			$key = $typeId . '|' . (is_array($binding) ? (int)($binding['ENTITY_ID'] ?? 0) : 0);
			$closedBy = array_diff_key($closers[$typeId] ?? [], [$key => true]);
			if ($closedBy === [])
			{
				continue;
			}

			$dropped += isset($named[$key]) ? array_diff_key($closedBy, $named) : [$key => true];
		}

		return array_values(array_filter(
			$bindings,
			static fn ($binding): bool => !is_array($binding) || !isset(
				$dropped[(int)($binding['ENTITY_TYPE_ID'] ?? 0) . '|' . (int)($binding['ENTITY_ID'] ?? 0)],
			),
		));
	}

	/**
	 * @param array<int|string, mixed> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @return array<string, true> "the entity type|the identifier" of every record
	 */
	private static function keysOf(array $records): array
	{
		$keys = [];
		foreach ($records as $record)
		{
			if (is_array($record))
			{
				$keys[(int)($record['ENTITY_TYPE_ID'] ?? 0) . '|' . (int)($record['ENTITY_ID'] ?? 0)] = true;
			}
		}

		return $keys;
	}

	/**
	 * {@see self::withoutClosedValuesOfActivity()} for an activity shown outside a card - its own window: the
	 * form goes when it is closed to the reader in any record the activity is bound to.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID` of the bindings of the activity
	 * @return array<string, mixed>
	 */
	public function withoutClosedValuesOfBoundActivity(array $activity, array $bindings, int $readerId): array
	{
		$records = [];
		foreach ([$activity, ...$bindings] as $binding)
		{
			$records[] = [
				'ENTITY_TYPE_ID' => (int)($binding['OWNER_TYPE_ID'] ?? 0),
				'ENTITY_ID' => (int)($binding['OWNER_ID'] ?? 0),
			];
		}

		foreach ($this->ownersOf([], $records, $readerId) as [$ownerTypeId, $ownerCategoryId])
		{
			$activity = $this->withoutClosedValuesOfActivity($activity, $ownerTypeId, $ownerCategoryId, $readerId);
		}

		return $this->withoutClosedValuesOfCommunications($activity, $readerId);
	}

	/**
	 * The records an entry is cut by where no card owns the page. An entry about a record of the CRM is owned
	 * by that record (decision 59); an entry about anything else (an activity) - by every record it is bound
	 * to, and a value closed in any of them goes. A record nothing is closed in for the reader owns nothing,
	 * so its pipeline is read only when there is something to cut by it; a reader not known is cut by the
	 * union over the pipelines.
	 *
	 * @param array<string, mixed> $entry
	 * @param list<array<string, mixed>>|\Closure(): list<array<string, mixed>> $bindings
	 * @return list<array{0: int, 1: int|null}> the entity type and the pipeline of every owner
	 */
	private function ownersOf(array $entry, array|\Closure $bindings, int $readerId): array
	{
		$associatedTypeId = (int)($entry['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0);
		$recordTypeId = self::recordTypeIdOf($associatedTypeId);
		if (EntityType::isValid($recordTypeId))
		{
			// A template is no record with a pipeline to read: it is cut by the union over the pipelines.
			$records = [[
				'ENTITY_TYPE_ID' => $recordTypeId,
				'ENTITY_ID' => $recordTypeId === $associatedTypeId ? (int)($entry['ASSOCIATED_ENTITY_ID'] ?? 0) : 0,
			]];
		}
		elseif (!(new SystemFieldFeature())->isAvailabilityEnabled())
		{
			return [];
		}
		elseif ($bindings instanceof \Closure)
		{
			// The bindings are read only when a record of some entity type may own anything at all.
			$records = $this->entityTypeIdsWithAnySetting() === [] ? [] : $bindings();
		}
		else
		{
			$records = $bindings;
		}

		$owners = [];
		foreach ($records as $record)
		{
			$entityTypeId = is_array($record) ? (int)($record['ENTITY_TYPE_ID'] ?? 0) : 0;
			$entityId = is_array($record) ? (int)($record['ENTITY_ID'] ?? 0) : 0;
			if (
				!EntityType::isValid($entityTypeId)
				|| $this->closedFieldNames(EntityType::fromId($entityTypeId), null, $readerId) === []
			)
			{
				continue;
			}

			$owners[$entityTypeId . '|' . $entityId] = [
				$entityTypeId,
				$readerId === self::READER_UNKNOWN ? null : $this->categoryIdOfRecord($entityTypeId, $entityId),
			];
		}

		return array_values($owners);
	}

	/**
	 * The pipeline of a record: the one read with the records of the page ({@see self::readPipelinesOfRecords()}) or
	 * remembered, otherwise read now and remembered.
	 */
	public function categoryIdOfRecord(int $entityTypeId, int $entityId): ?int
	{
		$key = $entityTypeId . '|' . $entityId;
		if (!array_key_exists($key, $this->recordCategoryIds))
		{
			$factory = $entityId > 0 ? Container::getInstance()->getFactory($entityTypeId) : null;
			$this->recordCategoryIds[$key] = $factory?->isCategoriesSupported()
				? $factory->getItemCategoryId($entityId)
				: null
			;
		}

		return $this->recordCategoryIds[$key];
	}

	/**
	 * {@see self::isFieldClosed()} for a record known by its identifier alone - a route of REST v3 that reads one
	 * value of a record (its address, its chosen requisite). The pipeline of the record is read only for a reader
	 * {@see self::mayCloseAnythingTo()} does not release: an administrator and a portal without settings pay nothing.
	 */
	public function isFieldClosedInRecord(int $entityTypeId, int $entityId, string $fieldName, int $readerId): bool
	{
		return $this->mayCloseAnythingTo($readerId)
			&& $this->isFieldClosed(
				$entityTypeId,
				$this->categoryIdOfRecord($entityTypeId, $entityId),
				$fieldName,
				$readerId,
			)
		;
	}

	/**
	 * @param list<string> $fieldNames the names of one field in the dictionaries the history speaks
	 */
	private function isAnyFieldClosed(EntityType $entityType, ?int $categoryId, int $readerId, array $fieldNames): bool
	{
		$closedNames = $this->closedFieldNames($entityType, $categoryId, $readerId);
		foreach ($fieldNames as $fieldName)
		{
			if (isset($closedNames[$fieldName]))
			{
				if ($readerId === self::READER_UNKNOWN)
				{
					// The message of everybody loses a value some of its readers may see.
					LegacyRowConcealment::noteClosedToEverybody();
				}

				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, true>
	 */
	private function closedFieldNames(EntityType $entityType, ?int $categoryId, int $readerId): array
	{
		// An administrator and a switched off portal are asked about no setting at all.
		if (!$this->mayCloseAnythingTo($readerId))
		{
			return [];
		}

		$key = self::memoryKey($entityType, $categoryId, $readerId);
		if (!isset($this->closedFieldNames[$key]))
		{
			$categoryIds = $categoryId === null ? null : [$categoryId];
			$names = [];
			foreach ([NameDictionary::Legacy, NameDictionary::Canonical] as $dictionary)
			{
				$closed = $this->surfaceGuard->unavailableNames($entityType, $categoryIds, $readerId, $dictionary);
				foreach ($closed as $name)
				{
					$names[$name] = true;
				}
			}

			$this->closedFieldNames[$key] = $names;
		}

		return $this->closedFieldNames[$key];
	}

	/**
	 * The captions of the changes of the multifields of the types closed to the reader: every kind of the
	 * value of such a type, under every phrase of a change, in every language of the portal - the caption is
	 * written in the language of the author of the change, not of the reader, and a language switched off
	 * since keeps naming the rows written in it.
	 *
	 * @return array<string, true>
	 */
	private function closedMultifieldCaptions(EntityType $entityType, ?int $categoryId, int $readerId): array
	{
		$key = self::memoryKey($entityType, $categoryId, $readerId);
		if (isset($this->closedMultifieldCaptions[$key]))
		{
			return $this->closedMultifieldCaptions[$key];
		}

		$typeIds = $this->multifields->unavailableTypeIds(
			$entityType,
			$categoryId === null ? null : [$categoryId],
			$readerId,
		);

		$captions = [];
		if ($typeIds !== [])
		{
			Loc::loadMessages((string)(new \ReflectionClass(\CCrmFieldMulti::class))->getFileName());
			$valueTypes = \CCrmFieldMulti::GetEntityTypes();
			foreach ($typeIds as $typeId)
			{
				$kinds = array_keys($valueTypes[$typeId] ?? []);
				if ($typeId === Im::ID)
				{
					// A messenger offered no more leaves the list as soon as no record uses it, and the rows
					// written about it stay in the history.
					$kinds = array_unique([...$kinds, ...Im::DEPRECATED_MESSENGERS]);
				}

				foreach ($kinds as $valueType)
				{
					$fieldCaption = \CCrmFieldMulti::GetEntityNameByComplex($typeId . '_' . $valueType);
					if (is_string($fieldCaption) && $fieldCaption !== '')
					{
						$captions += self::captionsOfChanges(
							static fn (string $code): string => (string)Loc::getMessage($code),
							$fieldCaption,
						);
					}

					foreach ($this->multifieldPhrasesByLanguage() as $phrases)
					{
						foreach (self::valueTypeCaptions($phrases, $typeId . '_' . $valueType) as $caption)
						{
							$captions += self::captionsOfChanges(
								static fn (string $code): string => (string)($phrases[$code] ?? ''),
								$caption,
							);
						}
					}
				}
			}
		}

		return $this->closedMultifieldCaptions[$key] = $captions;
	}

	/**
	 * @param \Closure(string): string $phrase the text of a phrase by its code
	 * @return array<string, true>
	 */
	private static function captionsOfChanges(\Closure $phrase, string $fieldCaption): array
	{
		$captions = [];
		foreach (self::MULTIFIELD_CAPTION_CODES as $code)
		{
			$caption = strtr($phrase($code), [self::CAPTION_FIELD_PLACEHOLDER => $fieldCaption]);
			if ($caption !== '')
			{
				$captions[$caption] = true;
			}
		}

		return $captions;
	}

	/**
	 * The full captions of a kind of the value among the phrases of a language. The code of the full caption
	 * is the complex name itself, or the complex name with a version suffix ("_MSGVER_1", "1") the product
	 * renames a phrase with; a short caption and an abbreviation carry their own suffixes and are not taken.
	 *
	 * @param array<string, string> $phrases
	 * @return list<string>
	 */
	private static function valueTypeCaptions(array $phrases, string $complexName): array
	{
		$pattern = '/^CRM_FM_ENTITY_' . preg_quote($complexName, '/') . '(\d*|_MSGVER_\d+)$/';
		$captions = [];
		foreach ($phrases as $code => $text)
		{
			if (is_string($text) && $text !== '' && preg_match($pattern, (string)$code))
			{
				$captions[] = $text;
			}
		}

		return $captions;
	}

	/**
	 * The phrases of {@see \CCrmFieldMulti} in the current language and in every language of the portal,
	 * the switched off ones included.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function multifieldPhrasesByLanguage(): array
	{
		if ($this->multifieldPhrases !== null)
		{
			return $this->multifieldPhrases;
		}

		$languageIds = array_column(
			LanguageTable::query()->setSelect(['LID'])->setCacheTtl(3600)->fetchAll(),
			'LID',
		);
		$file = (string)(new \ReflectionClass(\CCrmFieldMulti::class))->getFileName();
		$this->multifieldPhrases = [];
		foreach (array_unique([Loc::getCurrentLang(), ...$languageIds]) as $languageId)
		{
			$this->multifieldPhrases[$languageId] = (array)Loc::loadLanguageFile($file, (string)$languageId);
		}

		return $this->multifieldPhrases;
	}

	private static function memoryKey(EntityType $entityType, ?int $categoryId, int $readerId): string
	{
		return $entityType->getId() . '|' . ($categoryId ?? 'null') . '|' . $readerId;
	}
}
