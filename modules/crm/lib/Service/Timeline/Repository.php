<?php

namespace Bitrix\Crm\Service\Timeline;

use Bitrix\Crm\Activity\Provider;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Timeline\Item\CardReader;
use Bitrix\Crm\Service\Timeline\Item\Compatible\Wait;
use Bitrix\Crm\Service\Timeline\Repository\IgnoredItemsRules;
use Bitrix\Crm\Service\Timeline\Repository\Query;
use Bitrix\Crm\Service\Timeline\Repository\Result;
use Bitrix\Crm\Timeline\Entity\NoteTable;
use Bitrix\Crm\Timeline\Entity\Repository\RestAppLayoutBlocksRepository;
use Bitrix\Crm\Timeline\Entity\RestAppLayoutBlocksTable;
use Bitrix\Crm\Timeline\Entity\TimelineBindingTable;
use Bitrix\Crm\Timeline\Entity\TimelineTable;
use Bitrix\Crm\Timeline\EntityController;
use Bitrix\Crm\Timeline\ProductCompilationType;
use Bitrix\Crm\Timeline\TimelineManager;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Crm\Timeline\LogMessageType;
use Bitrix\Crm\UI\Filter\EntityHandler;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\Type\DateTime;

class Repository
{
	/**
	 * The portions one page of the history reads at most. The entries closed to the reader are cut after a portion
	 * is read, so a long run of them would have the page read the whole tail of the history; a page cut short
	 * keeps the offset of the last row read, and the next request goes on from it.
	 */
	public const MAX_HISTORY_PAGE_PASSES = 5;

	protected Context $context;

	/** The events about a field closed to the reader leave a page of the history; one guard serves one page. */
	private ?LegacyHistoryGuard $historyGuard = null;

	public function __construct(Context $context)
	{
		$this->context = $context;
	}

	/**
	 * @return Result
	 */
	public function getScheduledItems(?Query $queryParams = null): Result
	{
		$filter = $queryParams ? $queryParams->getFilter() : [];
		$filter = array_merge($filter, [
			'CHECK_PERMISSIONS' => 'N',
			'COMPLETED' => 'N',
			'BINDINGS' => [
				[
					'OWNER_TYPE_ID' => $this->context->getEntityTypeId(),
					'OWNER_ID' => $this->context->getEntityId(),
				],
			],
		]);
		if (!$this->context->canReadEntity())
		{
			return new Result();
		}

		$items = [];
		$activityIds = $this->getActivityIds($filter);
		if (!empty($activityIds))
		{
			$dbResult = \CCrmActivity::GetList(
				[],
				[
					'@ID' => $activityIds,
					'CHECK_PERMISSIONS' => 'N',
				],
				false,
				false,
				[
					'ID',
					'OWNER_ID',
					'OWNER_TYPE_ID',
					'TYPE_ID',
					'PROVIDER_ID',
					'PROVIDER_TYPE_ID',
					'ASSOCIATED_ENTITY_ID',
					'CALENDAR_EVENT_ID',
					'DIRECTION',
					'SUBJECT',
					'STATUS',
					'DESCRIPTION',
					'DESCRIPTION_TYPE',
					'CREATED',
					'DEADLINE',
					'RESPONSIBLE_ID',
					'AUTHOR_ID',
					'PROVIDER_PARAMS',
					'PROVIDER_DATA',
					'SETTINGS',
					'RESULT_MARK',
					'ORIGIN_ID',
					'LAST_UPDATED',
					'START_TIME',
					'END_TIME',
					'STORAGE_TYPE_ID',
					'STORAGE_ELEMENT_IDS',
					'IS_INCOMING_CHANNEL',
					'LIGHT_COUNTER_AT',
				]
			);
			$activities = [];
			while ($fields = $dbResult->Fetch())
			{
				$activities[$fields['ID']] = $fields;
			}

			foreach ($activityIds as $activityId)
			{
				if (!isset($activities[$activityId]))
				{
					continue;
				}
				$items[$activityId] = $activities[$activityId];
			}
		}

		EntityController::loadCommunicationsAndMultifields(
			$items,
			$this->context->getUserPermissions()->getCrmPermissions()
		);

		$items = NoteTable::loadForItems($items, NoteTable::NOTE_TYPE_ACTIVITY);
		$items = (new RestAppLayoutBlocksRepository())->loadForItems($items, RestAppLayoutBlocksTable::ACTIVITY_ITEM_TYPE);

		$items = array_values($items);
		$this->preloadOriginBindings($items, true);

		// An activity is cut by every record it is bound to, the way its entry is cut everywhere else.
		$guard = new LegacyHistoryGuard();
		$card = $this->recordOfCard();
		$boundRecords = $guard->mayCloseAnythingTo($this->context->getUserId())
			? CardReader::recordsOfActivities(array_column($items, 'ID'))
			: null
		;
		$holders = self::communicationsOf($items);
		if ($boundRecords !== null)
		{
			$this->readPipelinesOfPage($guard, $boundRecords);
			// An entry that reads its client while it is drawn is cut by the same records, and reads none.
			CardReader::rememberRecordsOfActivities(
				$this->context,
				$guard,
				$boundRecords + array_fill_keys(array_map('intval', array_column($items, 'ID')), []),
			);
			CardReader::rememberHoldersOfCommunications($this->context, $holders);
		}
		$guard->readCommunicationTypesOfHolders($holders, $this->context->getUserId());

		foreach ($items as $key => $item)
		{
			$item = $boundRecords === null
				? $guard->withoutClosedValuesOfActivity(
					$item,
					$this->context->getEntityTypeId(),
					$this->context->getEntityCategoryId(),
					$this->context->getUserId(),
				)
				: $guard->withoutClosedValuesOfActivityOfRecords(
					$item,
					[$card, ...($boundRecords[(int)$item['ID']] ?? [])],
					$this->context->getUserId(),
					[$card],
				)
			;
			$items[$key] = Container::getInstance()->getTimelineScheduledItemFactory()::createItem($this->context, $item);
		}

		$fields = \Bitrix\Crm\Pseudoactivity\WaitEntry::getRecentByOwner(
			$this->context->getEntityTypeId(),
			$this->context->getEntityId()
		);
		if (is_array($fields))
		{
			$items[] = new Wait(
				$this->context,
				(new Item\Compatible\Model())
					->setData($fields)
					->setId('WAIT_' . $fields['ID'])
					->setIsScheduled(true)
			);
		}
		$this->sortItems($items);

		return (new Result())
			->setItems($items)
		;
	}

	public function getHistoryItemsPage(Query $queryParams): Result
	{
		$items = [];
		$rawPositions = [];
		$offsetTime = $queryParams->getOffsetTime();
		$offsetId = $queryParams->getOffsetId();
		$nextOffsetTime = null;
		$nextOffsetId = 0;
		$this->historyGuard = new LegacyHistoryGuard();
		$passes = 0;

		do
		{
			$passes++;

			if ($nextOffsetTime !== null)
			{
				$offsetTime = $nextOffsetTime;
			}

			if ($nextOffsetId > 0)
			{
				$offsetId = $nextOffsetId;
			}

			$items = array_merge(
				$items,
				$this->loadHistoryItems(
					$offsetTime,
					$nextOffsetTime,
					$offsetId,
					$nextOffsetId,
					[
						'limit' => $queryParams->getLimit(),
						'filter' => $queryParams->getFilter(),
						'onlyFixed' => $queryParams->isSearchForFixedItems(),
						'additionalFilter' => $queryParams->getAdditionalFilter(),
					],
					$rawPositions,
				)
			);
		}
		while (
			count($items) < $queryParams->getLimit()
			&& $nextOffsetTime !== null
			&& $passes < self::MAX_HISTORY_PAGE_PASSES
		);

		return (new Result())
			->setData(['rawPositions' => $rawPositions])
			->setItems($items)
			->setOffsetId($nextOffsetId)
			->setOffsetTime($nextOffsetTime)
		;
	}

	public function getNavigationCandidatesPage(Query $queryParams): Result
	{
		$result = $this->getHistoryItemsPage($queryParams);
		$result->setItems(
			(new Navigation\Visibility\ItemProjector($this->context))->project($result->getItems())
		);

		return $result;
	}

	/**
	 * @return Item[]
	 */
	private function loadHistoryItems(
		?DateTime $offsetTime,
		?DateTime &$nextOffsetTime,
		int $offsetId,
		int &$nextOffsetId,
		array $params = [],
		array &$rawPositions = [],
	): array
	{
		$onlyFixed = isset($params['onlyFixed']) && $params['onlyFixed'] == true;
		$limit = (int)($params['limit'] ?? 0);
		$filter = (array)($params['filter'] ?? []);
		$additionalFilter = $params['additionalFilter'] ?? null;

		$items = $this->readHistoryRows($limit, $filter, $offsetTime, $offsetId, $onlyFixed, $additionalFilter);
		$isEndOfHistory = false;
		$items = $this->readOnToAnOpenTime($items, $limit, $filter, $onlyFixed, $isEndOfHistory, $additionalFilter);

		// Every row read is a position of the navigation, the ones cut below as well: it goes on past them.
		foreach ($items as $item)
		{
			$rawPositions[(int)$item['ID']] = [
				'created' => $item['CREATED'],
				'categoryId' => $item['TYPE_CATEGORY_ID'] ?? null,
				'className' => $item['ASSOCIATED_ENTITY_CLASS_NAME'] ?? '',
			];
		}

		$nextOffsetTime = null;
		if (!empty($items) && !$isEndOfHistory)
		{
			$item = $items[count($items) - 1];
			if (isset($item['CREATED']) && $item['CREATED'] instanceof DateTime)
			{
				$nextOffsetTime = $item['CREATED'];
				$nextOffsetId = (int)$item['ID'];
			}
		}

		// After the offset of the next page is taken: the page goes on from the last row read, closed or not,
		// and the loop of the page reads on until the page is full of what the reader may see or its passes run out.
		$createdById = array_column($items, 'CREATED', 'ID');
		$items = $this->withoutEventsOfClosedFields($items, $filter);
		$items = $this->withPlacesOfEntriesWithoutTime($items, $createdById, $offsetTime);

		$itemIDs = array_column($items, 'ID');
		$itemsMap = array_combine($itemIDs, $items);

		/*
		 * @todo reorganize TimelineManager::prepareDisplayData and do not use it here
		 */
		$prepare = function () use (&$itemsMap): void {
			TimelineManager::prepareDisplayData(
				$itemsMap,
				0,
				null,
				true,
				['type' => $this->context->getType()]
			);
		};
		// What a row would be cut of by a query of its own, the page cuts below by the records it reads at once.
		$this->historyGuard !== null ? CardReader::whileReadingPage($prepare) : $prepare();

		$itemsMap = array_values($itemsMap);
		$this->preloadOriginBindings($itemsMap, false);

		$card = $this->recordOfCard();
		$boundRecords = $this->recordsOfActivityEntries($itemsMap);
		if ($this->historyGuard !== null)
		{
			// An entry that reads its client while it is drawn is cut by every record it is bound to as well: the
			// records the page has not read are read for the whole portion at once, when such an entry asks.
			CardReader::rememberRecordsOfEntries(
				$this->context,
				$this->historyGuard,
				$boundRecords,
				array_map('intval', array_column($itemsMap, 'ID')),
			);
			// The records that hold the values of the communications of the portion are read at once as well.
			$holders = self::communicationsOf(array_column($itemsMap, 'ASSOCIATED_ENTITY'));
			$this->historyGuard->readCommunicationTypesOfHolders($holders, $this->context->getUserId());
			CardReader::rememberHoldersOfCommunications($this->context, $holders);
		}
		foreach ($itemsMap as $key => $item)
		{
			if ($this->historyGuard !== null && is_array($item))
			{
				// An entry about an activity is cut by every record it is bound to, as it is outside a card.
				$item = isset($boundRecords[(int)$item['ID']])
					? $this->historyGuard->withoutClosedDisplayValuesOfBoundEntry(
						$item,
						[$card, ...$boundRecords[(int)$item['ID']]],
						$this->context->getUserId(),
						[$card],
					)
					: $this->historyGuard->withoutClosedDisplayValues(
						$item,
						$this->context->getEntityTypeId(),
						$this->context->getEntityCategoryId(),
						$this->context->getUserId(),
					)
				;
				if (isset($boundRecords[(int)$item['ID']]))
				{
					// The number a notification went to is a value of the client the cut above has just hidden.
					$item = CardReader::withoutNumberOfHiddenClient(
						$this->context,
						$this->historyGuard,
						$item,
						[$card, ...$boundRecords[(int)$item['ID']]],
					);
				}
			}
			$itemsMap[$key] = Container::getInstance()->getTimelineHistoryItemFactory()::createItem($this->context, $item);
		}

		return $itemsMap;
	}

	/**
	 * A portion of the rows of the history as the storage gives them, from the offset on.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function readHistoryRows(
		int $limit,
		array $filter,
		?DateTime $offsetTime,
		int $offsetId,
		bool $onlyFixed,
		?\Bitrix\Main\ORM\Query\Filter\ConditionTree $additionalFilter = null,
	): array
	{
		$isOffsetExist = isset($offsetTime) && $offsetId > 0;

		// The fixed items panel filters by bind.IS_FIXED which is not covered
		// by IX_B_CRM_TIMELINE_BIND_3, so the optimized path would scan the
		// whole entity history. The legacy path narrows binds by
		// IX_B_CRM_TIMELINE_BIND_2 (ENTITY_ID, ENTITY_TYPE_ID, IS_FIXED) and
		// the result set is tiny, so it stays fast there.
		$opt = !$onlyFixed && $this->isOptimizable($filter);

		if ($opt)
		{
			$query = $this->prepareLoadHistoryQuery(
				$limit, false, null, $filter, $offsetTime, $offsetId, true, $onlyFixed, $additionalFilter,
			);
			$items = $this->fetchHistoryItems($offsetId, $query);

			$fetchDiff = $limit - count($items);
			if ($fetchDiff > 0 && $isOffsetExist)
			{
				$query = $this->prepareLoadHistoryQuery(
					$fetchDiff, true, null, $filter, $offsetTime, $offsetId, true, $onlyFixed, $additionalFilter,
				);
				$extraItems = $this->fetchHistoryItems($offsetId, $query);
				$items = array_merge($items, $extraItems);
			}
		}
		else
		{
			$bindingQuery = $this->prepareLoadHistoryBindingQuery($onlyFixed);
			$query = $this->prepareLoadHistoryQuery(
				$limit, false, $bindingQuery, $filter, $offsetTime, $offsetId, false, false, $additionalFilter,
			);
			$items = $this->fetchHistoryItems($offsetId, $query);

			$fetchDiff = $limit - count($items);
			if ($fetchDiff > 0 && $isOffsetExist)
			{
				$query = $this->prepareLoadHistoryQuery(
					$fetchDiff, true, $bindingQuery, $filter, $offsetTime, $offsetId, false, false, $additionalFilter,
				);
				$extraItems = $this->fetchHistoryItems($offsetId, $query);
				$items = array_merge($items, $extraItems);
			}
		}

		return $items;
	}

	/**
	 * The time of the last row read is the offset of the next page, and the page hands it over. A portion that
	 * ends with an entry whose time is closed to the reader is read on until it ends with an entry whose time is
	 * open - shown by this very page, so its time tells nothing more - or until the history ends.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function readOnToAnOpenTime(
		array $rows,
		int $limit,
		array $filter,
		bool $onlyFixed,
		bool &$isEnd,
		?\Bitrix\Main\ORM\Query\Filter\ConditionTree $additionalFilter = null,
	): array
	{
		$isEnd = false;
		for ($pass = 0; $pass < self::MAX_HISTORY_PAGE_PASSES; $pass++)
		{
			$last = $rows === [] ? null : $rows[count($rows) - 1];
			if ($last === null || !$this->isTimeOfEntryClosed($last))
			{
				break;
			}

			$next = $this->readHistoryRows(
				$limit,
				$filter,
				$last['CREATED'],
				(int)$last['ID'],
				$onlyFixed,
				$additionalFilter,
			);
			if ($next === [])
			{
				$isEnd = true;

				break;
			}

			foreach ($next as $row)
			{
				$rows[] = $row;
				if (!$this->isTimeOfEntryClosed($row))
				{
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $row a row of the history as the storage gives it
	 */
	private function isTimeOfEntryClosed(array $row): bool
	{
		if (
			$this->historyGuard === null
			|| (int)($row['TYPE_ID'] ?? 0) !== TimelineType::CREATION
			|| !(($row['CREATED'] ?? null) instanceof DateTime)
		)
		{
			return false;
		}

		$cut = $this->historyGuard->withoutClosedSnapshots(
			$row,
			$this->context->getEntityTypeId(),
			$this->context->getEntityCategoryId(),
			$this->context->getUserId(),
		);

		return $cut['CREATED'] === null;
	}

	/**
	 * The entries about a change of a field closed to the reader leave the page; the entries about an event stay
	 * without the values of such fields they keep. An entry that lost its author or its time is no answer to a
	 * filter by the author or by the time: it leaves a page filtered so.
	 *
	 * @param list<array<string, mixed>> $items
	 * @param array<string, mixed> $filter the filter of the page
	 * @return list<array<string, mixed>>
	 */
	private function withoutEventsOfClosedFields(array $items, array $filter = []): array
	{
		if ($items === [] || $this->historyGuard === null)
		{
			return $items;
		}

		$ownerTypeId = $this->context->getEntityTypeId();
		$ownerCategoryId = $this->context->getEntityCategoryId();
		$readerId = $this->context->getUserId();
		$isByAuthor = EntityHandler::findFieldOperation('AUTHOR_ID', $filter) !== null;
		$isByTime = EntityHandler::findAllFieldOperations('CREATED', $filter) !== []
			|| isset($filter['CREATED_from'])
			|| isset($filter['CREATED_to'])
		;
		// The records the conversions and the compilations of the page made are read in one query per entity type,
		// never per entry.
		$this->historyGuard->readPipelinesOfRecords(
			[
				...LegacyHistoryGuard::recordsCreatedByConversions($items),
				...self::dealsCreatedByCompilations($items),
			],
			$readerId,
		);

		$shown = [];
		foreach ($items as $item)
		{
			if ($this->historyGuard->isTimelineEntryClosed($item, $ownerTypeId, $ownerCategoryId, $readerId))
			{
				continue;
			}

			$cut = $this->historyGuard->withoutClosedSnapshots($item, $ownerTypeId, $ownerCategoryId, $readerId);
			if (
				($isByAuthor && ($cut['AUTHOR_ID'] ?? null) !== ($item['AUTHOR_ID'] ?? null))
				|| ($isByTime && ($cut['CREATED'] ?? null) !== ($item['CREATED'] ?? null))
			)
			{
				continue;
			}

			$shown[] = $cut;
		}

		return $shown;
	}

	/**
	 * The deals the compilations of products of a page made: an entry about such a deal shows its values by its
	 * pipeline ({@see \Bitrix\Crm\Service\Timeline\Item\LogMessage\ProductCompilationNewDealCreated}).
	 *
	 * @param list<array<string, mixed>> $items
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private static function dealsCreatedByCompilations(array $items): array
	{
		$deals = [];
		foreach ($items as $item)
		{
			$settings = is_array($item['SETTINGS'] ?? null) ? $item['SETTINGS'] : [];
			$newDealId = (int)($settings['NEW_DEAL_ID'] ?? 0);
			if (
				$newDealId > 0
				&& (int)($item['TYPE_ID'] ?? 0) === TimelineType::PRODUCT_COMPILATION
				&& (int)($item['TYPE_CATEGORY_ID'] ?? 0) === ProductCompilationType::NEW_DEAL_CREATED
			)
			{
				$deals[] = ['ENTITY_TYPE_ID' => \CCrmOwnerType::Deal, 'ENTITY_ID' => $newDealId];
			}
		}

		return $deals;
	}

	/**
	 * An entry whose time is closed to the reader stays where it is, and the page has to place it in the stream:
	 * at the time of the nearest newer entry the reader is shown - a time he sees anyway.
	 *
	 * @param list<array<string, mixed>> $shown the rows the page shows, the newest first
	 * @param array<int|string, mixed> $createdById the times of the rows as the storage gave them
	 * @param DateTime|null $offsetTime the time the portion goes on from
	 * @return list<array<string, mixed>>
	 */
	private function withPlacesOfEntriesWithoutTime(array $shown, array $createdById, ?DateTime $offsetTime): array
	{
		$place = $offsetTime;
		foreach ($shown as $key => $item)
		{
			if (($item['CREATED'] ?? null) instanceof DateTime)
			{
				$place = $item['CREATED'];
			}
			elseif (array_key_exists('CREATED', $item))
			{
				$created = $createdById[$item['ID']] ?? null;
				if ($place === null && $created instanceof DateTime)
				{
					$place = $this->timeOfNearestNewerEntry($created, (int)$item['ID']);
				}
				$place ??= new DateTime();
				$shown[$key]['PLACE_CREATED'] = $place;
			}
		}

		return $shown;
	}

	/**
	 * The time of the nearest entry of the card newer than the given one, among the entries that are shown with
	 * their time to everybody who reads the card: a change of a field and a creation of a record may be not.
	 */
	private function timeOfNearestNewerEntry(DateTime $created, int $entryId): ?DateTime
	{
		$newer = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->where('CREATED', '>', $created)
			->where((new ConditionTree())->where('CREATED', $created)->where('ID', '>', $entryId))
		;
		$row = TimelineTable::query()
			->setSelect(['CREATED'])
			->registerRuntimeField(
				'',
				new ReferenceField(
					'bind',
					TimelineBindingTable::getEntity(),
					['=this.ID' => 'ref.OWNER_ID'],
					['join_type' => 'INNER'],
				),
			)
			->where('bind.ENTITY_TYPE_ID', $this->context->getEntityTypeId())
			->where('bind.ENTITY_ID', $this->context->getEntityId())
			->whereNotIn('TYPE_ID', [TimelineType::MODIFICATION, TimelineType::CREATION])
			->where($newer)
			->setOrder(['CREATED' => 'ASC', 'ID' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) && $row['CREATED'] instanceof DateTime ? $row['CREATED'] : null;
	}

	/**
	 * The communications the activities name - the holders of the values a page is cut by.
	 *
	 * @param array<int|string, mixed> $activities
	 * @return list<array<string, mixed>>
	 */
	private static function communicationsOf(array $activities): array
	{
		$communications = [];
		foreach ($activities as $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}

			$named = [$activity['COMMUNICATION'] ?? null, ...(array)($activity['COMMUNICATIONS'] ?? [])];
			foreach ($named as $communication)
			{
				if (is_array($communication))
				{
					$communications[] = $communication;
				}
			}
		}

		return $communications;
	}

	/**
	 * @return array{ENTITY_TYPE_ID: int, ENTITY_ID: int}
	 */
	private function recordOfCard(): array
	{
		return [
			'ENTITY_TYPE_ID' => $this->context->getEntityTypeId(),
			'ENTITY_ID' => $this->context->getEntityId(),
		];
	}

	/**
	 * The records the entries about activities of a portion of the history are bound to, read in one query;
	 * nothing is read when nothing may be closed to the reader or the portion has no such entry.
	 *
	 * @param list<mixed> $items
	 * @return array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>> by the identifier of the entry
	 */
	private function recordsOfActivityEntries(array $items): array
	{
		$entryIds = [];
		foreach ($items as $item)
		{
			if (
				is_array($item)
				&& (int)($item['ASSOCIATED_ENTITY_TYPE_ID'] ?? 0) === \CCrmOwnerType::Activity
				&& is_array($item['ASSOCIATED_ENTITY'] ?? null)
			)
			{
				$entryIds[] = (int)$item['ID'];
			}
		}

		if (
			$entryIds === []
			|| $this->historyGuard === null
			|| !$this->historyGuard->mayCloseAnythingTo($this->context->getUserId())
		)
		{
			return [];
		}

		$records = CardReader::recordsOfEntries($entryIds) + array_fill_keys($entryIds, []);
		$this->readPipelinesOfPage($this->historyGuard, $records);

		return $records;
	}

	/**
	 * The pipelines of the records a page is cut by are read at once; the one of the card is known already.
	 *
	 * @param array<int, list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>> $recordsByItem
	 */
	private function readPipelinesOfPage(LegacyHistoryGuard $guard, array $recordsByItem): void
	{
		$guard->rememberPipeline(
			$this->context->getEntityTypeId(),
			$this->context->getEntityId(),
			$this->context->getEntityCategoryId(),
		);
		$guard->readPipelinesOfRecords(array_merge([], ...array_values($recordsByItem)), $this->context->getUserId());
	}

	private function preloadOriginBindings(array $items, bool $scheduled): void
	{
		if (in_array($this->context->getType(), [Context::MOBILE, Context::REST], true))
		{
			return;
		}

		$activityIds = [];
		foreach ($items as $item)
		{
			$activity = $scheduled ? $item : ($item['ASSOCIATED_ENTITY'] ?? []);
			if (
				($scheduled || (int)($item['TYPE_ID'] ?? 0) === TimelineType::ACTIVITY)
				&& in_array(
					$activity['PROVIDER_ID'] ?? '',
					[Provider\ToDo\ToDo::PROVIDER_ID, Provider\EntityExclusion::PROVIDER_ID],
					true,
				)
			)
			{
				$activityIds[] = (int)($activity['ASSOCIATED_ENTITY_ID'] ?? 0);
			}
			if (
				!$scheduled
				&& (int)($item['TYPE_ID'] ?? 0) === TimelineType::LOG_MESSAGE
				&& (int)($item['TYPE_CATEGORY_ID'] ?? 0) === LogMessageType::TODO_CREATED
			)
			{
				$activityIds[] = (int)($item['SETTINGS']['ACTIVITY_DATA']['ASSOCIATED_ENTITY_ID'] ?? 0);
			}
		}

		Container::getInstance()->getTimelineOriginActivityBindingResolver()->preload(
			$this->context->getEntityTypeId(),
			$this->context->getEntityId(),
			$activityIds,
		);
	}

	private function prepareLoadHistoryQuery(
		int $limit,
		bool $isExtraFetch,
		?\Bitrix\Main\ORM\Query\Query $bindingQuery,
		array $filter,
		?DateTime $offsetTime,
		int $offsetId,
		bool $isOptimized = false,
		bool $onlyFixed = false,
		?\Bitrix\Main\ORM\Query\Filter\ConditionTree $additionalFilter = null,
	): \Bitrix\Main\ORM\Query\Query
	{
		$query = TimelineTable::query();
		$query->addSelect('*');
		$query->addSelect('bind.IS_FIXED', 'IS_FIXED');
		if ($additionalFilter !== null)
		{
			$query->where($additionalFilter);
		}

		if ($isOptimized)
		{
			$query->registerRuntimeField('',
				new ReferenceField('bind',
					TimelineBindingTable::getEntity(),
					['=this.ID' => 'ref.OWNER_ID'],
					['join_type' => 'INNER']
				)
			);
			$query->addFilter('=bind.ENTITY_TYPE_ID', $this->context->getEntityTypeId());
			$query->addFilter('=bind.ENTITY_ID', $this->context->getEntityId());

			if ($onlyFixed)
			{
				$query->addFilter('=bind.IS_FIXED', 'Y');
			}
		}
		else
		{
			$query->registerRuntimeField('',
				new ReferenceField('bind',
					\Bitrix\Main\ORM\Entity::getInstanceByQuery($bindingQuery),
					['=this.ID' => 'ref.OWNER_ID'],
					['join_type' => 'INNER']
				)
			);
		}

		if (!empty($filter['ID']))
		{
			if (is_array($filter['ID']))
			{
				$query->whereIn('ID', $filter['ID']);
			}
			else
			{
				$query->where('ID', $filter['ID']);
			}
		}

		if (isset($filter['CREATED_to']))
		{
			$filter['CREATED_to'] = DateTime::tryParse($filter['CREATED_to']);
		}

		if (isset($filter['CREATED_from']))
		{
			$filter['CREATED_from'] = DateTime::tryParse($filter['CREATED_from']);
		}

		if ($isOptimized)
		{
			foreach (EntityHandler::findAllFieldOperations('CREATED', $filter) as $operationInfo)
			{
				$date = $operationInfo['CONDITION'] instanceof DateTime
					? $operationInfo['CONDITION']
					: DateTime::tryParse($operationInfo['CONDITION']);

				if ($date !== null)
				{
					$query->addFilter($operationInfo['OPERATION'] . 'bind.CREATED', $date);
				}
			}

			if (
				$offsetTime instanceof DateTime
				&& (
					!isset($filter['CREATED_to'])
					|| $offsetTime->getTimestamp() < $filter['CREATED_to']->getTimestamp()
				)
			)
			{
				// The offset is server time read from the storage: where() compares it as is, while addFilter()
				// goes through the user time and shifts it by an hour for the dates of the other DST season.
				if ($isExtraFetch)
				{
					$query->where('bind.CREATED', '<', $offsetTime);
				}
				else
				{
					$query->where('bind.CREATED', $offsetTime);
					$query->addFilter('<bind.OWNER_ID', $offsetId);
				}
			}
		}
		else
		{
			if (
				$offsetTime instanceof DateTime
				&& (
					!isset($filter['CREATED_to'])
					|| $offsetTime->getTimestamp() < $filter['CREATED_to']->getTimestamp()
				)
			)
			{
				if ($isExtraFetch)
				{
					$query->where('CREATED', '<', $offsetTime);
				}
				else
				{
					$query->where('CREATED', $offsetTime);
					$query->addFilter('<ID', $offsetId);
				}
			}
		}

		if (!empty($filter))
		{
			\Bitrix\Crm\Filter\TimelineDataProvider::prepareQuery($query, $filter);
		}

		(new IgnoredItemsRules($this->context))->applyToQuery($query);

		if ($isOptimized)
		{
			$query->setOrder(['bind.CREATED' => 'DESC', 'bind.OWNER_ID' => 'DESC']);
		}
		else
		{
			$query->setOrder(['CREATED' => 'DESC', 'ID' => 'DESC']);
		}

		if ($limit > 0)
		{
			$query->setLimit($limit);
		}

		return $query;
	}

	private function prepareLoadHistoryBindingQuery(bool $onlyFixed): \Bitrix\Main\ORM\Query\Query
	{
		$bindingQuery = TimelineBindingTable::query();
		$bindingQuery->addSelect('OWNER_ID');
		$bindingQuery->addFilter('=ENTITY_TYPE_ID', $this->context->getEntityTypeId());
		$bindingQuery->addFilter('=ENTITY_ID', $this->context->getEntityId());

		if ($onlyFixed)
		{
			$bindingQuery->addFilter('=IS_FIXED', 'Y');
		}

		$bindingQuery->addSelect('IS_FIXED');

		return $bindingQuery;
	}

	private function fetchHistoryItems(int $offsetID, \Bitrix\Main\ORM\Query\Query $query): array
	{
		$items = [];
		$offsetIndex = -1;
		$dbResult = $query->exec();
		while ($fields = $dbResult->fetch())
		{
			$itemID = (int)$fields['ID'];
			$items[] = $fields;
			if ($offsetID > 0 && $itemID === $offsetID)
			{
				$offsetIndex = count($items) - 1;
			}
		}

		if ($offsetIndex >= 0)
		{
			$items = array_splice($items, $offsetIndex + 1);
		}

		return $items;
	}

	protected function sortItems(array &$items): void
	{
		usort($items, function ($a, $b) {
			$aSort = $a->getSort();
			$bSort = $b->getSort();

			foreach ($aSort as $index => $aValue)
			{
				$bValue = $bSort[$index] ?? 0;

				if ($aValue === $bValue)
				{
					continue;
				}

				return $aValue - $bValue;
			}

			return 0;
		});
	}

	private function getActivityIds(array $filter): array
	{
		$dbResult = \CCrmActivity::GetList(
			[], // use php sort after fetch data
			$filter,
			false,
			false,
			[
				'ID',
			],
			[
				'QUERY_OPTIONS' => [
					'LIMIT' => 100,
					'OFFSET' => 0,
				],
			]
		);

		$result = [];
		while ($fields = $dbResult->Fetch())
		{
			$result[] = (int)$fields['ID'];
		}

		return $result;
	}

	private function isBindCreatedEnabled(): bool
	{
		return \Bitrix\Main\Config\Option::get('crm', 'timeline_bind_created_enabled', 'Y') !== 'N';
	}

	private function isOptimizable(array $filter): bool
	{
		if (!$this->isBindCreatedEnabled())
		{
			return false;
		}

		$allowedBaseFields = ['CREATED', 'ID', 'AUTHOR_ID', 'ENTRY_CATEGORY_ID'];
		// Applied filters/presets carry UI service keys and field postfixes (tab
		// switch, search, date presets, entity selectors). They are not entity
		// filter fields. The real conditions (including the FIND search) are
		// applied by TimelineDataProvider::prepareQuery identically in both
		// branches, so skipping these keys here only affects whether the
		// optimized path is taken, never the result set.
		$serviceKeys = ['PRESET_ID', 'FILTER_ID', 'FILTER_APPLIED', 'FIND'];
		$servicePostfix = '/_('
			. 'datesel|numsel|month|months|quarter|year|years|days'
			. '|isEmpty|hasAnyValue|label|id|name|value'
			. ')$/';

		foreach (array_keys($filter) as $key)
		{
			if (in_array($key, $serviceKeys, true) || preg_match($servicePostfix, $key))
			{
				continue;
			}

			$operationInfo = \CSqlUtil::GetFilterOperation($key);
			$baseField = $operationInfo['FIELD'] ?? $key;
			if (!in_array($baseField, $allowedBaseFields, true))
			{
				return false;
			}
		}

		return true;
	}
}
