<?php

namespace Bitrix\Crm\Service\Timeline\Item;

use Bitrix\Crm\ActivityBindingTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Context;
use Bitrix\Crm\Service\Timeline\Item;
use Bitrix\Crm\Timeline\Entity\TimelineBindingTable;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Crm\V2\Public\Service\SystemField\SystemFieldFeature;

/**
 * The reader an entry of the timeline is built for, the way the guard of the system fields is asked about it.
 * An entry of a push is built once, in the hit of the one who changed the record, for everybody who keeps the
 * card open: the user of its context is its author, and its reader is not known.
 *
 * @internal
 */
final class CardReader
{
	/** @var \WeakMap<Item, true>|null the pushed entries that lost a value some of their readers may see */
	private static ?\WeakMap $cutEntries = null;

	private const OF_ACTIVITIES = 'activities';
	private const OF_ENTRIES = 'entries';

	/** The clients of a record: the holders whose pipeline tells which types of their communications are closed. */
	private const CLIENT_TYPE_IDS = [\CCrmOwnerType::Contact, \CCrmOwnerType::Company];

	/**
	 * The records the entries of a card are bound to, by the context the card builds its entries with: the kind
	 * (the planned activities, the entries of the history) => the guard of the page, the records by the
	 * identifier, and the identifiers whose records nobody has read yet.
	 *
	 * @var \WeakMap<Context, array<string, array{
	 *     guard: LegacyHistoryGuard,
	 *     records: array<int, list<array<string, mixed>>>,
	 *     pending: array<int, true>,
	 * }>>|null
	 */
	private static ?\WeakMap $pages = null;

	/**
	 * The same for an entry built outside a page (a push, a single entry read anew), by its model: it lives as
	 * long as the entry, so a guard never answers for another building.
	 *
	 * @var \WeakMap<Model, array{guard: LegacyHistoryGuard, records: array<int, list<array<string, mixed>>>}>|null
	 */
	private static ?\WeakMap $singles = null;

	/**
	 * The holders of the communications of a card (a contact, a company): the types closed in each, and the
	 * holders a page has named and nobody has asked about yet. Kept no longer than the settings they come from.
	 *
	 * @var \WeakMap<Context, array{
	 *     settings: string,
	 *     closed: array<string, array<string, true>>,
	 *     pending: array<string, array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>,
	 * }>|null
	 */
	private static ?\WeakMap $holders = null;

	/**
	 * The cut of the activities the entries of a card name besides their own, one for the card.
	 *
	 * @var \WeakMap<Context, array{settings: string, concealment: FormActivityConcealment}>|null
	 */
	private static ?\WeakMap $concealments = null;

	/** How many pages read their rows now ({@see self::whileReadingPage()}). */
	private static int $pagesBeingRead = 0;

	/**
	 * Keeps with a pushed entry what was noted while it was built, so that the note of one entry is neither taken
	 * by the message of another nor left to it.
	 */
	public static function rememberTheCut(Item $item, bool $isCut): void
	{
		self::$cutEntries ??= new \WeakMap();
		if ($isCut)
		{
			self::$cutEntries[$item] = true;
		}
		else
		{
			unset(self::$cutEntries[$item]);
		}
	}

	public static function isCut(Item $item): bool
	{
		return isset(self::$cutEntries[$item]);
	}

	public static function isUnknown(Context $context): bool
	{
		return $context->getType() === Context::PULL;
	}

	/**
	 * Gives the entries of a page the records their planned activities are bound to, read by the page in one
	 * query, and the guard that knows the pipelines of those records - so that an entry that reads its client
	 * while it is drawn asks nothing by itself.
	 *
	 * @param array<int, list<array<string, mixed>>> $recordsByActivity `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 */
	public static function rememberRecordsOfActivities(
		Context $context,
		LegacyHistoryGuard $guard,
		array $recordsByActivity,
	): void
	{
		self::rememberRecords($context, self::OF_ACTIVITIES, $guard, $recordsByActivity, []);
	}

	/**
	 * The same for the entries of a portion of the history. The records of the entries the page has not read are
	 * read for all of them at once, and only when one of them asks.
	 *
	 * @param array<int, list<array<string, mixed>>> $recordsByEntry the bindings the page has read already
	 * @param list<int> $entryIds every entry of the portion
	 */
	public static function rememberRecordsOfEntries(
		Context $context,
		LegacyHistoryGuard $guard,
		array $recordsByEntry,
		array $entryIds,
	): void
	{
		self::rememberRecords($context, self::OF_ENTRIES, $guard, $recordsByEntry, $entryIds);
	}

	/**
	 * Whether a client of the given entity type is closed to the reader of the entry: its client field is closed
	 * in the record of the card or in any other record the entry (the planned activity) is bound to. The record of
	 * the card itself is no hidden client of its own card.
	 *
	 * @param int $clientId 0 when the entry does not tell which record its client is
	 */
	public static function isClientHidden(
		Context $context,
		?Model $model,
		int $clientTypeId,
		int $clientId = 0,
	): bool
	{
		// An entry that has no model yet is bound to nothing but the record of the card.
		$bound = $model?->isScheduled()
			? self::boundRecords($context, self::OF_ACTIVITIES, (int)$model->getAssociatedEntityId(), $model)
			: self::boundRecords($context, self::OF_ENTRIES, (int)$model?->getId(), $model)
		;
		if ($bound === null)
		{
			return false;
		}

		[$guard, $records] = $bound;
		$card = self::recordOf($context);

		return $guard->isClientClosedInSomeRecord(
			[$card, ...$records],
			$clientTypeId,
			$clientId,
			self::idOf($context),
			[$card],
		);
	}

	/**
	 * The pipeline of a record an entry names besides the record of its card (the deal a compilation of products
	 * made): the page has read the pipelines of such records of all its entries at once, an entry built outside a
	 * page reads its own. A reader not known is asked about every pipeline ({@see self::pipelineOf()}): nothing read.
	 */
	public static function pipelineOfNamedRecord(
		Context $context,
		?Model $model,
		int $entityTypeId,
		int $entityId,
	): ?int
	{
		if (self::isUnknown($context))
		{
			return null;
		}

		$page = isset(self::$pages[$context]) ? (self::$pages[$context][self::OF_ENTRIES] ?? null) : null;
		$entryId = (int)$model?->getId();
		if ($page !== null && (isset($page['records'][$entryId]) || isset($page['pending'][$entryId])))
		{
			return $page['guard']->categoryIdOfRecord($entityTypeId, $entityId);
		}

		return Container::getInstance()->getFactory($entityTypeId)?->getItemCategoryId($entityId);
	}

	/**
	 * The fields of a planned activity an entry has read anew, cut by every record the activity is bound to.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	public static function withoutClosedValuesOfActivity(Context $context, int $activityId, array $activity): array
	{
		$bound = self::boundRecords($context, self::OF_ACTIVITIES, $activityId);
		if ($bound === null)
		{
			return $activity;
		}

		[$guard, $records] = $bound;
		$card = self::recordOf($context);

		return $guard->withoutClosedValuesOfActivityOfRecords(
			$activity,
			[$card, ...$records],
			self::idOf($context),
			[$card],
		);
	}

	/**
	 * An activity an entry names besides its own (the one a document or a task was made from), cut for the
	 * reader of the card. One cut serves every entry of the card: what it has read of the bindings and of the
	 * pipelines is not read again.
	 *
	 * @param array<string, mixed> $activity
	 * @return array<string, mixed>
	 */
	public static function withoutClosedValuesOfNamedActivity(Context $context, array $activity): array
	{
		self::$concealments ??= new \WeakMap();
		$settings = self::stateOfSettings();
		$kept = isset(self::$concealments[$context]) ? self::$concealments[$context] : null;
		if ($kept === null || $kept['settings'] !== $settings)
		{
			$kept = ['settings' => $settings, 'concealment' => new FormActivityConcealment(self::idOf($context))];
			self::$concealments[$context] = $kept;
		}

		return $kept['concealment']->ofActivity($activity);
	}

	/**
	 * Runs the reading of the rows of a page. What the rows are cut by is known to the page only after they are
	 * read - the records the entries are bound to, read for all of them at once - so a value a row would be cut
	 * of by a query of its own is left to the page, which cuts it afterwards
	 * ({@see self::withoutNumberOfHiddenClient()}).
	 *
	 * @template TResult
	 * @param \Closure(): TResult $read
	 * @return TResult
	 */
	public static function whileReadingPage(\Closure $read): mixed
	{
		self::$pagesBeingRead++;
		try
		{
			return $read();
		}
		finally
		{
			self::$pagesBeingRead--;
		}
	}

	public static function isPageBeingRead(): bool
	{
		return self::$pagesBeingRead > 0;
	}

	/**
	 * An entry about a notification carries the row of its message, and the row names the phone it went to - a
	 * value of the client of the activity. The page calls this after its guard has cut the entry by the records
	 * it is bound to: the number goes when the client of the entry is hidden. An entry that tells no client
	 * loses the number whenever a client of some type is closed in one of the records.
	 *
	 * @param array<string, mixed> $entry the entry as the guard of the page has cut it
	 * @param list<array<string, mixed>> $records the records the entry is bound to, the one of the card among them
	 * @return array<string, mixed>
	 */
	public static function withoutNumberOfHiddenClient(
		Context $context,
		LegacyHistoryGuard $guard,
		array $entry,
		array $records,
	): array
	{
		$activity = $entry['ASSOCIATED_ENTITY'] ?? null;
		$message = is_array($activity) ? ($activity['MESSAGE_INFO']['MESSAGE'] ?? null) : null;
		if (!is_array($message) || (string)($message['PHONE_NUMBER'] ?? '') === '')
		{
			return $entry;
		}

		$communication = $activity['COMMUNICATION'] ?? null;
		$isHidden = is_array($communication) && $communication !== []
			? !empty($communication['IS_HIDDEN'])
			: self::isSomeClientClosed($guard, $records, self::idOf($context))
		;
		if ($isHidden)
		{
			$entry['ASSOCIATED_ENTITY']['MESSAGE_INFO']['MESSAGE']['PHONE_NUMBER'] = '';
			self::noteValueLeftOut($context);
		}

		return $entry;
	}

	/**
	 * @param list<array<string, mixed>> $records
	 */
	private static function isSomeClientClosed(LegacyHistoryGuard $guard, array $records, int $readerId): bool
	{
		foreach (self::CLIENT_TYPE_IDS as $clientTypeId)
		{
			if ($guard->isClientClosedInSomeRecord($records, $clientTypeId, 0, $readerId))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The records the activities are bound to, read in one query: the one reading of the bindings the timeline
	 * and the form of an activity are cut by.
	 *
	 * @param array<int|string, mixed> $activityIds
	 * @return array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>> by the identifier of the activity
	 */
	public static function recordsOfActivities(array $activityIds): array
	{
		return self::readRecords(self::OF_ACTIVITIES, self::idsOf($activityIds));
	}

	/**
	 * The same for the entries of the history.
	 *
	 * @param array<int|string, mixed> $entryIds
	 * @return array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>> by the identifier of the entry
	 */
	public static function recordsOfEntries(array $entryIds): array
	{
		return self::readRecords(self::OF_ENTRIES, self::idsOf($entryIds));
	}

	/**
	 * @param array<int|string, mixed> $ids
	 * @return list<int>
	 */
	private static function idsOf(array $ids): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn (int $id): bool => $id > 0,
		)));
	}

	/** What the answers remembered for a card are derived from: the settings and the state of the switch. */
	private static function stateOfSettings(): string
	{
		return AvailabilityService::memoryGeneration()
			. '|' . ((new SystemFieldFeature())->isAvailabilityEnabled() ? 'Y' : 'N')
		;
	}

	/**
	 * @param array<int, list<array<string, mixed>>> $records
	 * @param list<int> $pendingIds
	 */
	private static function rememberRecords(
		Context $context,
		string $kind,
		LegacyHistoryGuard $guard,
		array $records,
		array $pendingIds,
	): void
	{
		self::$pages ??= new \WeakMap();
		$pages = isset(self::$pages[$context]) ? self::$pages[$context] : [];
		$page = $pages[$kind] ?? null;
		if ($page === null || $page['guard'] !== $guard)
		{
			// Another page: the guard of the former one knows the pipelines of its own records only.
			$page = ['guard' => $guard, 'records' => [], 'pending' => []];
		}

		$page['records'] = $records + $page['records'];
		$page['pending'] = array_diff_key(
			$page['pending'] + array_fill_keys(array_map('intval', $pendingIds), true),
			$page['records'],
		);
		$pages[$kind] = $page;
		self::$pages[$context] = $pages;
	}

	/**
	 * The guard of the page and the records an entry (a planned activity) is bound to. The records nobody has
	 * read yet are read in one query for every entry of the page that waits, their pipelines - in one query per
	 * entity type. An entry built outside a page (a push, a single entry read anew) reads its own.
	 *
	 * @return array{0: LegacyHistoryGuard, 1: list<array<string, mixed>>}|null null when nothing may be closed
	 */
	private static function boundRecords(Context $context, string $kind, int $id, ?Model $model = null): ?array
	{
		self::$pages ??= new \WeakMap();
		self::$singles ??= new \WeakMap();
		$pages = isset(self::$pages[$context]) ? self::$pages[$context] : [];
		$page = $pages[$kind] ?? null;
		$isOfPage = $page !== null && (isset($page['records'][$id]) || isset($page['pending'][$id]));
		if (!$isOfPage)
		{
			$page = $model !== null && isset(self::$singles[$model])
				? self::$singles[$model]
				: ['guard' => new LegacyHistoryGuard(), 'records' => []]
			;
		}

		$guard = $page['guard'];
		$readerId = self::idOf($context);
		if (!$guard->mayCloseAnythingTo($readerId))
		{
			return null;
		}

		if (!isset($page['records'][$id]))
		{
			$ids = array_keys(($page['pending'] ?? []) + ($id > 0 ? [$id => true] : []));
			$page['records'] = self::readRecords($kind, $ids) + array_fill_keys($ids, []) + $page['records'];
			if (!self::isUnknown($context))
			{
				$guard->rememberPipeline(
					$context->getEntityTypeId(),
					$context->getEntityId(),
					$context->getEntityCategoryId(),
				);
			}
			$guard->readPipelinesOfRecords(array_merge([], ...array_values($page['records'])), $readerId);
			if ($isOfPage)
			{
				$page['pending'] = [];
				$pages[$kind] = $page;
				self::$pages[$context] = $pages;
			}
			elseif ($model !== null)
			{
				self::$singles[$model] = $page;
			}
		}

		return [$guard, $page['records'][$id] ?? []];
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>>
	 */
	private static function readRecords(string $kind, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}

		$records = [];
		if ($kind === self::OF_ACTIVITIES)
		{
			$rows = ActivityBindingTable::query()
				->setSelect(['ACTIVITY_ID', 'OWNER_TYPE_ID', 'OWNER_ID'])
				->whereIn('ACTIVITY_ID', $ids)
				->fetchAll()
			;
			foreach ($rows as $row)
			{
				$records[(int)$row['ACTIVITY_ID']][] = [
					'ENTITY_TYPE_ID' => (int)$row['OWNER_TYPE_ID'],
					'ENTITY_ID' => (int)$row['OWNER_ID'],
				];
			}

			return $records;
		}

		$rows = TimelineBindingTable::query()
			->setSelect(['OWNER_ID', 'ENTITY_TYPE_ID', 'ENTITY_ID'])
			->whereIn('OWNER_ID', $ids)
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$records[(int)$row['OWNER_ID']][] = [
				'ENTITY_TYPE_ID' => (int)$row['ENTITY_TYPE_ID'],
				'ENTITY_ID' => (int)$row['ENTITY_ID'],
			];
		}

		return $records;
	}

	/**
	 * @return array{ENTITY_TYPE_ID: int, ENTITY_ID: int}
	 */
	private static function recordOf(Context $context): array
	{
		return ['ENTITY_TYPE_ID' => $context->getEntityTypeId(), 'ENTITY_ID' => $context->getEntityId()];
	}

	public static function idOf(Context $context): int
	{
		return self::isUnknown($context) ? LegacyHistoryGuard::READER_UNKNOWN : $context->getUserId();
	}

	/**
	 * The pipeline a field of a record is asked in. A reader not known is asked about every pipeline of the entity
	 * type, which closes at least as much.
	 */
	public static function pipelineOf(Context $context, ?int $categoryId): ?int
	{
		return self::isUnknown($context) ? null : $categoryId;
	}

	/**
	 * The types of the communications of a client (a contact, a company) closed to the reader of the entry, for
	 * the entries that list the phones and the addresses of the client by a query of their own.
	 *
	 * @return array<string, true>
	 */
	public static function closedCommunicationTypeIds(Context $context, int $clientTypeId, int $clientId): array
	{
		$readerId = self::idOf($context);
		$guard = new LegacyHistoryGuard();
		// Asked before anything is read: an administrator, a switched off portal, a portal without rules pay nothing.
		$mayClose = $guard->mayCloseAnythingTo($readerId);
		if (!$mayClose)
		{
			return [];
		}

		if ($clientId <= 0 || !in_array($clientTypeId, self::CLIENT_TYPE_IDS, true))
		{
			// No pipeline to read: the union over the pipelines of the entity type.
			return (new LegacyRowConcealment())->closedMultifieldTypeIds($clientTypeId, null, $readerId);
		}

		$key = $clientTypeId . '|' . $clientId;
		$page = self::holdersOf($context);
		if (!isset($page['closed'][$key]))
		{
			// The pipelines of every holder the page has named are read with the one asked about, at once.
			$asked = $page['pending'] + [$key => ['ENTITY_TYPE_ID' => $clientTypeId, 'ENTITY_ID' => $clientId]];
			$closed = $guard->closedCommunicationTypesOfHolders(array_values($asked), $readerId);
			foreach (array_keys($asked) as $askedKey)
			{
				$page['closed'][$askedKey] = $closed[$askedKey] ?? [];
			}
			$page['pending'] = [];
			self::$holders[$context] = $page;
		}

		return $page['closed'][$key];
	}

	/**
	 * Gives the entries of a page the holders of the communications the page shows, so that the block of a
	 * client that asks about one of them has the pipelines of all of them read in one query. Reads nothing.
	 *
	 * @param array<int|string, mixed> $holders `ENTITY_TYPE_ID` and `ENTITY_ID` of each
	 */
	public static function rememberHoldersOfCommunications(Context $context, array $holders): void
	{
		$page = self::holdersOf($context);
		foreach ($holders as $holder)
		{
			$typeId = is_array($holder) ? (int)($holder['ENTITY_TYPE_ID'] ?? 0) : 0;
			$id = is_array($holder) ? (int)($holder['ENTITY_ID'] ?? 0) : 0;
			$key = $typeId . '|' . $id;
			if ($id > 0 && in_array($typeId, self::CLIENT_TYPE_IDS, true) && !isset($page['closed'][$key]))
			{
				$page['pending'][$key] = ['ENTITY_TYPE_ID' => $typeId, 'ENTITY_ID' => $id];
			}
		}
		self::$holders[$context] = $page;
	}

	/**
	 * @return array{
	 *     settings: string,
	 *     closed: array<string, array<string, true>>,
	 *     pending: array<string, array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>,
	 * }
	 */
	private static function holdersOf(Context $context): array
	{
		self::$holders ??= new \WeakMap();
		$settings = self::stateOfSettings();
		$page = isset(self::$holders[$context]) ? self::$holders[$context] : null;

		return $page !== null && $page['settings'] === $settings
			? $page
			: ['settings' => $settings, 'closed' => [], 'pending' => []]
		;
	}

	/**
	 * Called by an entry that left out a value of a field closed to its reader by a check of its own: a pushed
	 * entry that lost a value is read anew by every card, the way the guard notes it for its own cuts.
	 */
	public static function noteValueLeftOut(Context $context): void
	{
		if (self::isUnknown($context))
		{
			LegacyRowConcealment::noteClosedToEverybody();
		}
	}
}
