<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Read;

use Bitrix\Crm\Activity\Provider\Call;
use Bitrix\Crm\Activity\Provider\CallTracker;
use Bitrix\Crm\Activity\Provider\Email;
use Bitrix\Crm\Activity\Provider\OpenLine;
use Bitrix\Crm\Activity\Provider\WebForm;
use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Model\Activity\ActivityCommunicationTable;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;

/**
 * An activity read past the timeline: a list of activities, a window, a REST answer. A client of a record, the
 * content of a letter or a call and a type of an address may be closed to the reader, and the activity names
 * them. The CRM form an activity came from is never closed: no card shows it, so it has no setting (the decision
 * of 20.10.2026). The cut itself is the one of {@see LegacyHistoryGuard}; here is only what a surface outside a
 * card needs around it: the rows of one page are told apart, their bindings are read
 * by one query, and a row of a legacy query keeps its raw twin behind a tilde in step.
 *
 * Nothing is read for an activity of another provider, with the switch of the availability off and for a reader
 * the settings never hide anything from. **One instance serves one page.**
 *
 * The reader is told one way everywhere. The constructor takes the reader the guard is asked about, and zero
 * there is {@see LegacyHistoryGuard::READER_UNKNOWN} - everybody at once, the most closed reader. A surface
 * that serves the user of a hit takes {@see self::forHitReader()}: a hit without a user has no reader, and its
 * page is whole.
 *
 * @internal
 */
final class FormActivityConcealment
{
	/**
	 * The key of a selection of activities that leaves out the ones of a record whose client is closed to its
	 * reader ({@see self::withoutClosedForms()}); the query of {@see \CCrmActivity::GetList()} reads it.
	 */
	public const WITHOUT_CLOSED_CLIENTS = '__WITHOUT_CLOSED_CLIENTS';

	/**
	 * The key of a selection of activities that leaves out the letters and the calls closed to its reader
	 * ({@see self::withoutClosedForms()}); the query of {@see \CCrmActivity::GetList()} reads it.
	 */
	public const WITHOUT_CLOSED_CONTENT = '__WITHOUT_CLOSED_CONTENT';

	/** The columns a query narrows or sorts by that the reading empties for a closed letter or a closed call. */
	private const CONTENT_SELECTION_KEYS = ['DESCRIPTION', 'SETTINGS', 'STORAGE_ELEMENT_IDS'];

	/** What an activity of a form says about the form. */
	private const FORM_KEYS = ['SUBJECT', 'PROVIDER_TYPE_ID', 'PROVIDER_PARAMS'];

	/** The fields a condition names an activity by. */
	private const ACTIVITY_NAMING_KEYS = [
		'ID',
		'ASSOCIATED_ENTITY_ID',
		'CALENDAR_EVENT_ID',
		'PARENT_ID',
		'THREAD_ID',
		'ORIGIN_ID',
		'URN',
	];

	/** The fields a condition tells a record of an activity by - its owner, a binding: the type => the identifier. */
	private const RECORD_KEYS = ['OWNER_TYPE_ID' => 'OWNER_ID', 'BINDING_OWNER_TYPE_ID' => 'BINDING_OWNER_ID'];

	/** The operators a condition lists the values it takes by, and the ones it lists the values it refuses by. */
	private const LISTING_OPERATORS = ['', '=', '@'];
	private const EXCLUDING_OPERATORS = ['!', '!=', '!@'];

	/** What the key of a nested group of conditions begins with. */
	private const GROUP_PREFIX = '__INNER_FILTER';

	/**
	 * The field of a write the reading replaces besides the client input - the subject made of a hidden client: a write
	 * that sends it is read on ({@see self::withoutClosedInput()}). The owner and the bindings are client input.
	 */
	private const REPLACED_INPUT_KEYS = ['SUBJECT'];

	/** What the stored row of an activity is read by, when a write asks what its writer is given of it. */
	private const READ_KEYS = [
		'SUBJECT',
		'TYPE_ID',
		'PROVIDER_ID',
		'PROVIDER_TYPE_ID',
		'DIRECTION',
		'OWNER_TYPE_ID',
		'OWNER_ID',
	];

	/** The fields of a write that say what an activity is bound to and whom it speaks with. */
	private const CLIENT_INPUT_KEYS = ['OWNER_TYPE_ID', 'OWNER_ID', 'BINDINGS', 'COMMUNICATIONS'];

	/** The entity types of the records a client field of a record holds. */
	private const CLIENT_TYPE_IDS = [\CCrmOwnerType::Contact, \CCrmOwnerType::Company];

	/** The text of a letter in a row, as the surfaces that show it read and prepare it. */
	private const LETTER_TEXT_KEYS = [
		'DESCRIPTION',
		'DESCRIPTION_BBCODE',
		'DESCRIPTION_HTML',
		'DESCRIPTION_RAW',
		'SEARCH_CONTENT',
	];

	/** The parties, the addresses and the files of a letter in a row. */
	private const LETTER_LIST_KEYS = [
		'SETTINGS',
		'COMMUNICATIONS',
		'STORAGE_ELEMENT_IDS',
		'FILES',
		'WEBDAV_ELEMENTS',
		'DISK_FILES',
	];

	/**
	 * The parties and the files (the record of the talk) of a call in a row. Its settings stay: they tell whether
	 * the call was missed and how its description is kept, nothing of what was said.
	 */
	private const CALL_LIST_KEYS = [
		'COMMUNICATIONS',
		'STORAGE_ELEMENT_IDS',
		'FILES',
		'WEBDAV_ELEMENTS',
		'DISK_FILES',
	];

	/** The digits a subject of a form carries a number by. */
	private const NUMBER_DIGITS_TOLD_BY = 7;

	private const RAW_PREFIX = '~';

	/** The characters an operator in front of the name of a field is spelled with in a legacy filter. */
	private const OPERATOR_CHARACTERS = '!=<>@%?*+';

	private ?LegacyHistoryGuard $guard = null;
	private ?bool $mayClose = null;
	private ?bool $isClientClosedSomewhere = null;
	private ?bool $isAddressClosedSomewhere = null;
	private bool $hasReader = true;

	/** @var list<int>|null */
	private ?array $ruledEntityTypeIds = null;

	/** @var array<int, list<array{OWNER_TYPE_ID: int, OWNER_ID: int}>> the bindings of an activity */
	private array $bindingsMemory = [];

	/** @var array<string, bool> "the entity type|the identifier" => whether the reader may read the record */
	private array $readableRecords = [];

	/** @var array<int, array{TYPE_ID: mixed, PROVIDER_ID: mixed}> the kind of an activity its caller told */
	private array $kindsMemory = [];

	/**
	 * @param int $readerId the one the page is read by; {@see LegacyHistoryGuard::READER_UNKNOWN} for a message
	 * built once for everybody, the most closed reader. The user of a hit is given by {@see self::forHitReader()}.
	 */
	public function __construct(
		private readonly int $readerId,
	)
	{
	}

	/**
	 * The page of the user a hit is served to. A hit without a user (an agent, a console) has no reader, and
	 * nothing is closed to nobody - the rule of a heading
	 * ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment::isClosedInHeading()}): what such
	 * a hit reads is stored or sent, and a part cut out of it would be lost to everyone.
	 */
	public static function forHitReader(int $userId): self
	{
		$concealment = new self(max($userId, 0));
		$concealment->hasReader = $userId > 0;

		return $concealment;
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	public static function isOfForm(array $activity): bool
	{
		$providerId = $activity['PROVIDER_ID'] ?? $activity[self::RAW_PREFIX . 'PROVIDER_ID'] ?? null;

		return $providerId === WebForm::PROVIDER_ID;
	}

	/**
	 * An activity shown anywhere - in a card, in a list of one record, in a list of many: the form goes when it
	 * is closed to the reader in any record the activity is bound to, and so does a subject the product made
	 * of a client hidden from him ({@see self::ofActivities()}).
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>>|null $bindings `OWNER_TYPE_ID` and `OWNER_ID`; null - read here
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<string, mixed>
	 */
	public function ofActivity(array $activity, ?array $bindings = null, array $namedRecords = []): array
	{
		if (!$this->mayClose())
		{
			return $activity;
		}

		$activityId = self::idOf($activity);
		if (self::isOfForm($activity))
		{
			if ($bindings === null)
			{
				$this->readBindingsOf([$activityId], [self::ownerOf($activity)]);
				$bindings = $this->bindingsMemory[$activityId] ?? [];
			}
			else
			{
				$this->rememberBindings($activityId, $bindings);
				$this->guard()->readPipelinesOfRecords(
					self::recordsOf([self::ownerOf($activity), ...$bindings]),
					$this->readerId,
				);
			}

			$activity = $this->cutByBindings($activity, $bindings);
			// The subject of a form may be made of its client as well: a callback carries his number.
			if (
				$activityId > 0
				&& self::isCallbackOfForm($activity)
				&& isset($this->closedClientTypeIdsOfActivities([$activityId])[$activityId])
			)
			{
				$activity = $this->withoutSubjectsOfClients([$activity], [$activityId], $namedRecords)[0];
			}

			return $this->withoutOwnerOfClient($activity, $bindings, $namedRecords);
		}

		$mayNameClient = self::mayNameClient($activity);
		$isClientClosed = $this->isClientClosedSomewhere();
		$mayCarryClient = self::isOfClosableContent($activity) || self::hasClientsInSettings($activity);
		if (
			$activityId <= 0
			|| (!$mayNameClient && (!$isClientClosed || (!self::isOwnedByClient($activity) && !$mayCarryClient)))
		)
		{
			return $activity;
		}

		if ($bindings !== null && $isClientClosed)
		{
			$this->rememberBindings($activityId, $bindings);
		}

		if ($mayNameClient)
		{
			$activity = $this->withoutSubjectsOfClients([$activity], [$activityId], $namedRecords)[0];
		}

		if ($mayCarryClient && $isClientClosed)
		{
			$activity = $this->withoutClientsCarried([$activity], [$activityId])[0];
		}

		return $this->withoutOwnerOfClient($activity, null, $namedRecords);
	}

	/**
	 * The subject of a stored activity as the reader is told it where he reads no row - in a notification
	 * addressed to him: the cut of {@see self::ofActivity()} over the stored row. Nothing is read for a reader
	 * nothing may be closed to, nor when the caller already holds the stored row.
	 *
	 * @param array<string, mixed> $storedRow the stored row of the activity the caller holds; read here when it
	 *        lacks a field the cut needs
	 */
	public function subjectOf(int $activityId, string $subject, array $storedRow = []): string
	{
		if ($activityId <= 0 || $subject === '' || !$this->mayClose())
		{
			return $subject;
		}

		$stored = array_intersect_key($storedRow, array_flip(self::READ_KEYS));
		if (count($stored) !== count(self::READ_KEYS))
		{
			$stored = ActivityTable::query()
				->setSelect(self::READ_KEYS)
				->where('ID', $activityId)
				->fetch()
			;
		}
		if (!is_array($stored))
		{
			return $subject;
		}

		return (string)$this->ofActivity(['ID' => $activityId, 'SUBJECT' => $subject] + $stored)['SUBJECT'];
	}

	/**
	 * The row under the owner its reader is given. The owner of an activity is one more record it is bound to:
	 * a contact or a company that owns an activity bound to a record whose client field is closed to the reader
	 * is the value of that field, the way a binding to it is ({@see self::bindingsOfActivity()}). The row then
	 * names the record the activity is left bound to for him - the first one he may read, one that is no client
	 * before a client - and no record when none is left. A client the reader named himself stays.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>>|null $bindings `OWNER_TYPE_ID` and `OWNER_ID`; null - read here
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<string, mixed>
	 */
	public function withoutOwnerOfClient(array $activity, ?array $bindings = null, array $namedRecords = []): array
	{
		$activityId = self::idOf($activity);
		if (
			$activityId <= 0
			|| !self::isOwnedByClient($activity)
			|| !$this->mayClose()
			|| !$this->isClientClosedSomewhere()
		)
		{
			return $activity;
		}

		if ($bindings !== null)
		{
			$this->rememberBindings($activityId, $bindings);
		}
		$this->readBindingsOf([$activityId], [self::ownerOf($activity)]);

		return $this->withoutOwnersOfClients([$activity], [$activityId], $namedRecords)[0];
	}

	/**
	 * The rows of one page, the keys kept. An activity of a form loses what names the form; an activity of any
	 * other kind loses a subject the product made of its client - the number of a call, the name of a chat of
	 * an open line - when that client is hidden from the reader ({@see self::communicationsOfActivities()}),
	 * and stays under the name of its kind.
	 *
	 * The bindings of the page are read by one query, the pipelines of the bound records - by one per entity
	 * type, the communications of the activities a client is hidden in - by one more; nothing is read when the
	 * page has nothing to cut.
	 *
	 * @param array<int|string, array<string, mixed>> $activities
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<int|string, array<string, mixed>>
	 */
	public function ofActivities(array $activities, array $namedRecords = []): array
	{
		$formIds = [];
		$otherIds = [];
		$ownedIds = [];
		$carryingIds = [];
		foreach ($activities as $key => $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}

			$activityId = self::idOf($activity);
			if (self::isOfForm($activity))
			{
				$formIds[$key] = $activityId;
			}
			elseif ($activityId > 0 && self::mayNameClient($activity))
			{
				$otherIds[$key] = $activityId;
			}

			if ($activityId > 0 && self::isOwnedByClient($activity))
			{
				$ownedIds[$key] = $activityId;
			}

			if ($activityId > 0 && (self::isOfClosableContent($activity) || self::hasClientsInSettings($activity)))
			{
				$carryingIds[$key] = $activityId;
			}
		}

		if (($formIds === [] && $otherIds === [] && $ownedIds === [] && $carryingIds === []) || !$this->mayClose())
		{
			return $activities;
		}

		// A subject is cut over an address closed in its holder as well: the client itself may be open.
		$isClientClosed = ($otherIds !== [] || $ownedIds !== [] || $carryingIds !== [] || $formIds !== [])
			&& $this->isClientClosedSomewhere()
		;
		if (!$isClientClosed)
		{
			$ownedIds = [];
			$carryingIds = [];
		}

		$rowOwners = [];
		foreach ($formIds + $ownedIds as $key => $activityId)
		{
			$rowOwners[] = self::ownerOf($activities[$key]);
		}
		$this->readBindingsOf(
			[
				...array_values($formIds),
				...($isClientClosed ? array_values($otherIds) : []),
				...array_values($ownedIds),
				...array_values($carryingIds),
			],
			$rowOwners,
		);

		$formNamingIds = [];
		foreach ($formIds as $key => $activityId)
		{
			$activities[$key] = $this->cutByBindings($activities[$key], $this->bindingsMemory[$activityId] ?? []);
			// The subject of a form may be made of its client as well: a callback carries his number.
			if ($isClientClosed && $activityId > 0 && self::isCallbackOfForm($activities[$key]))
			{
				$formNamingIds[$key] = $activityId;
			}
		}

		// Only a form whose client is closed is asked about its parties: a form is read on every page of the feed.
		$formNamingIds = array_intersect(
			$formNamingIds,
			array_keys($this->closedClientTypeIdsOfActivities($formNamingIds)),
		);
		if ($otherIds !== [] || $formNamingIds !== [])
		{
			$activities = $this->withoutSubjectsOfClients($activities, $otherIds + $formNamingIds, $namedRecords);
		}

		if ($carryingIds !== [])
		{
			$activities = $this->withoutClientsCarried($activities, $carryingIds);
		}

		return $ownedIds === []
			? $activities
			: $this->withoutOwnersOfClients($activities, $ownedIds, $namedRecords)
		;
	}

	/**
	 * The bindings of an activity a surface has read already (`OWNER_TYPE_ID` and `OWNER_ID` of each, every
	 * binding of the activity): they are not read anew here.
	 *
	 * @param list<array<string, mixed>> $bindings
	 */
	public function rememberBindings(int $activityId, array $bindings): void
	{
		if ($activityId <= 0 || isset($this->bindingsMemory[$activityId]) || !$this->mayClose())
		{
			return;
		}

		$this->bindingsMemory[$activityId] = [];
		foreach ($bindings as $binding)
		{
			$this->bindingsMemory[$activityId][] = [
				'OWNER_TYPE_ID' => (int)($binding['OWNER_TYPE_ID'] ?? 0),
				'OWNER_ID' => (int)($binding['OWNER_ID'] ?? 0),
			];
		}
		$this->guard()->readPipelinesOfRecords(
			self::recordsOf($this->bindingsMemory[$activityId]),
			$this->readerId,
		);
	}

	/**
	 * {@see self::rememberBindings()} for the activities of a page, with the records that hold its addresses: the
	 * pipelines are read at once - by one query per entity type something is closed in - and only of the records
	 * a cut asks about. The records an activity is bound to are asked about when a client is closed somewhere,
	 * the holders of the addresses - when a type of an address is.
	 *
	 * @param array<int, list<array<string, mixed>>> $bindingsByActivity every binding of each activity
	 * @param list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> $holders the records that hold the addresses
	 */
	public function rememberBindingsOfPage(array $bindingsByActivity, array $holders = []): void
	{
		if (!$this->mayClose())
		{
			return;
		}

		$bound = [];
		foreach ($bindingsByActivity as $activityId => $bindings)
		{
			$activityId = (int)$activityId;
			if ($activityId <= 0 || isset($this->bindingsMemory[$activityId]))
			{
				continue;
			}

			$this->bindingsMemory[$activityId] = [];
			foreach ($bindings as $binding)
			{
				$this->bindingsMemory[$activityId][] = [
					'OWNER_TYPE_ID' => (int)($binding['OWNER_TYPE_ID'] ?? 0),
					'OWNER_ID' => (int)($binding['OWNER_ID'] ?? 0),
				];
			}
			array_push($bound, ...self::recordsOf($this->bindingsMemory[$activityId]));
		}

		$records = [
			...($bound !== [] && $this->isClientClosedSomewhere() ? $bound : []),
			...($holders !== [] && $this->isAddressClosedSomewhere() ? $holders : []),
		];
		if ($records !== [])
		{
			$this->guard()->readPipelinesOfRecords($records, $this->readerId);
		}
	}

	/**
	 * The communications of activities read past the timeline, by the identifier of the activity: a row of
	 * {@see \CCrmActivity::GetCommunications()} or a description made of it. A contact or a company an activity
	 * speaks with is the value of the client field of the records the activity is bound to; with that field
	 * closed to the reader in any of them the communication stays and names a hidden client - without the
	 * identifier, the name and the value. A client the reader named himself stays.
	 *
	 * The bindings of the page are read by one query, the pipelines - by one per entity type.
	 *
	 * @param array<int, list<array<string, mixed>>> $communicationsByActivity
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<int, list<array<string, mixed>>>
	 */
	public function communicationsOfActivities(array $communicationsByActivity, array $namedRecords = []): array
	{
		$activityIds = [];
		foreach ($communicationsByActivity as $activityId => $communications)
		{
			foreach (is_array($communications) ? $communications : [] as $communication)
			{
				if (is_array($communication) && self::isOfClient($communication))
				{
					$activityIds[] = (int)$activityId;

					break;
				}
			}
		}

		$closedTypeIds = $this->closedClientTypeIdsOfActivities($activityIds);
		$communicationsByActivity = $this->withoutPartiesOfClosedContent($communicationsByActivity);
		$named = self::keysOf($namedRecords);
		foreach ($closedTypeIds as $activityId => $typeIds)
		{
			foreach ($communicationsByActivity[$activityId] as $key => $communication)
			{
				$typeId = is_array($communication) ? (int)($communication['ENTITY_TYPE_ID'] ?? 0) : 0;
				$clientKey = $typeId . '|' . (is_array($communication) ? (int)($communication['ENTITY_ID'] ?? 0) : 0);
				if (isset($typeIds[$typeId]) && !isset($named[$clientKey]) && self::isOfClient($communication))
				{
					$communicationsByActivity[$activityId][$key] = self::hiddenCommunication($communication);
				}
			}
		}

		return $this->withoutClosedAddressesOfPage($communicationsByActivity);
	}

	/**
	 * The communications of the letters and the calls closed to the reader ({@see self::closedContentIdsOf()}),
	 * each without the identifier, the name and the value of its party: the parties of such a letter or a call are
	 * none of his. A party of a letter is an address of the e-mail, a party of a call - a phone, so the kinds are
	 * read only of the activities that speak with one and have a client closed - a message known by its identifier
	 * is not looked for.
	 *
	 * @param array<int|string, mixed> $communicationsByActivity
	 * @return array<int|string, mixed>
	 */
	private function withoutPartiesOfClosedContent(array $communicationsByActivity): array
	{
		$activityIds = [];
		foreach ($communicationsByActivity as $activityId => $communications)
		{
			foreach (is_array($communications) ? $communications : [] as $communication)
			{
				if (is_array($communication) && self::mayBePartyOfClosableContent($communication))
				{
					$activityIds[] = (int)$activityId;

					break;
				}
			}
		}

		$closedTypeIds = $this->closedClientTypeIdsOfActivities($activityIds);
		if ($closedTypeIds === [])
		{
			return $communicationsByActivity;
		}

		foreach (array_keys($this->closedContentIdsOf(array_keys($closedTypeIds))) as $activityId)
		{
			$communicationsByActivity[$activityId] = array_map(
				static fn ($communication) => is_array($communication)
					? self::hiddenCommunication($communication)
					: $communication,
				$communicationsByActivity[$activityId],
			);
		}

		return $communicationsByActivity;
	}

	/**
	 * Whether a communication may be a party of a letter or of a call: an address of the e-mail, a phone, or one of
	 * no type told.
	 *
	 * @param array<string, mixed> $communication
	 */
	private static function mayBePartyOfClosableContent(array $communication): bool
	{
		$type = mb_strtoupper((string)($communication['TYPE'] ?? ''));

		return $type === '' || $type === \CCrmFieldMulti::EMAIL || $type === \CCrmFieldMulti::PHONE;
	}

	/**
	 * The types of the address (an e-mail, a phone, a messenger) closed to the reader in the records that hold
	 * them, each in its pipeline ({@see LegacyHistoryGuard::closedCommunicationTypesOfHolders()}).
	 *
	 * @param array<int|string, mixed> $holders `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @return array<string, array<string, true>> "the entity type|the identifier" => the closed types
	 */
	public function closedAddressTypesOfHolders(array $holders): array
	{
		return $holders !== [] && $this->mayClose()
			? $this->guard()->closedCommunicationTypesOfHolders($holders, $this->readerId)
			: []
		;
	}

	/**
	 * The communications of an activity without the values of the types closed to the reader in the records
	 * that hold them: the client stays under its name, and its address is no value the reader is given - named
	 * by him or not. Only the reading is cut ({@see self::withoutClosedInput()} keeps the stored value).
	 *
	 * @param array<int|string, mixed> $communications `ENTITY_TYPE_ID`, `ENTITY_ID`, `TYPE` and `VALUE` of each
	 * @return array<int|string, mixed>
	 */
	public function withoutClosedAddresses(array $communications): array
	{
		return $this->withoutClosedAddressesOfPage([$communications])[0];
	}

	/**
	 * @param array<int|string, mixed> $communicationsByActivity
	 * @return array<int|string, mixed>
	 */
	private function withoutClosedAddressesOfPage(array $communicationsByActivity): array
	{
		$holders = [];
		foreach ($communicationsByActivity as $communications)
		{
			foreach (is_array($communications) ? $communications : [] as $communication)
			{
				if (is_array($communication) && (int)($communication['ENTITY_ID'] ?? 0) > 0)
				{
					$holders[] = $communication;
				}
			}
		}

		$closed = $this->closedAddressTypesOfHolders($holders);
		if ($closed === [])
		{
			return $communicationsByActivity;
		}

		foreach ($communicationsByActivity as $activityId => $communications)
		{
			foreach (is_array($communications) ? $communications : [] as $key => $communication)
			{
				if (is_array($communication) && self::isOfClosedAddress($communication, $closed))
				{
					$communicationsByActivity[$activityId][$key] = array_intersect_key(
						['VALUE' => '', 'FORMATTED_VALUE' => ''],
						$communication,
					) + $communication;
				}
			}
		}

		return $communicationsByActivity;
	}

	/**
	 * @param array<string, mixed> $communication
	 * @param array<string, array<string, true>> $closed {@see self::closedAddressTypesOfHolders()}
	 */
	private static function isOfClosedAddress(array $communication, array $closed): bool
	{
		$holder = (int)($communication['ENTITY_TYPE_ID'] ?? 0) . '|' . (int)($communication['ENTITY_ID'] ?? 0);

		return isset($closed[$holder][mb_strtoupper((string)($communication['TYPE'] ?? ''))]);
	}

	/**
	 * {@see self::communicationsOfActivities()} for one activity.
	 *
	 * @param list<array<string, mixed>> $communications
	 * @param list<array<string, mixed>> $namedRecords
	 * @return list<array<string, mixed>>
	 */
	public function communicationsOfActivity(int $activityId, array $communications, array $namedRecords = []): array
	{
		return $this->communicationsOfActivities([$activityId => $communications], $namedRecords)[$activityId];
	}

	/**
	 * The types of the clients (a contact, a company) closed to the reader in an activity: the client field that
	 * holds such a client is closed in some record the activity is bound to. Only the activities something is
	 * closed in are among the keys; empty for a reader nothing is hidden from.
	 *
	 * @param int[] $activityIds
	 * @return array<int, array<int, true>> the activity => the entity types of the closed clients
	 */
	public function closedClientTypeIdsOfActivities(array $activityIds): array
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds))));
		if ($activityIds === [] || !$this->mayClose() || !$this->isClientClosedSomewhere())
		{
			return [];
		}

		$this->readBindingsOf($activityIds);

		$result = [];
		foreach ($activityIds as $activityId)
		{
			$records = self::recordsOf($this->bindingsMemory[$activityId] ?? []);
			foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
			{
				if ($this->guard()->isClientClosedInSomeRecord($records, $clientTypeId, 0, $this->readerId))
				{
					$result[$activityId][$clientTypeId] = true;
				}
			}
		}

		return $result;
	}

	/**
	 * The letters among the activities that are closed to the reader: an activity of the e-mail (its type or its
	 * provider) bound to a record whose client - a contact or a company - is closed to him
	 * ({@see self::closedClientTypeIdsOfActivities()}). Such a letter keeps its kind, its date and its direction;
	 * its subject, its text, its parties, its addresses and its files are none of the reader's. A client the reader
	 * sees with only its e-mail hidden leaves the letter open.
	 *
	 * The kinds of the activities are read by one query, their bindings - by one more; nothing is read for a reader
	 * nothing is hidden from or with no client closed anywhere.
	 *
	 * @param int[] $activityIds
	 * @return array<int, true> the identifiers of the closed letters
	 */
	public function closedLetterIdsOf(array $activityIds): array
	{
		return $this->closedIdsOf($activityIds, self::isLetter(...));
	}

	/**
	 * {@see self::closedLetterIdsOf()} for the rows a surface has read already: nothing but their bindings is read.
	 *
	 * @param array<int|string, array<string, mixed>> $activities `ID`, `TYPE_ID` and `PROVIDER_ID` of each
	 * @return array<int, true>
	 */
	public function closedLetterIdsAmong(array $activities): array
	{
		return $this->closedIdsAmong($activities, self::isLetter(...));
	}

	/**
	 * The letters and the calls among the activities that are closed to the reader: the content of each is closed
	 * the way the one of a letter is ({@see self::closedLetterIdsOf()}). A call keeps its kind, its dates, its
	 * direction and its duration; its subject, its description, its parties and its record are none of the
	 * reader's. A client the reader sees with only its phone hidden leaves the call open.
	 *
	 * @param int[] $activityIds
	 * @return array<int, true> the identifiers of the closed letters and calls
	 */
	public function closedContentIdsOf(array $activityIds): array
	{
		return $this->closedIdsOf($activityIds, self::isOfClosableContent(...));
	}

	/**
	 * {@see self::closedContentIdsOf()} for the rows a surface has read already: nothing but their bindings is read.
	 *
	 * @param array<int|string, array<string, mixed>> $activities `ID`, `TYPE_ID` and `PROVIDER_ID` of each
	 * @return array<int, true>
	 */
	public function closedContentIdsAmong(array $activities): array
	{
		return $this->closedIdsAmong($activities, self::isOfClosableContent(...));
	}

	/**
	 * Tells the kinds of activities the caller knows - by the rows it has read or by its own provider: the letters
	 * and the calls among them are told by {@see self::closedContentIdsOf()} without reading the kinds anew.
	 *
	 * @param array<int|string, array<string, mixed>> $activities `ID`, `TYPE_ID` and `PROVIDER_ID` of each
	 */
	public function rememberKindsOf(array $activities): self
	{
		foreach ($activities as $activity)
		{
			if (is_array($activity) && self::idOf($activity) > 0)
			{
				$this->kindsMemory[self::idOf($activity)] = [
					'TYPE_ID' => $activity['TYPE_ID'] ?? null,
					'PROVIDER_ID' => $activity['PROVIDER_ID'] ?? null,
				];
			}
		}

		return $this;
	}

	/**
	 * @param int[] $activityIds
	 * @param \Closure(array<string, mixed>): bool $isOfKind
	 * @return array<int, true>
	 */
	private function closedIdsOf(array $activityIds, \Closure $isOfKind): array
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds))));
		if ($activityIds === [] || !$this->mayClose() || !$this->isClientClosedSomewhere())
		{
			return [];
		}

		$known = [];
		$unknownIds = [];
		foreach ($activityIds as $activityId)
		{
			if (isset($this->kindsMemory[$activityId]))
			{
				$known[] = ['ID' => $activityId] + $this->kindsMemory[$activityId];
			}
			else
			{
				$unknownIds[] = $activityId;
			}
		}
		$read = $unknownIds === []
			? []
			: ActivityTable::query()
				->setSelect(['ID', 'TYPE_ID', 'PROVIDER_ID'])
				->whereIn('ID', $unknownIds)
				->fetchAll()
		;

		return $this->closedIdsAmong([...$known, ...$read], $isOfKind);
	}

	/**
	 * @param array<int|string, array<string, mixed>> $activities
	 * @param \Closure(array<string, mixed>): bool $isOfKind
	 * @return array<int, true>
	 */
	private function closedIdsAmong(array $activities, \Closure $isOfKind): array
	{
		$ids = [];
		foreach ($activities as $activity)
		{
			if (is_array($activity) && self::idOf($activity) > 0 && $isOfKind($activity))
			{
				$ids[] = self::idOf($activity);
			}
		}

		if ($ids === [] || !$this->mayClose() || !$this->isClientClosedSomewhere())
		{
			return [];
		}

		return array_fill_keys(array_keys($this->closedClientTypeIdsOfActivities($ids)), true);
	}

	/**
	 * Whether an activity is a letter: of the type or of the provider of the e-mail.
	 *
	 * @param array<string, mixed> $activity
	 */
	public static function isLetter(array $activity): bool
	{
		$providerId = $activity[self::RAW_PREFIX . 'PROVIDER_ID'] ?? $activity['PROVIDER_ID'] ?? null;
		$typeId = (int)($activity[self::RAW_PREFIX . 'TYPE_ID'] ?? $activity['TYPE_ID'] ?? 0);

		return $typeId === \CCrmActivityType::Email || $providerId === Email::getId();
	}

	/**
	 * Whether an activity is a call: of the type of a call, of the provider of the telephony (a call made by hand,
	 * a callback, a call of the REST among them) or of the call tracker. A list of calls to make and a meeting are
	 * no calls.
	 *
	 * @param array<string, mixed> $activity
	 */
	public static function isCall(array $activity): bool
	{
		$providerId = $activity[self::RAW_PREFIX . 'PROVIDER_ID'] ?? $activity['PROVIDER_ID'] ?? null;
		$typeId = (int)($activity[self::RAW_PREFIX . 'TYPE_ID'] ?? $activity['TYPE_ID'] ?? 0);

		return $typeId === \CCrmActivityType::Call
			|| $providerId === Call::getId()
			|| $providerId === CallTracker::getId()
		;
	}

	/**
	 * Whether the content of an activity is closed with its client: a letter or a call.
	 *
	 * @param array<string, mixed> $activity
	 */
	public static function isOfClosableContent(array $activity): bool
	{
		return self::isLetter($activity) || self::isCall($activity);
	}

	/**
	 * Whether the client of an activity is closed to the reader ({@see self::closedClientTypeIdsOfActivities()}).
	 *
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 */
	public function isClientHidden(
		int $activityId,
		int $clientTypeId,
		int $clientId = 0,
		array $namedRecords = [],
	): bool
	{
		return ($clientId <= 0 || !isset(self::keysOf($namedRecords)[$clientTypeId . '|' . $clientId]))
			&& isset($this->closedClientTypeIdsOfActivities([$activityId])[$activityId][$clientTypeId])
		;
	}

	/**
	 * The bindings of an activity (`OWNER_TYPE_ID` and `OWNER_ID` of each, every binding of the activity) without
	 * the ones that tell a client closed to the reader ({@see LegacyHistoryGuard::withoutBindingsOfClosedClients()}).
	 *
	 * @param list<array<string, mixed>> $bindings
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return list<array<string, mixed>>
	 */
	public function bindingsOfActivity(array $bindings, array $namedRecords = []): array
	{
		if ($bindings === [] || !$this->mayClose() || !$this->isClientClosedSomewhere())
		{
			return $bindings;
		}

		$records = self::recordsOf($bindings);
		$this->guard()->readPipelinesOfRecords($records, $this->readerId);
		$left = self::keysOf(
			$this->guard()->withoutBindingsOfClosedClients($records, $namedRecords, $this->readerId),
		);

		return array_values(array_filter(
			$bindings,
			static fn (array $binding): bool => isset(
				$left[(int)($binding['OWNER_TYPE_ID'] ?? 0) . '|' . (int)($binding['OWNER_ID'] ?? 0)],
			),
		));
	}

	/**
	 * @param array<string, mixed> $communication
	 */
	private static function isOfClient(array $communication): bool
	{
		return (int)($communication['ENTITY_ID'] ?? 0) > 0
			&& in_array((int)($communication['ENTITY_TYPE_ID'] ?? 0), self::CLIENT_TYPE_IDS, true)
		;
	}

	/**
	 * The shape the product gives to a communication of a client the reader has no right to read
	 * ({@see \CCrmActivity::MaskCommunicationForUser()}), and nothing else of the client: the keys of the row stay.
	 *
	 * @param array<string, mixed> $communication
	 * @return array<string, mixed>
	 */
	private static function hiddenCommunication(array $communication): array
	{
		$hidden = [
			'ENTITY_ID' => 0,
			'ENTITY_TYPE_ID' => 0,
			'ENTITY_SETTINGS' => [],
			'VALUE' => '',
			'FORMATTED_VALUE' => '',
			'DESCRIPTION' => '',
			'SHOW_URL' => '',
			'SHOW_NAME' => false,
			'IMAGE_URL' => '',
		];

		return ['TITLE' => LegacyHistoryGuard::hiddenClientTitle(), 'IS_HIDDEN' => true]
			+ array_intersect_key($hidden, $communication)
			+ array_intersect_key($communication, ['ID' => true, 'TYPE' => true, 'ACTIVITY_ID' => true])
		;
	}

	/**
	 * @param list<array<string, mixed>> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 * @return array<string, true>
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
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID`
	 * @return array<string, mixed>
	 */
	private function cutByBindings(array $activity, array $bindings): array
	{
		$owner = self::ownerOf($activity);

		return $this->withoutForm(
			$activity,
			fn (array $row): array => $this->guard()->withoutClosedValuesOfBoundActivity(
				$row,
				[$owner, ...$bindings],
				$this->readerId,
			),
		);
	}

	/**
	 * @param array<string, mixed> $activity
	 * @return array{OWNER_TYPE_ID: int, OWNER_ID: int}
	 */
	private static function ownerOf(array $activity): array
	{
		return [
			'OWNER_TYPE_ID' => (int)($activity[self::RAW_PREFIX . 'OWNER_TYPE_ID'] ?? $activity['OWNER_TYPE_ID'] ?? 0),
			'OWNER_ID' => (int)($activity[self::RAW_PREFIX . 'OWNER_ID'] ?? $activity['OWNER_ID'] ?? 0),
		];
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private static function isOwnedByClient(array $activity): bool
	{
		$owner = self::ownerOf($activity);

		return $owner['OWNER_ID'] > 0 && in_array($owner['OWNER_TYPE_ID'], self::CLIENT_TYPE_IDS, true);
	}

	/**
	 * The rows whose owner is a client, each under the owner its reader is given
	 * ({@see self::withoutOwnerOfClient()}); the bindings of the rows are in the memory by now.
	 *
	 * @param array<int|string, array<string, mixed>> $activities
	 * @param array<int|string, int> $activityIds the key of a row => the identifier of its activity
	 * @param list<array<string, mixed>> $namedRecords
	 * @return array<int|string, array<string, mixed>>
	 */
	private function withoutOwnersOfClients(array $activities, array $activityIds, array $namedRecords): array
	{
		$isOfClient = static fn (array $binding): bool => in_array(
			$binding['OWNER_TYPE_ID'],
			self::CLIENT_TYPE_IDS,
			true,
		);
		$leftOfHidden = [];
		foreach ($activityIds as $key => $activityId)
		{
			$owner = self::ownerOf($activities[$key]);
			$left = $this->bindingsOfActivity(
				self::uniqueBindings([$owner, ...($this->bindingsMemory[$activityId] ?? [])]),
				$namedRecords,
			);
			if (!in_array($owner, $left, true))
			{
				// The records that are no clients first: the order the owner is looked for in.
				$leftOfHidden[$key] = [
					...array_filter($left, static fn (array $binding): bool => !$isOfClient($binding)),
					...array_filter($left, $isOfClient),
				];
			}
		}

		if ($leftOfHidden === [])
		{
			return $activities;
		}

		$readable = $this->readableRecordsAmong(array_merge(...array_values($leftOfHidden)));
		foreach ($leftOfHidden as $key => $left)
		{
			$given = ['OWNER_TYPE_ID' => 0, 'OWNER_ID' => 0];
			foreach ($left as $binding)
			{
				if ($readable === null || isset($readable[$binding['OWNER_TYPE_ID'] . '|' . $binding['OWNER_ID']]))
				{
					$given = $binding;

					break;
				}
			}

			foreach ($given as $name => $value)
			{
				foreach ([$name, self::RAW_PREFIX . $name] as $rowKey)
				{
					if (array_key_exists($rowKey, $activities[$key]))
					{
						// A row of a legacy query keeps its numbers as strings.
						$activities[$key][$rowKey] = is_string($activities[$key][$rowKey]) ? (string)$value : $value;
					}
				}
			}
		}

		return $activities;
	}

	/**
	 * The records among the bindings the reader may read: a record he may not read is no owner he is given in the
	 * place of a closed client. The rights are asked about at once, by the entity type, and only here - for the
	 * rows whose owner is closed. Null for {@see LegacyHistoryGuard::READER_UNKNOWN}: nobody's rights are there
	 * to ask about.
	 *
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $bindings
	 * @return array<string, true>|null "the entity type|the identifier" of the readable ones
	 */
	private function readableRecordsAmong(array $bindings): ?array
	{
		if ($this->readerId === LegacyHistoryGuard::READER_UNKNOWN)
		{
			return null;
		}

		$unknownIds = [];
		foreach ($bindings as $binding)
		{
			if (!isset($this->readableRecords[$binding['OWNER_TYPE_ID'] . '|' . $binding['OWNER_ID']]))
			{
				$unknownIds[$binding['OWNER_TYPE_ID']][$binding['OWNER_ID']] = $binding['OWNER_ID'];
			}
		}

		$permissions = Container::getInstance()->getUserPermissions($this->readerId)->item();
		foreach ($unknownIds as $entityTypeId => $ids)
		{
			// The attributes of the rights are kept for the types of a factory; any other type is asked one by one.
			$isKept = in_array(
				$entityTypeId,
				[\CCrmOwnerType::Lead, \CCrmOwnerType::Deal, \CCrmOwnerType::Quote, ...self::CLIENT_TYPE_IDS],
				true,
			);
			if (
				($isKept || \CCrmOwnerType::isUseDynamicTypeBasedApproach($entityTypeId))
				&& Container::getInstance()->getFactory($entityTypeId) !== null
			)
			{
				$permissions->preloadPermissionAttributes($entityTypeId, array_values($ids));
			}
			foreach ($ids as $id)
			{
				$this->readableRecords[$entityTypeId . '|' . $id] = $permissions->canRead($entityTypeId, $id);
			}
		}

		$readable = [];
		foreach ($bindings as $binding)
		{
			$key = $binding['OWNER_TYPE_ID'] . '|' . $binding['OWNER_ID'];
			if ($this->readableRecords[$key])
			{
				$readable[$key] = true;
			}
		}

		return $readable;
	}

	/**
	 * The pipelines of the records a page is cut by, read at once - by one query per entity type something is
	 * closed in - before the guard asks about each record by itself.
	 *
	 * @param list<array<string, mixed>> $owners `OWNER_TYPE_ID` and `OWNER_ID`
	 */
	private function readPipelinesOf(array $owners): void
	{
		$this->guard()->readPipelinesOfRecords(self::recordsOf($owners), $this->readerId);
	}

	/**
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID` of each
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}> the records, as the guard is asked about them
	 */
	private static function recordsOf(array $bindings): array
	{
		$records = [];
		foreach ($bindings as $binding)
		{
			$records[] = [
				'ENTITY_TYPE_ID' => (int)($binding['OWNER_TYPE_ID'] ?? 0),
				'ENTITY_ID' => (int)($binding['OWNER_ID'] ?? 0),
			];
		}

		return $records;
	}

	/**
	 * The bindings of the activities of a page not known yet, read by one query and remembered, and the
	 * pipelines of the records they name - by one query per entity type.
	 *
	 * @param int[] $activityIds
	 * @param list<array<string, mixed>> $rowOwners the owners the rows of the page name, read along
	 */
	private function readBindingsOf(array $activityIds, array $rowOwners = []): void
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds))));
		$missing = array_values(array_diff($activityIds, array_keys($this->bindingsMemory)));
		$owners = $rowOwners;
		if ($missing !== [])
		{
			$bindings = $this->bindingsOf($missing);
			foreach ($missing as $activityId)
			{
				$this->bindingsMemory[$activityId] = $bindings[$activityId] ?? [];
				array_push($owners, ...$this->bindingsMemory[$activityId]);
			}
		}

		if ($owners !== [])
		{
			// The guard remembers the pipelines by the instance: the cuts of the page go through the same one.
			$this->readPipelinesOf($owners);
		}
	}

	/**
	 * Whether the product could have made the subject of the row of its client: a row that carries a subject
	 * and is no letter, whose subject is the text of its author.
	 *
	 * @param array<string, mixed> $activity
	 */
	private static function mayNameClient(array $activity): bool
	{
		$subject = $activity[self::RAW_PREFIX . 'SUBJECT'] ?? $activity['SUBJECT'] ?? null;
		$providerId = $activity[self::RAW_PREFIX . 'PROVIDER_ID'] ?? $activity['PROVIDER_ID'] ?? null;
		$typeId = (int)($activity[self::RAW_PREFIX . 'TYPE_ID'] ?? $activity['TYPE_ID'] ?? 0);

		return is_string($subject)
			&& $subject !== ''
			&& $typeId !== \CCrmActivityType::Email
			&& $providerId !== Email::getId()
		;
	}

	/**
	 * @param array<int|string, array<string, mixed>> $activities
	 * @param array<int|string, int> $activityIds the key of a row => the identifier of its activity
	 * @param list<array<string, mixed>> $namedRecords
	 * @return array<int|string, array<string, mixed>>
	 */
	private function withoutSubjectsOfClients(array $activities, array $activityIds, array $namedRecords): array
	{
		$closedTypeIds = $this->closedClientTypeIdsOfActivities(array_values($activityIds));
		// An address of a type closed in its holder is told by the subject as well, and that is asked about every
		// row, whether a client is closed in it or not - but only of a reader some type of an address is closed to.
		$isAddressClosed = $this->isAddressClosedSomewhere();
		if ($closedTypeIds === [] && !$isAddressClosed)
		{
			return $activities;
		}

		$clients = self::clientsOf($isAddressClosed ? array_values($activityIds) : array_keys($closedTypeIds));
		$closedAddresses = $clients === [] || !$isAddressClosed
			? []
			: $this->closedAddressTypesOfHolders(array_merge(...$clients))
		;
		if ($closedTypeIds === [] && $closedAddresses === [])
		{
			return $activities;
		}

		$named = self::keysOf($namedRecords);
		foreach ($activityIds as $key => $activityId)
		{
			$hidden = [];
			$hiddenAddresses = [];
			foreach ($clients[$activityId] ?? [] as $client)
			{
				$clientKey = $client['ENTITY_TYPE_ID'] . '|' . $client['ENTITY_ID'];
				if (isset($closedTypeIds[$activityId][$client['ENTITY_TYPE_ID']]) && !isset($named[$clientKey]))
				{
					$hidden[] = $client;
				}
				elseif (self::isOfClosedAddress($client, $closedAddresses))
				{
					$hiddenAddresses[] = $client;
				}
			}

			if ($hidden !== [] && self::isCallbackOfForm($activities[$key]))
			{
				$activities[$key] = self::withSubjectOfKind($activities[$key]);
			}
			elseif ($hidden !== [])
			{
				$activities[$key] = self::withoutSubjectAbout($activities[$key], $hidden, false);
			}

			if ($hiddenAddresses !== [])
			{
				$activities[$key] = self::withoutSubjectAbout($activities[$key], $hiddenAddresses, true);
			}
		}

		return $activities;
	}

	/**
	 * The clients the activities speak with, by one query: the name the product keeps next to a communication
	 * and its value - what a subject made of the client is told by.
	 *
	 * @param int[] $activityIds
	 * @return array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int, TITLE: string, VALUE: string}>>
	 */
	private static function clientsOf(array $activityIds): array
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds))));
		if ($activityIds === [])
		{
			return [];
		}

		$rows = ActivityCommunicationTable::query()
			->setSelect(['ACTIVITY_ID', 'ENTITY_TYPE_ID', 'ENTITY_ID', 'TYPE', 'VALUE', 'ENTITY_SETTINGS'])
			->whereIn('ACTIVITY_ID', $activityIds)
			->whereIn('ENTITY_TYPE_ID', [\CCrmOwnerType::Lead, ...self::CLIENT_TYPE_IDS])
			->where('ENTITY_ID', '>', 0)
			->fetchAll()
		;

		$clients = [];
		foreach ($rows as $row)
		{
			$settings = is_string($row['ENTITY_SETTINGS']) && $row['ENTITY_SETTINGS'] !== ''
				? unserialize($row['ENTITY_SETTINGS'], ['allowed_classes' => false])
				: []
			;
			$settings = is_array($settings) ? $settings : [];
			$name = [];
			foreach (['NAME', 'SECOND_NAME', 'LAST_NAME', 'COMPANY_TITLE'] as $part)
			{
				$name[] = is_scalar($settings[$part] ?? null) ? (string)$settings[$part] : '';
			}

			$clients[(int)$row['ACTIVITY_ID']][] = [
				'ENTITY_TYPE_ID' => (int)$row['ENTITY_TYPE_ID'],
				'ENTITY_ID' => (int)$row['ENTITY_ID'],
				'TITLE' => trim(implode(' ', array_filter($name, static fn (string $part): bool => $part !== ''))),
				'TYPE' => (string)$row['TYPE'],
				'VALUE' => (string)$row['VALUE'],
			];
		}

		return $clients;
	}

	/**
	 * The row and its raw twin under the subject the guard leaves of a subject made of a hidden client, or of
	 * a subject that carries an address hidden in a client the reader sees.
	 *
	 * @param array<string, mixed> $activity
	 * @param list<array<string, mixed>> $hiddenClients
	 * @return array<string, mixed>
	 */
	private static function withoutSubjectAbout(array $activity, array $hiddenClients, bool $isByAddress): array
	{
		$raw = [];
		foreach (['SUBJECT', 'TYPE_ID', 'PROVIDER_ID', 'PROVIDER_TYPE_ID', 'DIRECTION'] as $key)
		{
			$raw[$key] = $activity[self::RAW_PREFIX . $key] ?? $activity[$key] ?? null;
		}

		$subject = $isByAddress
			? LegacyHistoryGuard::withoutSubjectAboutAddresses($raw, $hiddenClients)['SUBJECT']
			: LegacyHistoryGuard::withoutSubjectAboutClients($raw, $hiddenClients)['SUBJECT']
		;
		if ($subject === $raw['SUBJECT'])
		{
			return $activity;
		}

		if (!array_key_exists(self::RAW_PREFIX . 'SUBJECT', $activity))
		{
			$activity['SUBJECT'] = $subject;

			return $activity;
		}

		$activity[self::RAW_PREFIX . 'SUBJECT'] = $subject;
		if (array_key_exists('SUBJECT', $activity))
		{
			$activity['SUBJECT'] = htmlspecialcharsbx((string)$subject);
		}

		return $activity;
	}

	/**
	 * Whether the row is an activity of a form whose subject carries a number: the product writes the number
	 * a callback was ordered from into the subject, and the number is the one of the client.
	 *
	 * @param array<string, mixed> $activity
	 */
	private static function isCallbackOfForm(array $activity): bool
	{
		$subject = (string)($activity[self::RAW_PREFIX . 'SUBJECT'] ?? $activity['SUBJECT'] ?? '');

		return self::isOfForm($activity)
			&& strlen((string)preg_replace('/\D+/', '', $subject)) >= self::NUMBER_DIGITS_TOLD_BY
		;
	}

	/**
	 * The row and its raw twin under the name of the kind of the activity instead of its subject.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	private static function withSubjectOfKind(array $activity): array
	{
		$raw = [];
		foreach (['TYPE_ID', 'PROVIDER_ID', 'PROVIDER_TYPE_ID', 'DIRECTION'] as $key)
		{
			$raw[$key] = $activity[self::RAW_PREFIX . $key] ?? $activity[$key] ?? null;
		}
		$kind = self::kindOf($raw);

		if (array_key_exists(self::RAW_PREFIX . 'SUBJECT', $activity))
		{
			$activity[self::RAW_PREFIX . 'SUBJECT'] = $kind;
			if (array_key_exists('SUBJECT', $activity))
			{
				$activity['SUBJECT'] = htmlspecialcharsbx($kind);
			}
		}
		elseif (array_key_exists('SUBJECT', $activity))
		{
			$activity['SUBJECT'] = $kind;
		}

		return $activity;
	}

	/**
	 * The name of the kind of an activity ("E-mail", "Incoming call"), the way the guard names the kind of an
	 * entry whose subject it cuts.
	 *
	 * @param array<string, mixed> $activity `TYPE_ID`, `PROVIDER_ID`, `PROVIDER_TYPE_ID`, `DIRECTION`
	 */
	private static function kindOf(array $activity): string
	{
		return LegacyHistoryGuard::kindOfActivity($activity);
	}

	/**
	 * The rows that carry a client - a letter, a call, the settings of a provider that keep the client - without
	 * what they carry of a client closed to the reader in a record the activity is bound to. A letter or a call of
	 * such a record stays with its kind, its dates and its direction ({@see self::closedContentIdsOf()}); the
	 * settings of another activity lose the clients of the closed types. The bindings are in the memory by now.
	 *
	 * @param array<int|string, array<string, mixed>> $activities
	 * @param array<int|string, int> $activityIds the key of a row => the identifier of its activity
	 * @return array<int|string, array<string, mixed>>
	 */
	private function withoutClientsCarried(array $activities, array $activityIds): array
	{
		$closedTypeIds = $this->closedClientTypeIdsOfActivities(array_values($activityIds));
		foreach ($activityIds as $key => $activityId)
		{
			if (!isset($closedTypeIds[$activityId]))
			{
				continue;
			}

			$activities[$key] = self::isOfClosableContent($activities[$key])
				? self::withoutContent($activities[$key])
				: self::withoutClientsInSettingsOfRow($activities[$key], $closedTypeIds[$activityId])
			;
		}

		return $activities;
	}

	/**
	 * The keys of a row that carry what a letter or a call says: its text, its parties and its files.
	 *
	 * @param array<string, mixed> $activity
	 * @return list<string>
	 */
	private static function contentKeysOf(array $activity): array
	{
		$listKeys = self::isLetter($activity) ? self::LETTER_LIST_KEYS : self::CALL_LIST_KEYS;

		return [...self::LETTER_TEXT_KEYS, ...$listKeys];
	}

	/**
	 * A letter or a call closed to the reader: the row keeps its keys, its kind, its dates and its direction; the
	 * subject is the name of the kind, and the text, the parties, the addresses and the files are empty.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	private static function withoutContent(array $activity): array
	{
		$activity = self::withSubjectOfKind($activity);
		foreach (self::contentKeysOf($activity) as $key)
		{
			foreach ([$key, self::RAW_PREFIX . $key] as $rowKey)
			{
				if (!array_key_exists($rowKey, $activity))
				{
					continue;
				}

				$value = $activity[$rowKey];
				if (in_array($key, self::LETTER_TEXT_KEYS, true))
				{
					$activity[$rowKey] = '';
				}
				elseif (is_array($value))
				{
					$activity[$rowKey] = $key === 'COMMUNICATIONS' ? array_map(
						static fn ($communication) => is_array($communication)
							? self::hiddenCommunication($communication)
							: $communication,
						$value,
					) : [];
				}
				elseif (is_string($value) && $value !== '')
				{
					// A legacy row keeps a list serialized.
					$activity[$rowKey] = serialize([]);
				}
			}
		}

		return $activity;
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private static function hasClientsInSettings(array $activity): bool
	{
		if (self::userCodeKeysOf($activity) !== [])
		{
			return true;
		}

		foreach ([self::RAW_PREFIX . 'SETTINGS', 'SETTINGS'] as $key)
		{
			$settings = self::settingsOf($activity[$key] ?? null);
			if (
				isset($settings['CLIENTS'])
				|| isset($settings['FIELDS']['clients'])
				|| isset($settings['ORIGINAL_MESSAGE']['MESSAGE_TO'])
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The keys of a row of a chat of an open line whose parameters carry the code of the chat.
	 *
	 * @param array<string, mixed> $activity
	 * @return list<string>
	 */
	private static function userCodeKeysOf(array $activity): array
	{
		$providerId = $activity[self::RAW_PREFIX . 'PROVIDER_ID'] ?? $activity['PROVIDER_ID'] ?? null;
		if ($providerId !== OpenLine::getId())
		{
			return [];
		}

		$keys = [];
		foreach ([self::RAW_PREFIX . 'PROVIDER_PARAMS', 'PROVIDER_PARAMS'] as $key)
		{
			$params = $activity[$key] ?? null;
			if (is_string($params) && $params !== '')
			{
				$params = unserialize($params, ['allowed_classes' => false]);
			}
			if (is_array($params) && isset($params['USER_CODE']))
			{
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function settingsOf(mixed $settings): array
	{
		if (is_string($settings) && $settings !== '')
		{
			$settings = unserialize($settings, ['allowed_classes' => false]);
		}

		return is_array($settings) ? $settings : [];
	}

	/**
	 * The row and its raw twin, the settings of each without the clients of the types closed to the reader.
	 *
	 * @param array<string, mixed> $activity
	 * @param array<int, true> $closedTypeIds
	 * @return array<string, mixed>
	 */
	private static function withoutClientsInSettingsOfRow(array $activity, array $closedTypeIds): array
	{
		// The code of the chat of an open line is the address of the client in the messenger (finding R32o).
		foreach (self::userCodeKeysOf($activity) as $key)
		{
			$params = $activity[$key];
			if (is_string($params))
			{
				$params = unserialize($params, ['allowed_classes' => false]);
				unset($params['USER_CODE']);
				$activity[$key] = serialize($params);

				continue;
			}

			unset($params['USER_CODE']);
			$activity[$key] = $params;
		}

		foreach ([self::RAW_PREFIX . 'SETTINGS', 'SETTINGS'] as $key)
		{
			$value = $activity[$key] ?? null;
			if (is_array($value))
			{
				$activity[$key] = self::withoutClientsInSettings($value, $closedTypeIds);
			}
			elseif (is_string($value) && $value !== '')
			{
				$activity[$key] = serialize(self::withoutClientsInSettings(self::settingsOf($value), $closedTypeIds));
			}
		}

		return $activity;
	}

	/**
	 * The settings a provider keeps a client in, without a client of a type closed to the reader: the clients
	 * of a to-do, the clients of a booking and of an entry of its waiting list (and of the booking it repeats),
	 * the number a message was sent to.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<int, true> $closedTypeIds
	 * @return array<string, mixed>
	 */
	public static function withoutClientsInSettings(array $settings, array $closedTypeIds): array
	{
		if ($closedTypeIds === [])
		{
			return $settings;
		}

		if (is_array($settings['CLIENTS'] ?? null))
		{
			$settings['CLIENTS'] = array_values(array_filter(
				$settings['CLIENTS'],
				static fn ($client): bool => !is_array($client)
					|| !isset($closedTypeIds[(int)($client['ENTITY_TYPE_ID'] ?? 0)]),
			));
		}

		if (is_array($settings['FIELDS'] ?? null))
		{
			$settings['FIELDS'] = self::withoutClientsOfBooking($settings['FIELDS'], $closedTypeIds);
		}

		if (isset($settings['ORIGINAL_MESSAGE']['MESSAGE_TO']) && is_array($settings['ORIGINAL_MESSAGE']))
		{
			$settings['ORIGINAL_MESSAGE']['MESSAGE_TO'] = '';
		}

		return $settings;
	}

	/**
	 * @param array<string, mixed> $booking
	 * @param array<int, true> $closedTypeIds
	 * @return array<string, mixed>
	 */
	private static function withoutClientsOfBooking(array $booking, array $closedTypeIds): array
	{
		if (!is_array($booking['clients'] ?? null))
		{
			return $booking;
		}

		$closedCodes = [];
		foreach (array_keys($closedTypeIds) as $typeId)
		{
			$closedCodes[\CCrmOwnerType::ResolveName($typeId)] = true;
		}

		// A client is kept by the provider as `typeCode` ({@see \Bitrix\Crm\Dto\Booking\Client::toArray()}); a row
		// written whole by the booking module before holds its `type` with a `code`.
		$left = array_values(array_filter(
			$booking['clients'],
			static fn ($client): bool => !is_array($client)
				|| !isset($closedCodes[mb_strtoupper((string)($client['typeCode'] ?? $client['type']['code'] ?? ''))]),
		));
		if (count($left) !== count($booking['clients']))
		{
			// The primary client is one of the clients, kept as an object of the booking module.
			unset($booking['primaryClient']);
		}
		$booking['clients'] = $left;

		if (is_array($booking['parent'] ?? null))
		{
			$booking['parent'] = self::withoutClientsOfBooking($booking['parent'], $closedTypeIds);
		}

		return $booking;
	}

	/**
	 * Whether a client field of a record (the contact, the company) is closed to the reader in any pipeline of
	 * any entity type an activity may be bound to - asked before the bindings of a page are read for the client.
	 */
	public function isClientClosedSomewhere(): bool
	{
		if (!$this->mayClose())
		{
			return false;
		}

		if ($this->isClientClosedSomewhere !== null)
		{
			return $this->isClientClosedSomewhere;
		}

		if ($this->readerId === LegacyHistoryGuard::READER_UNKNOWN)
		{
			// The guard marks a message of everybody as cut when it is asked: the cut itself asks it.
			return $this->isClientClosedSomewhere = true;
		}

		$this->isClientClosedSomewhere = false;
		foreach ($this->ruledEntityTypeIds() as $entityTypeId)
		{
			foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
			{
				if ($this->guard()->isClientClosed($entityTypeId, null, $clientTypeId, $this->readerId))
				{
					return $this->isClientClosedSomewhere = true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a type of an address (an e-mail, a phone, a messenger, a site) is closed to the reader in any
	 * pipeline of any record that holds addresses - asked before the communications of a page are read for it.
	 */
	private function isAddressClosedSomewhere(): bool
	{
		if (!$this->mayClose())
		{
			return false;
		}

		if ($this->isAddressClosedSomewhere !== null)
		{
			return $this->isAddressClosedSomewhere;
		}

		if ($this->readerId === LegacyHistoryGuard::READER_UNKNOWN)
		{
			return $this->isAddressClosedSomewhere = true;
		}

		return $this->isAddressClosedSomewhere = $this->isAddressClosedByARule();
	}

	/**
	 * Whether a rule closes a type of an address to the reader in some pipeline of a lead, a contact or a company -
	 * asked of the rules even for the reader not known, whom {@see self::isAddressClosedSomewhere()} takes as
	 * closed at once: a selection is marked by a rule, not by the reader alone.
	 */
	private function isAddressClosedByARule(): bool
	{
		if (!$this->mayClose())
		{
			return false;
		}

		$addressTypes = array_keys(\CCrmFieldMulti::GetEntityTypes());
		$closedNames = $this->guard()->fieldNamesClosedInSomePipeline(
			[\CCrmOwnerType::Lead, ...self::CLIENT_TYPE_IDS],
			$this->readerId,
		);
		foreach ($closedNames as $names)
		{
			if (array_intersect($names, $addressTypes) !== [])
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The fields a writer sends for an activity, without the ones he may not rewrite; the stored values stay
	 * and the rest of the write goes on.
	 *
	 * With a client (a contact, a company) closed to him in any record the activity is bound to, the communications
	 * and the bindings of the clients of that type are neither replaced nor added - a client he may not see is
	 * no one he may write to - and the activity is not unbound from the record that closes a client it carries:
	 * unbound, it would be read whole. A value the reading gives him replaced and he sends back as it was given -
	 * the subject made of a hidden client - is not taken from him, and an owner that is such a client stays
	 * ({@see self::withoutInputOfReplacedValues()}); a subject he typed is his.
	 *
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed>|null $stored the stored row, never a row cut for a reader; null - read here
	 * @return array<string, mixed>
	 */
	public function withoutClosedInput(array $fields, int $activityId, ?array $stored = null): array
	{
		$clientInput = array_intersect_key($fields, array_flip(self::CLIENT_INPUT_KEYS));
		$contentKeys = [...self::LETTER_TEXT_KEYS, ...self::LETTER_LIST_KEYS];
		$contentInput = array_intersect_key($fields, array_flip($contentKeys));
		if (
			$activityId <= 0
			|| (
				$clientInput === []
				&& $contentInput === []
				&& array_intersect_key($fields, array_flip(self::REPLACED_INPUT_KEYS)) === []
			)
			|| !$this->mayClose()
		)
		{
			return $fields;
		}

		$stored ??= self::storedRow($activityId);
		if (
			$contentInput !== []
			&& is_array($stored)
			&& $this->closedContentIdsAmong([['ID' => $activityId] + $stored])
		)
		{
			// The text, the parties and the files of a letter or a call closed to the writer are none he was given.
			$fields = array_diff_key($fields, array_flip(self::contentKeysOf($stored)));
			$clientInput = array_intersect_key($fields, array_flip(self::CLIENT_INPUT_KEYS));
			if ($clientInput === [] && array_intersect_key($fields, array_flip(self::REPLACED_INPUT_KEYS)) === [])
			{
				return $fields;
			}
		}

		$fields = $this->withoutClosedAddressInput($fields, $activityId);
		$clientInput = array_intersect_key($fields, array_flip(self::CLIENT_INPUT_KEYS));
		$fields = $this->withoutSubjectOverClosedAddress($fields, $activityId, $stored);
		// An activity of a form is written as any other: no form is closed, only a client it is bound to may be.
		$isOfClient = $clientInput !== [] || array_key_exists('SUBJECT', $fields);
		if (!is_array($stored) || !$isOfClient || !$this->isClientClosedSomewhere())
		{
			return $fields;
		}

		$this->readBindingsOf([$activityId], [self::ownerOf($stored)]);
		$storedBindings = self::uniqueBindings([self::ownerOf($stored), ...$this->bindingsMemory[$activityId]]);
		// The owner of an activity is one more record it is bound to: the stored row is read by it as well.
		$this->bindingsMemory[$activityId] = $storedBindings;
		$fields = $this->withoutInputOfReplacedValues($fields, $activityId, $stored);

		return $this->withoutClosedClientInput($fields, $activityId, $storedBindings, self::ownerOf($stored));
	}

	/**
	 * The fields of a write without the values the stored row gives its writer replaced: a subject the product
	 * made of a client hidden from him, when he sends back the very subject he was shown in its place - he did not
	 * touch it, and the stored one stays; any other subject, an empty one too, is his edit. An owner that is such a
	 * client is never made anew of what he sends. The question is the one of the reading -
	 * {@see self::ofActivity()} of the stored row, with no record named: a write knows no list it was read in.
	 *
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed> $stored
	 * @return array<string, mixed>
	 */
	private function withoutInputOfReplacedValues(array $fields, int $activityId, array $stored): array
	{
		$isSubjectSent = array_key_exists('SUBJECT', $fields);
		$isOwnerSent = array_intersect_key($fields, array_flip(['OWNER_TYPE_ID', 'OWNER_ID', 'BINDINGS'])) !== [];
		if (!$isSubjectSent && !$isOwnerSent)
		{
			return $fields;
		}

		if (array_diff_key(array_flip(self::READ_KEYS), $stored) !== [])
		{
			$stored = self::storedRow($activityId);
			if ($stored === null)
			{
				return $fields;
			}
		}

		$row = ['ID' => $activityId] + array_intersect_key($stored, array_flip(self::READ_KEYS));
		$read = $this->ofActivity($row);
		if ($isSubjectSent && self::isReplacedValueSentBack($fields['SUBJECT'], $read['SUBJECT'], $row['SUBJECT']))
		{
			unset($fields['SUBJECT']);
		}

		if ($isOwnerSent && self::ownerOf($read) !== self::ownerOf($row))
		{
			// Whatever the write leaves of the bindings, the owner is not made anew of them.
			$fields = self::ownerOf($row) + $fields;
		}

		return $fields;
	}

	/**
	 * The fields of a write without the subject, when the stored one carries an address of a type closed to the
	 * writer in the record that holds it: the surfaces that cut by the address show him the name of the kind
	 * instead ({@see LegacyHistoryGuard::withoutSubjectAboutAddresses()}), and the stored subject stays. The
	 * client itself may be open to him: this reason is apart from the one of a hidden client.
	 *
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed>|null $stored
	 * @return array<string, mixed>
	 */
	private function withoutSubjectOverClosedAddress(array $fields, int $activityId, ?array $stored): array
	{
		if (!array_key_exists('SUBJECT', $fields) || !$this->isAddressClosedSomewhere())
		{
			return $fields;
		}

		$communications = array_values(array_filter(
			(array)\CCrmActivity::GetCommunications($activityId),
			static fn ($communication): bool => is_array($communication) && (int)($communication['ENTITY_ID'] ?? 0) > 0,
		));
		$closed = $this->closedAddressTypesOfHolders($communications);
		if ($closed === [])
		{
			return $fields;
		}

		if ($stored === null || array_diff_key(array_flip(self::READ_KEYS), $stored) !== [])
		{
			$stored = self::storedRow($activityId);
		}
		$hidden = array_values(array_filter(
			$communications,
			static fn (array $communication): bool => self::isOfClosedAddress($communication, $closed),
		));
		if (
			$stored !== null
			&& self::isReplacedValueSentBack(
				$fields['SUBJECT'],
				LegacyHistoryGuard::withoutSubjectAboutAddresses($stored, $hidden)['SUBJECT'],
				$stored['SUBJECT'],
			)
		)
		{
			unset($fields['SUBJECT']);
		}

		return $fields;
	}

	/**
	 * Whether a writer sends back the very value the reading gave him in place of the stored one: he did not
	 * touch it, and the stored value stays. Any other value - an empty one too - is the one he chose.
	 */
	private static function isReplacedValueSentBack(mixed $sent, mixed $read, mixed $stored): bool
	{
		return $read !== $stored && is_scalar($sent) && (string)$sent === (string)$read;
	}

	/**
	 * The communications a writer sends for a stored activity, without the ones of an address type closed to him
	 * in the record that holds the address: he was shown no value of such a type, so what he sends neither
	 * replaces nor removes what is stored, and adds nothing.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function withoutClosedAddressInput(array $fields, int $activityId): array
	{
		if (!is_array($fields['COMMUNICATIONS'] ?? null))
		{
			return $fields;
		}

		$sent = array_values(array_filter($fields['COMMUNICATIONS'], 'is_array'));
		$stored = array_values(array_filter((array)\CCrmActivity::GetCommunications($activityId), 'is_array'));
		$closed = $this->closedAddressTypesOfHolders([...$sent, ...$stored]);
		if ($closed === [])
		{
			return $fields;
		}

		$isClosed = static fn ($communication): bool => is_array($communication)
			&& self::isOfClosedAddress($communication, $closed)
		;
		$fields['COMMUNICATIONS'] = [
			...array_values(array_filter(
				$fields['COMMUNICATIONS'],
				static fn ($communication): bool => !$isClosed($communication),
			)),
			...array_values(array_filter($stored, $isClosed)),
		];

		return $fields;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $storedBindings the owner of the activity among them
	 * @param array{OWNER_TYPE_ID: int, OWNER_ID: int} $storedOwner
	 * @return array<string, mixed>
	 */
	private function withoutClosedClientInput(
		array $fields,
		int $activityId,
		array $storedBindings,
		array $storedOwner,
	): array
	{
		if (
			array_intersect_key($fields, array_flip(self::CLIENT_INPUT_KEYS)) === []
			|| !$this->isClientClosedSomewhere()
		)
		{
			return $fields;
		}

		$closedTypeIds = $this->closedClientTypeIdsOf($storedBindings);
		if ($closedTypeIds === [])
		{
			return $fields;
		}

		$isClosedClient = static fn (array $row, string $prefix): bool
			=> isset($closedTypeIds[(int)($row[$prefix . '_TYPE_ID'] ?? 0)]) && (int)($row[$prefix . '_ID'] ?? 0) > 0
		;
		$storedCommunications = array_values(array_filter(
			(array)\CCrmActivity::GetCommunications($activityId),
			static fn ($communication): bool => is_array($communication) && $isClosedClient($communication, 'ENTITY'),
		));
		$storedClientBindings = array_values(array_filter(
			$storedBindings,
			static fn (array $binding): bool => $isClosedClient($binding, 'OWNER'),
		));

		if (is_array($fields['COMMUNICATIONS'] ?? null))
		{
			$fields['COMMUNICATIONS'] = [
				...array_values(array_filter(
					$fields['COMMUNICATIONS'],
					static fn ($communication): bool => !is_array($communication)
						|| !$isClosedClient($communication, 'ENTITY'),
				)),
				...$storedCommunications,
			];
		}

		// The types of the clients the activity carries: the record that closes one of them stays bound.
		$carriedTypeIds = [];
		foreach ($storedCommunications as $communication)
		{
			$carriedTypeIds[(int)$communication['ENTITY_TYPE_ID']] = true;
		}
		foreach ($storedClientBindings as $binding)
		{
			$carriedTypeIds[$binding['OWNER_TYPE_ID']] = true;
		}

		if (is_array($fields['BINDINGS'] ?? null))
		{
			$bindings = self::uniqueBindings([
				...array_values(array_filter(
					$fields['BINDINGS'],
					static fn ($binding): bool => is_array($binding) && !$isClosedClient($binding, 'OWNER'),
				)),
				...$storedClientBindings,
			]);
			$fields['BINDINGS'] = $this->withClosersOf($bindings, $storedBindings, array_keys($carriedTypeIds));
		}

		$owner = [
			'OWNER_TYPE_ID' => (int)($fields['OWNER_TYPE_ID'] ?? $storedOwner['OWNER_TYPE_ID']),
			'OWNER_ID' => (int)($fields['OWNER_ID'] ?? $storedOwner['OWNER_ID']),
		];
		if ($owner !== $storedOwner && array_intersect_key($fields, $owner) !== [])
		{
			// The owner of an activity is one more record it is bound to.
			$left = self::uniqueBindings([$owner, ...array_values(array_filter(
				$storedBindings,
				static fn (array $binding): bool => $binding !== $storedOwner,
			))]);
			$isCloserGone = $this->withClosersOf($left, $storedBindings, array_keys($carriedTypeIds)) !== $left;
			if ($isClosedClient($owner, 'OWNER') || $isCloserGone)
			{
				unset($fields['OWNER_TYPE_ID'], $fields['OWNER_ID']);
			}
		}

		return $fields;
	}

	/**
	 * The bindings a write leaves, with the stored ones a client the activity carries is closed by, when the
	 * write would leave that client closed by none.
	 *
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $bindings
	 * @param list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> $storedBindings
	 * @param list<int> $carriedTypeIds the types of the closed clients the activity carries
	 * @return list<array{OWNER_TYPE_ID: int, OWNER_ID: int}>
	 */
	private function withClosersOf(array $bindings, array $storedBindings, array $carriedTypeIds): array
	{
		$this->guard()->readPipelinesOfRecords(self::recordsOf($bindings), $this->readerId);
		$stillClosed = $this->closedClientTypeIdsOf($bindings);
		foreach ($carriedTypeIds as $clientTypeId)
		{
			if (isset($stillClosed[$clientTypeId]))
			{
				continue;
			}

			foreach ($storedBindings as $binding)
			{
				if (isset($this->closedClientTypeIdsOf([$binding])[$clientTypeId]))
				{
					$bindings[] = $binding;
				}
			}
		}

		return self::uniqueBindings($bindings);
	}

	/**
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID` of each
	 * @return array<int, true> the types of the clients closed to the reader in some of the records
	 */
	private function closedClientTypeIdsOf(array $bindings): array
	{
		$records = self::recordsOf($bindings);
		$closed = [];
		foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
		{
			if ($this->guard()->isClientClosedInSomeRecord($records, $clientTypeId, 0, $this->readerId))
			{
				$closed[$clientTypeId] = true;
			}
		}

		return $closed;
	}

	/**
	 * @param list<array<string, mixed>> $bindings
	 * @return list<array{OWNER_TYPE_ID: int, OWNER_ID: int}> each record once, the ones without a record left out
	 */
	private static function uniqueBindings(array $bindings): array
	{
		$unique = [];
		foreach ($bindings as $binding)
		{
			$ownerTypeId = (int)($binding['OWNER_TYPE_ID'] ?? 0);
			$ownerId = (int)($binding['OWNER_ID'] ?? 0);
			if ($ownerTypeId > 0 && $ownerId > 0)
			{
				$unique[$ownerTypeId . '|' . $ownerId] = ['OWNER_TYPE_ID' => $ownerTypeId, 'OWNER_ID' => $ownerId];
			}
		}

		return array_values($unique);
	}

	/**
	 * The conditions of a selection of activities with the marks that leave out of the whole selection what is
	 * closed to the reader. A condition and a sorting stay as they are.
	 *
	 * A selection that tells the subject - narrows or sorts by it, or looks in the index it is in - is marked
	 * ({@see self::WITHOUT_CLOSED_CLIENTS}) when a client is closed to the reader in some entity type: the
	 * activities of a record whose client is closed to him are left out of it
	 * ({@see self::conditionOfNoClosedClient()}), whatever their provider, since the subject the product makes of
	 * a client - a number, a name, an address - would be guessed by it. The mark goes with the conditions, so the
	 * counter of a list sorted by the subject counts what the list shows.
	 *
	 * A selection that narrows or sorts by what the reading empties for a closed letter or a closed call - its text,
	 * its settings, its files - and tells no subject is marked ({@see self::WITHOUT_CLOSED_CONTENT}) when a client
	 * is closed to the reader in some entity type: the letters and the calls closed to him are left out of it
	 * ({@see self::conditionOfNoClosedContent()}), the other activities stay.
	 *
	 * @param array<int|string, mixed> $conditions
	 * @param array<int|string, mixed> $order
	 * @return array<int|string, mixed>
	 */
	public function withoutClosedForms(array $conditions, array $order = []): array
	{
		unset(
			$conditions[self::WITHOUT_CLOSED_CLIENTS],
			$conditions[self::WITHOUT_CLOSED_CONTENT],
		);

		if (self::tellsSubject($conditions, $order))
		{
			// The subject is cut of an address of a type closed in its holder as well (the decision on question 18).
			if ($this->isClientClosedInSomeType() || $this->isAddressClosedByARule())
			{
				$conditions[self::WITHOUT_CLOSED_CLIENTS] = true;
			}
		}
		elseif (self::tellsContent($conditions, $order) && $this->isClientClosedInSomeType())
		{
			$conditions[self::WITHOUT_CLOSED_CONTENT] = true;
		}

		return $conditions;
	}

	/**
	 * A sorting without the keys of the owner, for a reader a client is closed to somewhere: an owner that is such a
	 * client is replaced in the rows he reads ({@see self::withoutOwnerOfClient()}), and the order by the stored one
	 * would tell its identifier (finding C-L1). Another sorting, and any for a reader nothing is closed to, stays.
	 *
	 * @param array<int|string, mixed> $order
	 * @return array<int|string, mixed>
	 */
	public function withoutOrderByClosedOwner(array $order): array
	{
		if (!self::isSortedBy($order, ['OWNER_ID', 'OWNER_TYPE_ID']) || !$this->isClientClosedSomewhere())
		{
			return $order;
		}

		return array_filter(
			$order,
			static fn ($key): bool => !is_string($key)
				|| !in_array(self::fieldNameOf($key), ['OWNER_ID', 'OWNER_TYPE_ID'], true),
			ARRAY_FILTER_USE_KEY,
		);
	}

	/**
	 * Whether a selection narrows or sorts by what the reading empties for a closed letter or a closed call.
	 *
	 * @param array<int|string, mixed> $conditions
	 * @param array<int|string, mixed> $order
	 */
	private static function tellsContent(array $conditions, array $order): bool
	{
		return self::isSortedBy($order, self::CONTENT_SELECTION_KEYS)
			|| self::isConditionOver($conditions, self::CONTENT_SELECTION_KEYS)
		;
	}

	/**
	 * Whether a condition at any level names any of the fields.
	 *
	 * @param array<int|string, mixed> $group
	 * @param list<string> $fieldNames
	 */
	private static function isConditionOver(array $group, array $fieldNames): bool
	{
		foreach ($group as $key => $value)
		{
			if (is_string($key) && in_array(self::fieldNameOf($key), $fieldNames, true))
			{
				return true;
			}

			if (is_array($value) && self::isConditionOver($value, $fieldNames))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a client field is closed to the reader in some pipeline of some entity type by a rule - asked of the
	 * rules even for the reader not known, whom {@see self::isClientClosedSomewhere()} takes as closed at once.
	 */
	private function isClientClosedInSomeType(): bool
	{
		if (!$this->mayClose())
		{
			return false;
		}

		foreach ($this->ruledEntityTypeIds() as $entityTypeId)
		{
			foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
			{
				if ($this->guard()->isClientClosed($entityTypeId, null, $clientTypeId, $this->readerId))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a selection tells the subject of an activity: a condition over the subject at any level, a search in
	 * the index the subject is written to, or a sorting by the subject. A condition over the description alone is
	 * no such selection.
	 *
	 * @param array<int|string, mixed> $conditions
	 * @param array<int|string, mixed> $order
	 */
	private static function tellsSubject(array $conditions, array $order): bool
	{
		return self::isSortedBy($order, ['SUBJECT']) || self::isConditionOverSubject($conditions);
	}

	/**
	 * @param array<int|string, mixed> $group
	 */
	private static function isConditionOverSubject(array $group): bool
	{
		foreach ($group as $key => $value)
		{
			$name = is_string($key) ? self::fieldNameOf($key) : '';
			if ($name === 'SUBJECT' || ($name === 'SEARCH_CONTENT' && $value !== '' && $value !== null))
			{
				return true;
			}

			if (is_array($value) && self::isConditionOverSubject($value))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a sorting - a map of the field to its direction - is by any of the fields. A direction is no value of
	 * a field: the sorting is never read as a condition.
	 *
	 * @param array<int|string, mixed> $order
	 * @param list<string> $fieldNames
	 */
	private static function isSortedBy(array $order, array $fieldNames): bool
	{
		foreach (array_keys($order) as $key)
		{
			if (is_string($key) && in_array(self::fieldNameOf($key), $fieldNames, true))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The condition of a query over the activities that leaves out the ones of a record whose client - a contact
	 * or a company - is closed to the reader: the question of {@see self::closedClientTypeIdsOfActivities()} asked
	 * by the query itself, over the owner and every binding of an activity, each record in its pipeline (a record
	 * that is gone is cut by the union over the pipelines). Asked by a selection that tells the subject
	 * ({@see self::withoutClosedForms()}). Empty for a reader no client is closed to anywhere.
	 *
	 * @param string $alias the alias of the table of the activities in the query
	 */
	public function conditionOfNoClosedClient(string $alias): string
	{
		$closedIn = $this->isClientClosedSomewhere()
			? $this->recordsClosedIn(
				function (int $entityTypeId, ?int $categoryId): bool
				{
					foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
					{
						if ($this->guard()->isClientClosed($entityTypeId, $categoryId, $clientTypeId, $this->readerId))
						{
							return true;
						}
					}

					return false;
				},
			)
			: []
		;

		return $closedIn === [] ? '' : 'NOT (' . self::conditionOfClosedRecords($alias, $closedIn) . ')';
	}

	/**
	 * The condition of a query over the activities that leaves out the letters and the calls closed to the reader:
	 * the question of {@see self::closedContentIdsOf()} asked by the query itself - a letter or a call (its type or
	 * its provider) whose record is closed as in {@see self::conditionOfNoClosedClient()}. Asked by a selection that
	 * narrows or sorts by what the reading empties for closed content ({@see self::withoutClosedForms()}). Empty for
	 * a reader no client is closed to anywhere.
	 *
	 * @param string $alias the alias of the table of the activities in the query
	 */
	public function conditionOfNoClosedContent(string $alias): string
	{
		$ofClosedClient = $this->conditionOfNoClosedClient($alias);
		if ($ofClosedClient === '')
		{
			return '';
		}

		$typeIds = implode(', ', [\CCrmActivityType::Email, \CCrmActivityType::Call]);
		$helper = Application::getConnection()->getSqlHelper();
		$providers = implode(', ', array_map(
			static fn (string $providerId): string => "'" . $helper->forSql($providerId) . "'",
			[Email::getId(), Call::getId(), CallTracker::getId()],
		));

		return "((({$alias}.TYPE_ID IS NULL OR {$alias}.TYPE_ID NOT IN ({$typeIds}))"
			. " AND ({$alias}.PROVIDER_ID IS NULL OR {$alias}.PROVIDER_ID NOT IN ({$providers})))"
			. " OR {$ofClosedClient})"
		;
	}

	/**
	 * The condition of a query over the activities that leaves out the ones whose subject the reading cuts of an
	 * address of a type closed in its holder ({@see LegacyHistoryGuard::withoutSubjectAboutAddresses()}): an activity
	 * other than a letter that speaks with a lead, a contact or a company by an address of a type closed to the reader
	 * in that record (each record in its pipeline) and whose subject carries that address - any phone of a closed
	 * type, its notation is not compared. Asked by a selection that tells the subject next to
	 * {@see self::conditionOfNoClosedClient()}.
	 * Empty for a reader no type of an address is closed to anywhere.
	 *
	 * @param string $alias the alias of the table of the activities in the query
	 */
	public function conditionOfNoClosedAddress(string $alias): string
	{
		if (!$this->isAddressClosedSomewhere())
		{
			return '';
		}

		$helper = Application::getConnection()->getSqlHelper();
		$holderTypeIds = [\CCrmOwnerType::Lead, ...self::CLIENT_TYPE_IDS];
		$communicationTable = ActivityCommunicationTable::getTableName();
		$closed = [];
		foreach (array_keys(\CCrmFieldMulti::GetEntityTypes()) as $addressType)
		{
			$closedIn = $this->recordsClosedIn(
				fn (int $entityTypeId, ?int $categoryId): bool => in_array($entityTypeId, $holderTypeIds, true)
					&& $this->guard()->isFieldClosed($entityTypeId, $categoryId, (string)$addressType, $this->readerId),
			);
			if ($closedIn !== [])
			{
				// The reading cuts a subject that carries the value (trimmed, in any case); a number is told by its
				// digits in any notation, which the query does not compare, so a phone of a closed type is enough.
				$inSubject = (string)$addressType === \CCrmFieldMulti::PHONE
					? ''
					: ' AND CHAR_LENGTH(TRIM(FC.VALUE)) >= ' . LegacyHistoryGuard::NAME_LETTERS_TOLD_BY
						. " AND POSITION(LOWER(TRIM(FC.VALUE)) IN LOWER({$alias}.SUBJECT)) > 0"
				;
				$closed[] = "(FC.TYPE = '" . $helper->forSql((string)$addressType) . "' AND "
					. self::conditionOfClosedRecord('FC.ENTITY_TYPE_ID', 'FC.ENTITY_ID', $closedIn) . $inSubject . ')'
				;
			}
		}

		// A letter keeps its subject: the reading cuts no subject of a letter by an address.
		return $closed === []
			? ''
			: "({$alias}.TYPE_ID = " . \CCrmActivityType::Email
				. " OR {$alias}.PROVIDER_ID = '" . $helper->forSql(Email::getId()) . "'"
				. " OR NOT EXISTS (SELECT 1 FROM {$communicationTable} FC WHERE FC.ACTIVITY_ID = {$alias}.ID AND ("
				. implode(' OR ', $closed) . ')))'
		;
	}

	/**
	 * Whether the owner or a binding of an activity is a record of the closed ones ({@see self::recordsClosedIn()}).
	 *
	 * @param array<int, array{TABLE: string, COLUMN: string, OPEN: list<int>}|null> $closedIn
	 */
	private static function conditionOfClosedRecords(string $alias, array $closedIn): string
	{
		$bindingTable = ActivityBindingTable::getTableName();

		return self::conditionOfClosedRecord("{$alias}.OWNER_TYPE_ID", "{$alias}.OWNER_ID", $closedIn)
			. " OR EXISTS (SELECT 1 FROM {$bindingTable} FB WHERE FB.ACTIVITY_ID = {$alias}.ID AND "
			. self::conditionOfClosedRecord('FB.OWNER_TYPE_ID', 'FB.OWNER_ID', $closedIn)
			. ')'
		;
	}

	/**
	 * Whether the record the columns name is one of the closed ones ({@see self::recordsClosedIn()}).
	 *
	 * @param array<int, array{TABLE: string, COLUMN: string, OPEN: list<int>}|null> $closedIn
	 */
	private static function conditionOfClosedRecord(string $typeColumn, string $idColumn, array $closedIn): string
	{
		$types = [];
		foreach ($closedIn as $entityTypeId => $pipelines)
		{
			$type = "{$typeColumn} = {$entityTypeId}";
			if ($pipelines !== null)
			{
				$type .= " AND NOT EXISTS (SELECT 1 FROM {$pipelines['TABLE']} FR WHERE FR.ID = {$idColumn}"
					. " AND FR.{$pipelines['COLUMN']} IN (" . implode(', ', $pipelines['OPEN']) . '))'
				;
			}
			$types[] = "({$type})";
		}

		return '(' . implode(' OR ', $types) . ')';
	}

	/**
	 * The entity types something is closed to the reader in: null - in every pipeline of the type (or the type has
	 * none), otherwise the table of the records, the column of the pipeline and the pipelines it is open in.
	 *
	 * @param \Closure(int, ?int): bool $isClosed whether it is closed in the entity type, in the pipeline or in some
	 * @return array<int, array{TABLE: string, COLUMN: string, OPEN: list<int>}|null>
	 */
	private function recordsClosedIn(\Closure $isClosed): array
	{
		$closedIn = [];
		foreach ($this->ruledEntityTypeIds() as $entityTypeId)
		{
			if (!$isClosed($entityTypeId, null))
			{
				continue;
			}

			$closedIn[$entityTypeId] = null;
			$factory = Container::getInstance()->getFactory($entityTypeId);
			if (!$factory?->isCategoriesSupported())
			{
				continue;
			}

			$open = [];
			foreach ($factory->getCategories() as $category)
			{
				$categoryId = (int)$category->getId();
				if (!$isClosed($entityTypeId, $categoryId))
				{
					$open[] = $categoryId;
				}
			}

			$entity = $factory->getDataClass()::getEntity();
			$categoryField = $factory->getEntityFieldNameByMap(Item::FIELD_NAME_CATEGORY_ID);
			if ($open !== [] && $entity->hasField($categoryField))
			{
				$closedIn[$entityTypeId] = [
					'TABLE' => $entity->getDBTableName(),
					'COLUMN' => $entity->getField($categoryField)->getColumnName(),
					'OPEN' => $open,
				];
			}
		}

		return $closedIn;
	}

	/**
	 * The conditions of a selection of activities without the ones that tell the client of a record, when the
	 * selection names an activity or a record besides - by an equality or a list, never by a range or a refusal:
	 * narrowed both by the identifier of an activity (or by
	 * a record that is no client) and by a contact or a company, it answers whether that client is bound there -
	 * the value of the client field of the record. For a reader a client field is closed to in some entity type,
	 * a binding to a client of the closed type and an owner that is one are no condition of such a selection.
	 *
	 * Alone, and next to the conditions that name nothing (the state, the responsible, the dates, the kind), the
	 * condition of a client stays: that is the list of the activities of the client, and a selection with one more
	 * condition is never wider than the one without it. A client the reader named himself - the record a list is
	 * opened for - is no such condition, and a list opened for a record names it to every other client.
	 *
	 * @param array<int|string, mixed> $conditions `BINDINGS` - a list of `OWNER_TYPE_ID` and `OWNER_ID`
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<int|string, mixed>
	 */
	public function withoutClientConditions(array $conditions, array $namedRecords = []): array
	{
		if (!self::mayTellRecord($conditions) || !$this->mayClose() || !$this->isClientClosedSomewhere())
		{
			return $conditions;
		}

		$closedTypeIds = [];
		foreach ($this->ruledEntityTypeIds() as $entityTypeId)
		{
			foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
			{
				if ($this->guard()->isClientClosed($entityTypeId, null, $clientTypeId, $this->readerId))
				{
					$closedTypeIds[$clientTypeId] = true;
				}
			}
		}

		$named = self::keysOf($namedRecords);
		$bindings = is_array($conditions['BINDINGS'] ?? null) ? $conditions['BINDINGS'] : [];
		$others = array_diff_key($conditions, ['BINDINGS' => true]);
		[, $isClientTold, $isNamed] = self::splitByClient($others, $closedTypeIds, $named, false);
		// A list opened for a record names that record, whatever the conditions of its filter are.
		$isNamed = $isNamed || $named !== [];

		$isRecordBound = false;
		$bindingsLeft = [];
		foreach ($bindings as $binding)
		{
			$typeId = is_array($binding) ? (int)($binding['OWNER_TYPE_ID'] ?? 0) : 0;
			$id = is_array($binding) ? (int)($binding['OWNER_ID'] ?? 0) : 0;
			$isOfClient = isset($closedTypeIds[$typeId]) && !isset($named[$typeId . '|' . $id]);
			// The bindings of one list are alternatives: a record among them names nothing for its neighbours.
			$isRecordBound = $isRecordBound || ($typeId > 0 && $id > 0 && !$isOfClient);
			if (!$isOfClient || !$isNamed)
			{
				$bindingsLeft[] = $binding;
			}
		}

		if ($isClientTold && ($isNamed || $isRecordBound))
		{
			$others = self::splitByClient($others, $closedTypeIds, $named, true)[0];
		}

		return $bindingsLeft === [] ? $others : $others + ['BINDINGS' => $bindingsLeft];
	}

	/**
	 * A group of conditions looked through for the ones that tell a client and for the ones that name an activity
	 * or a record, the nested groups along.
	 *
	 * @param array<int|string, mixed> $group
	 * @param array<int, true> $closedTypeIds the types of the clients closed to the reader somewhere
	 * @param array<string, true> $named {@see self::keysOf()}
	 * @return array{0: array<int|string, mixed>, 1: bool, 2: bool} the group, without the conditions of a client
	 * when they are to go; whether it tells a client; whether it names an activity or a record
	 */
	private static function splitByClient(array $group, array $closedTypeIds, array $named, bool $isCut): array
	{
		$ofClient = self::recordKeysOfClient($group, $closedTypeIds, $named);
		$isClientTold = $ofClient !== [];
		$isNamed = false;
		$left = [];
		foreach ($group as $key => $value)
		{
			if (isset($ofClient[$key]))
			{
				if (!$isCut)
				{
					$left[$key] = $value;
				}

				continue;
			}

			$name = is_string($key) ? self::fieldNameOf($key) : '';
			if (
				in_array($name, self::ACTIVITY_NAMING_KEYS, true)
				|| in_array($name, self::RECORD_KEYS, true)
			)
			{
				// A range and a refusal name nothing: a walk over the pages by `>ID` keeps the client it walks by.
				$isNamed = $isNamed || in_array(self::operatorOf((string)$key), self::LISTING_OPERATORS, true);
			}
			elseif (is_array($value) && (is_int($key) || str_starts_with($key, self::GROUP_PREFIX)))
			{
				[$value, $isToldInside, $isNamedInside] = self::splitByClient($value, $closedTypeIds, $named, $isCut);
				$isClientTold = $isClientTold || $isToldInside;
				$isNamed = $isNamed || $isNamedInside;
				// A group left without a condition is no group: the builder of the query would read it as one.
				if ($isCut && $isToldInside && array_diff_key($value, ['LOGIC' => true]) === [])
				{
					continue;
				}
			}

			$left[$key] = $value;
		}

		return [$left, $isClientTold, $isNamed];
	}

	/**
	 * The keys of one group that tell a client by a record an activity is bound to - by its owner or by a binding.
	 * A condition over the type tells a client when it lists a closed type of a client, under any operator, or is
	 * no list at all; a condition over the identifier - unless the type is told to be of no client in the same
	 * group. A client the reader named himself is told by nothing.
	 *
	 * @param array<int|string, mixed> $group
	 * @param array<int, true> $closedTypeIds
	 * @param array<string, true> $named
	 * @return array<int|string, true>
	 */
	private static function recordKeysOfClient(array $group, array $closedTypeIds, array $named): array
	{
		$isEveryConditionMet = !is_string($group['LOGIC'] ?? null) || mb_strtoupper($group['LOGIC']) === 'AND';
		$ofClient = [];
		foreach (self::RECORD_KEYS as $typeField => $idField)
		{
			$typeKeys = [];
			$idKeys = [];
			foreach ($group as $key => $value)
			{
				$name = is_string($key) ? self::fieldNameOf($key) : '';
				if ($name === $typeField)
				{
					$typeKeys[] = $key;
				}
				elseif ($name === $idField)
				{
					$idKeys[] = $key;
				}
			}

			if (self::isNamedRecord($group, $typeKeys, $idKeys, $named))
			{
				continue;
			}

			$isOfNoClient = false;
			foreach ($typeKeys as $key)
			{
				$operator = self::operatorOf($key);
				$typeIds = self::integersOf($group[$key]);
				$isListed = in_array($operator, self::LISTING_OPERATORS, true);
				if (
					$typeIds === null
					|| (!$isListed && !in_array($operator, self::EXCLUDING_OPERATORS, true))
					|| array_intersect_key(array_flip($typeIds), $closedTypeIds) !== []
				)
				{
					$ofClient[$key] = true;
				}
				elseif ($isListed && $isEveryConditionMet)
				{
					$isOfNoClient = true;
				}
			}

			if (!$isOfNoClient)
			{
				$ofClient += array_fill_keys($idKeys, true);
			}
		}

		return $ofClient;
	}

	/**
	 * Whether the pair of conditions is one record the reader named himself: one type and one identifier, each
	 * told by an equality.
	 *
	 * @param array<int|string, mixed> $group
	 * @param list<int|string> $typeKeys
	 * @param list<int|string> $idKeys
	 * @param array<string, true> $named
	 */
	private static function isNamedRecord(array $group, array $typeKeys, array $idKeys, array $named): bool
	{
		if (count($typeKeys) !== 1 || count($idKeys) !== 1)
		{
			return false;
		}

		$typeIds = self::integersOf($group[$typeKeys[0]]);
		$ids = self::integersOf($group[$idKeys[0]]);

		return in_array(self::operatorOf((string)$typeKeys[0]), self::LISTING_OPERATORS, true)
			&& in_array(self::operatorOf((string)$idKeys[0]), self::LISTING_OPERATORS, true)
			&& $typeIds !== null
			&& $ids !== null
			&& count($typeIds) === 1
			&& count($ids) === 1
			&& isset($named[$typeIds[0] . '|' . $ids[0]])
		;
	}

	/**
	 * Whether a selection carries a condition over a record an activity is bound to, at any level: asked before
	 * anything is asked about the reader.
	 *
	 * @param array<int|string, mixed> $conditions
	 */
	private static function mayTellRecord(array $conditions): bool
	{
		foreach ($conditions as $key => $value)
		{
			$name = is_string($key) ? self::fieldNameOf($key) : '';
			if (
				$name === 'BINDINGS'
				|| isset(self::RECORD_KEYS[$name])
				|| in_array($name, self::RECORD_KEYS, true)
				|| (is_array($value) && self::mayTellRecord($value))
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<int>|null the numbers a condition lists; null when it is no list of numbers
	 */
	private static function integersOf(mixed $value): ?array
	{
		$values = is_array($value) ? $value : [$value];
		if ($values === [] || array_filter($values, 'is_scalar') !== $values)
		{
			return null;
		}

		return array_values(array_map('intval', $values));
	}

	/**
	 * A key of a filter carries the operator in front of the name, and its consumer reads the name in any case.
	 */
	private static function fieldNameOf(string $key): string
	{
		return mb_strtoupper(ltrim($key, self::OPERATOR_CHARACTERS));
	}

	private static function operatorOf(string $key): string
	{
		return substr($key, 0, strlen($key) - strlen(ltrim($key, self::OPERATOR_CHARACTERS)));
	}

	/**
	 * Whether anything may be closed to the reader at all: the switch is on and the reader is not the one the
	 * settings never hide anything from ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService}).
	 * A reader without an identifier is released by nothing.
	 */
	public function mayClose(): bool
	{
		if ($this->mayClose === null)
		{
			// The cheapest question first, the order of {@see LegacyHistoryGuard::mayCloseAnythingTo()}: the
			// administrator of the hit is told by his session, a portal that configured nothing stops at its
			// settings, and the roles of an employee are read last.
			$this->mayClose = $this->hasReader
				&& (new SystemFieldFeature())->isAvailabilityEnabled()
				&& !$this->isAdministratorOfTheHit()
				&& $this->ruledEntityTypeIds() !== []
				&& !ServiceLocator::getInstance()->get(AvailabilityService::class)->isExemptFromHiding($this->readerId)
			;
		}

		return $this->mayClose;
	}

	/**
	 * Whether the reader is the user of the hit and an administrator of the portal: told by the session alone.
	 */
	private function isAdministratorOfTheHit(): bool
	{
		global $USER;

		return $this->readerId > 0
			&& $USER instanceof \CUser
			&& (int)$USER->GetID() === $this->readerId
			&& $USER->IsAdmin()
		;
	}

	/**
	 * The entity types an activity may be bound to that carry any setting, asked about all at once.
	 *
	 * @return list<int>
	 */
	private function ruledEntityTypeIds(): array
	{
		if ($this->ruledEntityTypeIds !== null)
		{
			return $this->ruledEntityTypeIds;
		}

		$entityTypeIds = [
			\CCrmOwnerType::Lead,
			\CCrmOwnerType::Deal,
			\CCrmOwnerType::Contact,
			\CCrmOwnerType::Company,
			\CCrmOwnerType::Quote,
			\CCrmOwnerType::SmartInvoice,
		];
		$dynamicTypes = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadStages' => false,
			'isLoadCategories' => false,
		])->getTypes();
		foreach ($dynamicTypes as $dynamicType)
		{
			$entityTypeIds[] = (int)$dynamicType->getEntityTypeId();
		}

		return $this->ruledEntityTypeIds = ServiceLocator::getInstance()
			->get(AvailabilityService::class)
			->entityTypeIdsWithAnySetting($entityTypeIds)
		;
	}

	/**
	 * The cut of the guard applied to the row and to its raw twin. The guard writes the keys of the form whether
	 * the row has them or not; a key the surface did not read is not added to it.
	 *
	 * @param array<string, mixed> $activity
	 * @param \Closure(array<string, mixed>): array<string, mixed> $cut
	 * @return array<string, mixed>
	 */
	private function withoutForm(array $activity, \Closure $cut): array
	{
		$raw = [];
		foreach (self::FORM_KEYS as $key)
		{
			if (array_key_exists(self::RAW_PREFIX . $key, $activity))
			{
				$raw[$key] = $activity[self::RAW_PREFIX . $key];
			}
		}

		$result = array_intersect_key($cut($activity), $activity);
		if ($raw === [])
		{
			return $result;
		}

		$cutRaw = $cut(['PROVIDER_ID' => WebForm::PROVIDER_ID] + $raw);
		foreach ($raw as $key => $value)
		{
			$result[self::RAW_PREFIX . $key] = $cutRaw[$key];
		}

		// The escaped twin of a subject the cut has replaced.
		if (isset($raw['SUBJECT'], $result['SUBJECT']) && $cutRaw['SUBJECT'] !== $raw['SUBJECT'])
		{
			$result['SUBJECT'] = htmlspecialcharsbx((string)$cutRaw['SUBJECT']);
		}

		return $result;
	}

	/**
	 * @param int[] $activityIds
	 * @return array<int, list<array{OWNER_TYPE_ID: int, OWNER_ID: int}>>
	 */
	private function bindingsOf(array $activityIds): array
	{
		$activityIds = array_values(array_unique(array_filter(array_map('intval', $activityIds))));
		if ($activityIds === [])
		{
			return [];
		}

		$rows = ActivityBindingTable::query()
			->setSelect(['ACTIVITY_ID', 'OWNER_TYPE_ID', 'OWNER_ID'])
			->whereIn('ACTIVITY_ID', $activityIds)
			->fetchAll()
		;

		$bindings = [];
		foreach ($rows as $row)
		{
			$bindings[(int)$row['ACTIVITY_ID']][] = [
				'OWNER_TYPE_ID' => (int)$row['OWNER_TYPE_ID'],
				'OWNER_ID' => (int)$row['OWNER_ID'],
			];
		}

		return $bindings;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function storedRow(int $activityId): ?array
	{
		$result = \CCrmActivity::GetList(
			[],
			['=ID' => $activityId, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', ...self::READ_KEYS],
		);
		$row = is_object($result) ? $result->Fetch() : null;

		return is_array($row) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $activity
	 */
	private static function idOf(array $activity): int
	{
		return (int)($activity[self::RAW_PREFIX . 'ID'] ?? $activity['ID'] ?? 0);
	}

	private function guard(): LegacyHistoryGuard
	{
		return $this->guard ??= new LegacyHistoryGuard();
	}
}
