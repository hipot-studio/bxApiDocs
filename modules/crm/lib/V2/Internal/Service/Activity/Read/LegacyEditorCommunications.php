<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Read;

use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;

/**
 * What the legacy editor of activities (`crm.activity.editor`) and the window of an activity
 * (`crm.activity.planner`) tell their reader about clients and take from him: the communications of an activity,
 * the recipients a record offers, the recipients a writer sends. Nothing is decided here: what is closed is
 * answered by {@see FormActivityConcealment} and {@see LegacyHistoryGuard}, and the class only brings their
 * answers to the shapes of the editor. **One instance serves one hit.**
 *
 * @internal
 */
final class LegacyEditorCommunications
{
	/** The keys of a communication in an answer of the editor, in the order the editor gives them. */
	public const VIEW_KEYS = ['id', 'type', 'value', 'entityId', 'entityType', 'entityTitle', 'entityUrl'];
	public const SAVED_KEYS = ['type', 'value', 'entityId', 'entityType', 'entityTitle', 'entityUrl'];
	public const LIST_KEYS = ['id', 'type', 'value', 'entityId', 'entityType', 'entityTitle'];
	public const ITEM_KEYS = ['type', 'value', 'entityId', 'entityType', 'entityTitle'];

	/** The names the selector of a letter gives to the entity types of the records it binds. */
	private const SELECTOR_TYPE_IDS = [
		'leads' => \CCrmOwnerType::Lead,
		'deals' => \CCrmOwnerType::Deal,
		'contacts' => \CCrmOwnerType::Contact,
		'companies' => \CCrmOwnerType::Company,
	];

	private const COMPANY_TAB_ID = 'company';

	private ?FormActivityConcealment $concealment = null;
	private ?LegacyHistoryGuard $guard = null;

	public function __construct(
		private readonly int $readerId,
	)
	{
	}

	/**
	 * {@see self::ofActivities()} for one activity.
	 *
	 * @param list<array<string, mixed>> $communications
	 * @param list<string> $keys
	 * @return list<array<string, mixed>>
	 */
	public function ofActivity(int $activityId, array $communications, array $keys, bool $isCutByRights = false): array
	{
		return $this->ofActivities([$activityId => $communications], $keys, $isCutByRights)[$activityId];
	}

	/**
	 * The communications of activities the way the editor answers them, by the identifier of the activity. A
	 * client closed to the reader is cut before anything is read by its identifier.
	 *
	 * @param array<int, list<array<string, mixed>>> $communicationsByActivity rows of `GetCommunications`
	 * @param list<string> $keys the keys of the answer, {@see self::VIEW_KEYS}
	 * @param bool $isCutByRights whether a client the reader has no right to read is hidden as well
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<int, list<array<string, mixed>>>
	 */
	public function ofActivities(
		array $communicationsByActivity,
		array $keys,
		bool $isCutByRights = false,
		array $namedRecords = [],
	): array
	{
		foreach ($communicationsByActivity as $activityId => $communications)
		{
			$communicationsByActivity[$activityId] = is_array($communications) ? array_values($communications) : [];
		}
		$communicationsByActivity = $this->concealment()->communicationsOfActivities(
			$communicationsByActivity,
			$namedRecords,
		);

		$permissions = $isCutByRights ? \CCrmPerms::GetCurrentUserPermissions() : null;
		$keys = array_flip($keys);
		$result = [];
		foreach ($communicationsByActivity as $activityId => $communications)
		{
			$result[$activityId] = [];
			foreach ($communications as $communication)
			{
				if (empty($communication['IS_HIDDEN']))
				{
					\CCrmActivity::PrepareCommunicationInfo($communication);
					if ($permissions !== null)
					{
						\CCrmActivity::MaskCommunicationForUser($communication, $permissions);
					}
				}

				$result[$activityId][] = self::answerOf($communication, $keys);
			}
		}

		return $result;
	}

	/**
	 * The rows of the activities of a list of the editor, cut by the cut their communications go through next
	 * ({@see self::ofActivities()}): the bindings of the page are read once for the hit.
	 *
	 * @param array<int|string, array<string, mixed>> $rows
	 * @param list<array<string, mixed>> $namedRecords `ENTITY_TYPE_ID` and `ENTITY_ID` the reader named himself
	 * @return array<int|string, array<string, mixed>>
	 */
	public function rowsOfActivities(array $rows, array $namedRecords = []): array
	{
		return $this->concealment()->ofActivities($rows, $namedRecords);
	}

	/**
	 * The answer of the editor about the recipients a record offers (`GET_ENTITY_COMMUNICATIONS`) without the
	 * clients of the record closed to the reader: the company, the contact, the earlier communications with a
	 * client of that type and, with the company closed, the contacts of that company and its name next to a
	 * contact. The record the reader named himself stays.
	 *
	 * @param array<string, mixed> $answer
	 * @return array<string, mixed>
	 */
	public function recipientsOfRecord(array $answer, int $entityTypeId, int $entityId): array
	{
		$tabs = $answer['DATA']['TABS'] ?? null;
		if (!is_array($tabs))
		{
			return $answer;
		}

		$closedClientTypeIds = $this->guard()->closedClientTypeIdsOfRecord($entityTypeId, $entityId, $this->readerId);
		$isCompanyClosed = isset($closedClientTypeIds[\CCrmOwnerType::Company]);
		$record = ['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $entityId];
		// The holders of every tab are read at once: no tab reads the pipelines of its own.
		$holders = [];
		foreach ($tabs as $tab)
		{
			foreach (is_array($tab['items'] ?? null) ? $tab['items'] : [] as $item)
			{
				if (is_array($item))
				{
					$holders[] = self::holderOf($item);
				}
			}
		}
		$this->guard()->readPipelinesOfHolders($holders, $this->readerId);

		foreach ($tabs as $index => $tab)
		{
			$isOfClosedCompany = $isCompanyClosed && ($tab['id'] ?? null) === self::COMPANY_TAB_ID;
			$items = [];
			foreach ($this->offered(is_array($tab['items'] ?? null) ? $tab['items'] : [], [$record]) as $item)
			{
				$typeId = \CCrmOwnerType::ResolveID((string)($item['entityType'] ?? ''));
				$isNamed = $typeId === $entityTypeId && (int)($item['entityId'] ?? 0) === $entityId;
				if (!$isNamed && $isOfClosedCompany)
				{
					continue;
				}

				if ($isCompanyClosed && $typeId === \CCrmOwnerType::Contact && isset($item['entityDescription']))
				{
					$item['entityDescription'] = '';
				}

				$items[] = $item;
			}
			$answer['DATA']['TABS'][$index]['items'] = $items;
		}

		return $answer;
	}

	/**
	 * The recipients in the shape of the editor (`entityType` - the name of the type, `entityId`, and either the
	 * `type` of the address or the `communications` of the record, a `type` in each) without the ones closed to
	 * the reader. Nothing is decided here: the shape is brought to the one rule of a recipient
	 * ({@see LegacyHistoryGuard::closedRecipients()}). A record closed as a client goes whole; a record that
	 * stays loses its addresses of a closed type.
	 *
	 * @param array<int|string, mixed> $items
	 * @param list<array<string, mixed>> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of the records composed for
	 * @param array<int, true> $closedClientTypeIds the types of the clients known to be closed already
	 * @param string $defaultType the type of an address that names none (a recipient of a letter)
	 * @return array<int|string, mixed> the keys are kept
	 */
	public function offered(
		array $items,
		array $records = [],
		array $closedClientTypeIds = [],
		string $defaultType = '',
	): array
	{
		$recipients = [];
		foreach ($items as $index => $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$holder = self::holderOf($item);
			$recipients[$index . '|'] = $holder + ['TYPE' => (string)($item['type'] ?? '') ?: $defaultType];
			foreach (is_array($item['communications'] ?? null) ? $item['communications'] : [] as $key => $address)
			{
				$recipients[$index . '|' . $key] = $holder + [
					'TYPE' => is_array($address) ? (string)($address['type'] ?? '') : '',
				];
			}
		}

		$closed = $this->guard()->closedRecipients($recipients, $records, $this->readerId, $closedClientTypeIds);
		if ($closed === [])
		{
			return $items;
		}

		foreach ($items as $index => $item)
		{
			if (isset($closed[$index . '|']))
			{
				unset($items[$index]);

				continue;
			}

			if (is_array($item) && is_array($item['communications'] ?? null))
			{
				$items[$index]['communications'] = array_values(array_filter(
					$item['communications'],
					static fn ($key): bool => !isset($closed[$index . '|' . $key]),
					ARRAY_FILTER_USE_KEY,
				));
			}
		}

		return $items;
	}

	/**
	 * The record that holds the addresses of an item of the editor.
	 *
	 * @param array<string, mixed> $item `entityType` (the name of the type) and `entityId`
	 * @return array{ENTITY_TYPE_ID: int, ENTITY_ID: int}
	 */
	private static function holderOf(array $item): array
	{
		return [
			'ENTITY_TYPE_ID' => \CCrmOwnerType::ResolveID(mb_strtoupper((string)($item['entityType'] ?? ''))),
			'ENTITY_ID' => (int)($item['entityId'] ?? 0),
		];
	}

	/**
	 * {@see self::offered()} for the participants the selector of the old mobile web offers
	 * (`mobile.crm.comm.selector`): the keys are `<ENTITY TYPE NAME>_<ID>`, each item has its `DESCRIPTION` and
	 * its `COMMUNICATIONS` (`TYPE`, `VALUE`). With the record the selector lists the participants of, a client
	 * closed to the reader in it goes and, with the company closed, so does its name next to a contact, the way
	 * {@see self::recipientsOfRecord()} answers the editor; without a record (what a search found) only the
	 * addresses of a closed type go. A participant left without an address is not listed.
	 *
	 * @param array<string, array<string, mixed>> $items
	 * @param array{ENTITY_TYPE_ID: int, ENTITY_ID: int}|null $record
	 * @return array<string, array<string, mixed>> the keys are kept
	 */
	public function selectorItems(array $items, ?array $record): array
	{
		if ($items === [] || !$this->guard()->mayCloseAnythingTo($this->readerId))
		{
			return $items;
		}

		$shaped = [];
		foreach ($items as $key => $item)
		{
			$separator = (int)strrpos((string)$key, '_');
			$communications = [];
			foreach ((array)($item['COMMUNICATIONS'] ?? []) as $index => $communication)
			{
				$communications[] = ['type' => (string)($communication['TYPE'] ?? ''), 'index' => $index];
			}
			$shaped[$key] = [
				'entityType' => mb_substr((string)$key, 0, $separator),
				'entityId' => (int)mb_substr((string)$key, $separator + 1),
				'type' => '',
				'communications' => $communications,
			];
		}

		$offered = $this->offered($shaped, $record === null ? [] : [$record]);
		$isCompanyClosed = $record !== null && isset(
			$this->guard()->closedClientTypeIdsOfRecord(
				(int)$record['ENTITY_TYPE_ID'],
				(int)$record['ENTITY_ID'],
				$this->readerId,
			)[\CCrmOwnerType::Company]
		);

		$visible = [];
		foreach ($items as $key => $item)
		{
			if (!isset($offered[$key]))
			{
				continue;
			}

			if ($shaped[$key]['communications'] !== [])
			{
				$kept = array_flip(array_column($offered[$key]['communications'], 'index'));
				if ($kept === [])
				{
					continue;
				}
				$item['COMMUNICATIONS'] = array_values(array_intersect_key((array)$item['COMMUNICATIONS'], $kept));
			}

			if ($isCompanyClosed && $shaped[$key]['entityType'] === \CCrmOwnerType::ContactName)
			{
				$item['DESCRIPTION'] = '';
			}

			$visible[$key] = $item;
		}

		return $visible;
	}

	/**
	 * {@see self::offered()} for what a search by an address found: a record left without an address is not
	 * listed, so the search tells nothing about an address of a closed type.
	 *
	 * @param array<int|string, mixed> $items
	 * @return array<int|string, mixed> the keys are kept
	 */
	public function found(array $items): array
	{
		$offered = $this->offered($items);

		return array_filter(
			$offered,
			static fn ($item, $index): bool => !is_array($item)
				|| !empty($item['communications'])
				|| empty($items[$index]['communications'])
			,
			ARRAY_FILTER_USE_BOTH,
		);
	}

	/**
	 * {@see self::offered()} for the rows the window of an activity offers (`ENTITY_TYPE_ID` or `ENTITY_TYPE`,
	 * `ENTITY_ID`, `TYPE`): the clients are the ones of the records the activity is bound to, none of them named.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param list<array<string, mixed>> $bindings `OWNER_TYPE_ID` and `OWNER_ID` of the records
	 * @return list<array<string, mixed>>
	 */
	public function offeredRows(array $rows, array $bindings): array
	{
		if ($rows === [] || !$this->guard()->mayCloseAnythingTo($this->readerId))
		{
			return $rows;
		}

		$closedClientTypeIds = [];
		foreach ([\CCrmOwnerType::Contact, \CCrmOwnerType::Company] as $clientTypeId)
		{
			if ($this->guard()->isClientClosedInSomeBinding($bindings, $clientTypeId, $this->readerId))
			{
				$closedClientTypeIds[$clientTypeId] = true;
			}
		}

		$recipients = [];
		foreach ($rows as $index => $row)
		{
			$recipients[$index] = [
				'ENTITY_TYPE_ID' => (int)(
					$row['ENTITY_TYPE_ID'] ?? \CCrmOwnerType::ResolveID((string)($row['ENTITY_TYPE'] ?? ''))
				),
				'ENTITY_ID' => (int)($row['ENTITY_ID'] ?? 0),
				'TYPE' => (string)($row['TYPE'] ?? ''),
			];
		}

		return array_values(array_diff_key(
			$rows,
			$this->guard()->closedRecipients($recipients, [], $this->readerId, $closedClientTypeIds),
		));
	}

	/**
	 * The recipients a writer sends for an activity, without the ones the server does not take
	 * ({@see self::offered()}): a client closed to the writer in a record the activity is composed for, and an
	 * address of a type closed to him in the record that holds it. An address without a record stays.
	 *
	 * @param array<int|string, mixed> $posted the recipients (`entityType`, `entityId`, `type`)
	 * @param list<array<string, mixed>> $records `ENTITY_TYPE_ID` and `ENTITY_ID` of the records
	 * @param int[] $activityIds the activities the new one continues (a letter answered)
	 * @param string $defaultType the type of an address that names none
	 * @return array<int|string, mixed> the keys are kept
	 */
	public function accepted(array $posted, array $records, array $activityIds = [], string $defaultType = ''): array
	{
		$closedClientTypeIds = [];
		foreach ($this->concealment()->closedClientTypeIdsOfActivities($activityIds) as $typeIds)
		{
			$closedClientTypeIds += $typeIds;
		}

		return $this->offered($posted, $records, $closedClientTypeIds, $defaultType);
	}

	/**
	 * {@see self::accepted()} for a letter: the records are the one the letter is written from, the ones it is
	 * bound to by the writer, the letter it answers and the stored letter it is saved over.
	 *
	 * @param array<int|string, mixed> $posted
	 * @param array<string, mixed> $data the posted form (`ownerType`, `ownerID`, `bindings`, `REPLIED_ID`, `ID`)
	 * @param array<int|string, mixed> $documents the posted `docs`: JSON of `entityType` and `entityId`
	 * @return array<int|string, mixed>
	 */
	public function acceptedOfLetter(array $posted, array $data, array $documents): array
	{
		$records = [[
			'ENTITY_TYPE_ID' => \CCrmOwnerType::ResolveID(mb_strtoupper((string)($data['ownerType'] ?? ''))),
			'ENTITY_ID' => (int)($data['ownerID'] ?? 0),
		]];
		foreach (is_array($data['bindings'] ?? null) ? $data['bindings'] : [] as $binding)
		{
			if (is_array($binding))
			{
				$records[] = [
					'ENTITY_TYPE_ID' => \CCrmOwnerType::ResolveID((string)($binding['entityType'] ?? '')),
					'ENTITY_ID' => (int)($binding['entityId'] ?? 0),
				];
			}
		}
		foreach ($documents as $document)
		{
			$document = is_string($document) ? json_decode($document, true) : $document;
			if (is_array($document))
			{
				$records[] = [
					'ENTITY_TYPE_ID' => self::SELECTOR_TYPE_IDS[(string)($document['entityType'] ?? '')] ?? 0,
					'ENTITY_ID' => (int)($document['entityId'] ?? 0),
				];
			}
		}

		return $this->accepted(
			$posted,
			$records,
			[(int)($data['REPLIED_ID'] ?? 0), (int)($data['ID'] ?? 0)],
			\CCrmFieldMulti::EMAIL,
		);
	}

	/**
	 * @param array<string, mixed> $communication
	 * @param array<string, int> $keys
	 * @return array<string, mixed>
	 */
	private static function answerOf(array $communication, array $keys): array
	{
		$typeId = (int)($communication['ENTITY_TYPE_ID'] ?? 0);
		$answer = [
			'id' => $communication['ID'] ?? null,
			'type' => $communication['TYPE'] ?? '',
			'value' => $communication['VALUE'] ?? '',
			'entityId' => $communication['ENTITY_ID'] ?? 0,
			'entityType' => \CCrmOwnerType::ResolveName($typeId),
			'entityTitle' => $communication['TITLE'] ?? '',
		];
		if (isset($keys['entityUrl']))
		{
			$answer['entityUrl'] = \CCrmOwnerType::GetEntityShowPath($typeId, (int)($communication['ENTITY_ID'] ?? 0));
		}

		return array_intersect_key($answer, $keys);
	}

	private function concealment(): FormActivityConcealment
	{
		return $this->concealment ??= new FormActivityConcealment($this->readerId);
	}

	private function guard(): LegacyHistoryGuard
	{
		return $this->guard ??= new LegacyHistoryGuard();
	}
}
