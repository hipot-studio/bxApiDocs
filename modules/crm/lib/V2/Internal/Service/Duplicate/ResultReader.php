<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\UserField\Visibility\VisibilityManager;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\MatchStrictness;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\Successor;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;

/**
 * Reads a run's stored result and applies "not a duplicate" marks (API-04, API-06). The result
 * group count is maintained by the run; records deleted, merged or made unreadable after the run
 * finished disappear from the page being read. Groups with fewer than two visible members are omitted.
 * `read()` (the group list, API-04) and `readGroupItems()` (one group's members, API-06) both build a record's shape through
 * {@see buildItem()} — one reader, one assembly, so the two responses can never drift apart.
 */
final class ResultReader
{
	/** Records handed to a single MergeBatchAction call — necessity for isMergeable, not a display limit. */
	public const MERGE_LIMIT = 50;

	private const DEFAULT_GROUP_PAGE_LIMIT = 50;

	/** Identifiers per permission-and-existence check: a run can cover a whole type. */
	private const ACCESS_CHECK_CHUNK_SIZE = 500;
	private const SUMMARY_CHECK_CHUNK_SIZE = 51;

	/**
	 * Names of the records the page's link matches point at, keyed "fieldId|id". Filled once per
	 * read ({@see warmLinkTitles()}) and read back while the response is assembled: a link is
	 * stored as an identifier, and an identifier shown to the user says nothing about the record
	 * behind it.
	 *
	 * @var array<string, string>
	 */
	private array $linkTitles = [];

	/** @var array<string, true> ids of the page's fields that turned out to be links */
	private array $linkFieldIds = [];

	/** @var array<string, MatchStrictness|null> */
	private array $legacyMatchStrictness = [];

	public function __construct(
		private readonly int $groupPageLimit = self::DEFAULT_GROUP_PAGE_LIMIT,
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly FieldCatalog $fields = new FieldCatalog(),
		private readonly SuccessorPicker $successors = new SuccessorPicker(),
		private readonly SearchStorageSchemaInterface $schema = new SearchStorageSchema(),
	)
	{
	}

	/**
	 * @return array{
	 *     totalGroups: int, hasMore: bool, nextGroupId: ?int, nextGroupOrderId: ?int,
	 *     mergeLimit: int, mergerUrl: string,
	 *     hasTypoStrictness: bool, groups: array,
	 * }
	 */
	public function read(int $userId, int $runId, int $limit, int $afterGroupId, int $afterGroupOrderId = 0): array
	{
		$run = $this->runs->getById($runId);
		if ($run === null || !$this->runs->isResultReadable($run) || !$this->hasStorage($run))
		{
			return [
				'totalGroups' => 0,
				'hasMore' => false,
				'nextGroupId' => null,
				'nextGroupOrderId' => null,
				'mergeLimit' => self::MERGE_LIMIT,
				'mergerUrl' => '',
				'hasTypoStrictness' => false,
				'groups' => [],
			];
		}

		$entityTypeId = (int)$run['ENTITY_TYPE_ID'];
		$rule = SearchRule::fromJson((string)$run['RULE']);
		$this->prepareMatchStrictness($rule);
		if ($this->fields->hasInaccessibleFields($entityTypeId, $rule, $userId))
		{
			return [
				'totalGroups' => 0,
				'hasMore' => false,
				'nextGroupId' => null,
				'nextGroupOrderId' => null,
				'mergeLimit' => self::MERGE_LIMIT,
				'mergerUrl' => '',
				'hasTypoStrictness' => false,
				'groups' => [],
			];
		}

		$totalGroups = (int)$run['FOUND_GROUPS'];
		$groupRows = $this->groups->getGroupsPage($runId, $limit + 1, $afterGroupId, $afterGroupOrderId);
		$hasMore = count($groupRows) > $limit;
		$pageRows = array_slice($groupRows, 0, $limit);
		$nextGroupId = $hasMore && $pageRows !== []
			? (int)$pageRows[array_key_last($pageRows)]['GROUP_ID']
			: null;
		$nextGroupOrderId = $hasMore && $pageRows !== []
			? (int)$pageRows[array_key_last($pageRows)]['ORDER_GROUP_ID']
			: null;
		$pageGroupIds = array_map(static fn(array $row): int => (int)$row['GROUP_ID'], $pageRows);
		$isStaleByGroup = [];
		$storedCounts = [];
		foreach ($pageRows as $row)
		{
			$isStaleByGroup[(int)$row['GROUP_ID']] = (bool)$row['IS_STALE'];
			$storedCounts[(int)$row['GROUP_ID']] = (int)$row['ITEM_COUNT'];
		}
		$inaccessibleFields = $this->inaccessibleFields($entityTypeId, $userId);
		$fieldTitles = $this->fieldTitles($entityTypeId);
		$page = [];
		$staleByGroup = [];
		$shownIds = [];
		$successors = [];
		$summaries = $this->readGroupSummaries(
			$entityTypeId,
			$userId,
			$runId,
			$pageGroupIds,
			$inaccessibleFields,
		);
		foreach ($pageGroupIds as $groupId)
		{
			$isStale = $isStaleByGroup[$groupId];
			$summary = $summaries[$groupId];
			if ($summary['totalItems'] < 2 && !$isStale)
			{
				continue;
			}

			$page[$groupId] = $summary;
			$staleByGroup[$groupId] = $isStale;
			$shownIds[] = $summary['shownIds'];
			$successors[$groupId] = $summary['successor'];
		}
		$accessible = [];
		foreach ($page as $summary)
		{
			$accessible += $summary['shownItems'];
		}

		// Matched values are stored per record and are what the response shows next to it, so they
		// are read for the records the page displays — not for every member of every group.
		$matchValues = $this->groups->getMatchValues($runId, array_merge([], ...$shownIds));
		$this->warmLinkTitles($entityTypeId, $userId, $matchValues);

		$groups = [];
		foreach ($page as $groupId => $summary)
		{
			$groups[] = $this->buildGroup(
				$groupId,
				$summary['totalItems'],
				$storedCounts[$groupId],
				$summary['shownIds'],
				$accessible,
				$entityTypeId,
				$inaccessibleFields,
				$fieldTitles,
				$matchValues,
				$successors[$groupId] ?? null,
				$staleByGroup[$groupId],
			);
		}

		return [
			'totalGroups' => $totalGroups,
			'hasMore' => $hasMore,
			'nextGroupId' => $nextGroupId,
			'nextGroupOrderId' => $nextGroupOrderId,
			'mergeLimit' => self::MERGE_LIMIT,
			'mergerUrl' => $this->mergerUrl($entityTypeId),
			'hasTypoStrictness' => false,
			'groups' => $groups,
		];
	}

	/**
	 * The address `crm.merger.batchmergemanager` opens on a merge conflict. Without it, the
	 * widget builds a fallback itself from the lowercased type name, which is wrong for a smart
	 * process: the real route is `/crm/type/{id}/merge/`, not `/crm/dynamic_{id}/merge/`. Same
	 * call as the "Merge" bulk action item
	 * ({@see \Bitrix\Crm\Component\EntityList\Grid\Panel\Action\Item\ItemGroupAction}).
	 */
	private function mergerUrl(int $entityTypeId): string
	{
		$url = Container::getInstance()->getRouter()->getEntityMergeUrl($entityTypeId);

		return $url !== null ? $url->getUri() : '';
	}

	/**
	 * Reads up to the first 50 visible candidates for each group's suggested survivor.
	 *
	 * @param int[] $groupIds
	 * @param string[] $inaccessibleFields
	 * @return array<int, array{totalItems: int, shownIds: int[], shownItems: array<int, Item>, successor: ?Successor}>
	 */
	private function readGroupSummaries(
		int $entityTypeId,
		int $userId,
		int $runId,
		array $groupIds,
		array $inaccessibleFields,
	): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$select = $this->itemSelect($entityTypeId);
		$fullnessFieldIds = $this->fullnessFieldIds($entityTypeId, $inaccessibleFields);
		$summaries = [];
		$candidateStates = [];
		$pendingGroupIds = array_fill_keys($groupIds, true);
		$candidateLimit = max($this->groupPageLimit, self::MERGE_LIMIT);
		foreach ($groupIds as $groupId)
		{
			$summaries[$groupId] = ['totalItems' => 0, 'shownItems' => []];
		}

		$afterGroupId = 0;
		$afterEntityId = 0;
		while ($pendingGroupIds !== [])
		{
			$memberRows = $this->groups->getGroupMembersPageForGroups(
				$runId,
				array_keys($pendingGroupIds),
				$afterGroupId,
				$afterEntityId,
				self::SUMMARY_CHECK_CHUNK_SIZE,
			);
			if ($memberRows === [])
			{
				break;
			}

			$memberIds = array_column($memberRows, 'ENTITY_ID');
			$itemsById = [];
			foreach ($this->fetchItems($factory, $userId, $memberIds, $select) as $item)
			{
				$itemsById[$item->getId()] = $item;
			}

			$itemsByGroup = [];
			foreach ($memberRows as $memberRow)
			{
				$groupId = $memberRow['GROUP_ID'];
				$entityId = $memberRow['ENTITY_ID'];
				$item = $itemsById[$entityId] ?? null;
				if ($item === null)
				{
					continue;
				}
				if (!isset($pendingGroupIds[$groupId]))
				{
					continue;
				}

				++$summaries[$groupId]['totalItems'];
				if (count($summaries[$groupId]['shownItems']) < $this->groupPageLimit)
				{
					$summaries[$groupId]['shownItems'][$entityId] = $item;
				}
				if ($summaries[$groupId]['totalItems'] <= self::MERGE_LIMIT)
				{
					$itemsByGroup[$groupId][$entityId] = $item;
				}
				if ($summaries[$groupId]['totalItems'] > $candidateLimit)
				{
					unset($pendingGroupIds[$groupId]);
				}
			}
			$candidateStates = $this->successors->advanceCandidatesForGroups(
				$entityTypeId,
				$itemsByGroup,
				$fullnessFieldIds,
				$candidateStates,
				(new FullnessReader())->readVisible($factory, $itemsById, $fullnessFieldIds, $userId),
			);

			$lastMember = $memberRows[array_key_last($memberRows)];
			$afterGroupId = $lastMember['GROUP_ID'];
			$afterEntityId = $lastMember['ENTITY_ID'];
			if (count($memberRows) < self::SUMMARY_CHECK_CHUNK_SIZE)
			{
				break;
			}
		}

		foreach ($groupIds as $groupId)
		{
			$summaries[$groupId]['shownIds'] = array_map('intval', array_keys($summaries[$groupId]['shownItems']));
			$summaries[$groupId]['successor'] = $this->successors->successorFromCandidates(
				$candidateStates[$groupId] ?? null,
			);
		}

		return $summaries;
	}

	/** @return array{groupId: int, isStale: bool, totalItems: int, hasMore: bool, items: array} */
	public function readGroupItems(
		int $userId,
		int $entityTypeId,
		int $runId,
		int $groupId,
		int $afterEntityId,
		int $limit,
	): array
	{
		$run = $this->runs->getById($runId);
		if (
			$run === null
			|| (int)$run['ENTITY_TYPE_ID'] !== $entityTypeId
			|| !$this->runs->isResultReadable($run)
			|| !$this->hasStorage($run)
		)
		{
			return [
				'groupId' => $groupId,
				'isStale' => false,
				'totalItems' => 0,
				'hasMore' => false,
				'items' => [],
			];
		}

		$rule = SearchRule::fromJson((string)$run['RULE']);
		$this->prepareMatchStrictness($rule);
		if ($this->fields->hasInaccessibleFields($entityTypeId, $rule, $userId))
		{
			return [
				'groupId' => $groupId,
				'isStale' => false,
				'totalItems' => 0,
				'hasMore' => false,
				'items' => [],
			];
		}

		$isStale = $this->groups->isGroupStale($runId, $groupId) ?? false;
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [
				'groupId' => $groupId,
				'isStale' => $isStale,
				'totalItems' => 0,
				'hasMore' => false,
				'items' => [],
			];
		}

		$totalItems = $this->groups->countGroupItems($runId, $groupId);
		$pageIds = [];
		$hasMore = false;
		$memberCursor = $afterEntityId;
		while (true)
		{
			$memberIds = $this->groups->getGroupEntityIdsPage(
				$runId,
				$groupId,
				$memberCursor,
				self::ACCESS_CHECK_CHUNK_SIZE,
			);
			if ($memberIds === [])
			{
				break;
			}

			$accessibleIds = [];
			foreach ($this->fetchItems($factory, $userId, $memberIds, [Item::FIELD_NAME_ID]) as $item)
			{
				$accessibleIds[$item->getId()] = true;
			}
			foreach ($memberIds as $memberId)
			{
				if (!isset($accessibleIds[$memberId]))
				{
					continue;
				}

				if (count($pageIds) >= max($limit, 0))
				{
					$hasMore = true;

					break 2;
				}

				$pageIds[] = $memberId;
			}

			$memberCursor = $memberIds[array_key_last($memberIds)];
			if (count($memberIds) < self::ACCESS_CHECK_CHUNK_SIZE)
			{
				break;
			}
		}

		$inaccessibleFields = $this->inaccessibleFields($entityTypeId, $userId);
		$fieldTitles = $this->fieldTitles($entityTypeId);

		// Restored for this page alone — the group behind it has no size cap (ADR decision 28).
		$accessible = $this->accessibleItems(
			$entityTypeId,
			$userId,
			$pageIds,
			$this->itemSelect($entityTypeId),
		);
		$matchValues = $this->groups->getMatchValues($runId, $pageIds);
		$this->warmLinkTitles($entityTypeId, $userId, $matchValues);

		$items = [];
		foreach ($pageIds as $entityId)
		{
			$item = $accessible[$entityId] ?? null;
			// Gone between the two reads: the same "deleted or unreadable means dropped" this
			// reader applies everywhere else.
			if ($item !== null)
			{
				$items[] = $this->buildItem($item, $entityTypeId, $matchValues[$entityId] ?? '', $inaccessibleFields, $fieldTitles);
			}
		}

		return [
			'groupId' => $groupId,
			'isStale' => $isStale,
			'totalItems' => $totalItems,
			'hasMore' => $hasMore,
			'items' => $items,
		];
	}

	private function hasStorage(array $run): bool
	{
		$typeId = (int)$run['ENTITY_TYPE_ID'];

		return $this->schema->isTypeAvailable($typeId) && $this->schema->exists($typeId);
	}

	public function hasVisibleGroupMember(int $entityTypeId, int $userId, int $runId, int $groupId, int $entityId): bool
	{
		return $entityId > 0
			&& $this->groups->hasGroupEntity($runId, $groupId, $entityId)
			&& isset($this->accessibleEntityIds($entityTypeId, $userId, [$entityId])[$entityId]);
	}

	/**
	 * Which of these records exist and are readable by this user — identifiers only. Used where
	 * the caller needs membership rather than field values, such as one group's own pagination and
	 * a dismissal.
	 *
	 * @param int[] $entityIds
	 * @return array<int, true> entityId => true
	 */
	private function accessibleEntityIds(int $entityTypeId, int $userId, array $entityIds): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$accessible = [];
		foreach (array_chunk($entityIds, self::ACCESS_CHECK_CHUNK_SIZE) as $chunk)
		{
			foreach ($this->fetchItems($factory, $userId, $chunk, [Item::FIELD_NAME_ID]) as $item)
			{
				$accessible[$item->getId()] = true;
			}
		}

		return $accessible;
	}

	/**
	 * The same permission-and-existence check, restoring the records themselves. A record missing
	 * from the returned map is either deleted/merged away or unreadable by this user — both mean
	 * "drop it", and the caller does not need to tell the two apart.
	 *
	 * @param int[] $entityIds
	 * @param string[] $select
	 * @return array<int, Item>
	 */
	private function accessibleItems(int $entityTypeId, int $userId, array $entityIds, array $select): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$byId = [];
		foreach (array_chunk($entityIds, self::ACCESS_CHECK_CHUNK_SIZE) as $chunk)
		{
			foreach ($this->fetchItems($factory, $userId, $chunk, $select) as $item)
			{
				$byId[$item->getId()] = $item;
			}
		}

		return $byId;
	}

	/**
	 * @param int[] $entityIds
	 * @param string[] $select
	 * @return Item[]
	 */
	private function fetchItems(Factory $factory, int $userId, array $entityIds, array $select): array
	{
		return $factory->getItemsFilteredByPermissions(
			[
				'select' => $select,
				'filter' => ['@' . Item::FIELD_NAME_ID => $entityIds],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);
	}

	/**
	 * Only headings and ranking timestamps are hydrated. Matches come from the saved result;
	 * fullness is projected separately as presence bits.
	 *
	 * @return string[]
	 */
	private function itemSelect(int $entityTypeId): array
	{
		$select = [Item::FIELD_NAME_ID, Item::FIELD_NAME_CREATED_TIME, Item::FIELD_NAME_UPDATED_TIME];
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory !== null && $factory->isCategoriesSupported())
		{
			$select[] = Item::FIELD_NAME_CATEGORY_ID;
		}
		if ($factory !== null && $factory->isFieldExists(Item::FIELD_NAME_TITLE))
		{
			$select[] = Item::FIELD_NAME_TITLE;
		}
		elseif ($entityTypeId === \CCrmOwnerType::Contact)
		{
			$select = [...$select, 'NAME', 'SECOND_NAME', 'LAST_NAME', 'HONORIFIC'];
		}

		return array_values(array_unique($select));
	}

	/**
	 * @param int[] $memberIds visible members of the group, ascending
	 * @param array<int, Item> $accessible
	 * @param string[] $inaccessibleFields
	 * @param array<string, string> $fieldTitles
	 * @param array<int, string> $matchValues entityId => matchValues JSON
	 * @return array{
	 *     groupId: int, totalItems: int, hasMoreItems: bool, isMergeable: bool, isStale: bool, items: array,
	 *     successorEntityId: int, successorReason: string,
	 * }
	 */
	private function buildGroup(
		int $groupId,
		int $total,
		int $storedCount,
		array $shown,
		array $accessible,
		int $entityTypeId,
		array $inaccessibleFields,
		array $fieldTitles,
		array $matchValues,
		?Successor $successor,
		bool $isStale,
	): array
	{
		$items = [];
		foreach ($shown as $entityId)
		{
			$item = $accessible[$entityId] ?? null;
			// Gone between the two reads: the same "deleted or unreadable means dropped" this
			// reader applies everywhere else.
			if ($item !== null)
			{
				$items[] = $this->buildItem(
					$item,
					$entityTypeId,
					$matchValues[$entityId] ?? '',
					$inaccessibleFields,
					$fieldTitles,
				);
			}
		}

		return [
			'groupId' => $groupId,
			// The stored group size includes members that are no longer readable by this user.
			'totalItems' => $storedCount,
			'hasMoreItems' => $total > count($shown),
			'isMergeable' => !$isStale && $total >= 2 && $total <= self::MERGE_LIMIT,
			'isStale' => $isStale,
			'items' => $items,
			// The record the group should be merged into, and the one signal
			// (SuccessorPicker) that decided it among the first 50 visible members.
			'successorEntityId' => $successor?->entityId ?? 0,
			'successorReason' => $successor?->reason->value ?? '',
		];
	}

	/**
	 * Fields counted toward the "fullness" successor signal: every displayed field of the type,
	 * minus a file (its raw value is not a plain scalar {@see \Bitrix\Crm\Item::get()} can be
	 * judged empty-or-not by) and minus whatever this reader's rights hide. Access is decided by
	 * the reader, same as everywhere else in this class: counting a field the current user cannot
	 * see would let it move the recommendation for a reason they cannot verify by opening the
	 * record.
	 *
	 * @param string[] $inaccessibleFields
	 * @return string[]
	 */
	private function fullnessFieldIds(int $entityTypeId, array $inaccessibleFields): array
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return [];
		}

		$fieldIds = [];
		foreach ($factory->getFieldsCollection() as $fieldId => $field)
		{
			if (
				!$field->isDisplayed()
				|| in_array($field->getType(), [Field::TYPE_FILE, Field::TYPE_CRM_PRODUCT_ROW], true)
				|| in_array($fieldId, $inaccessibleFields, true)
			)
			{
				continue;
			}

			$fieldIds[] = $fieldId;
		}

		return $fieldIds;
	}

	/**
	 * @param string[] $inaccessibleFields
	 * @param array<string, string> $fieldTitles
	 * @return array{entityId: int, title: string, detailUrl: string, matches: array}
	 */
	private function buildItem(Item $item, int $entityTypeId, string $matchValuesJson, array $inaccessibleFields, array $fieldTitles): array
	{
		$url = Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeId, $item->getId());

		return [
			'entityId' => $item->getId(),
			'title' => (string)($item->getHeading() ?? ''),
			'detailUrl' => $url !== null ? $url->getUri() : '',
			'matches' => $this->buildMatches($matchValuesJson, $inaccessibleFields, $fieldTitles),
		];
	}

	/**
	 * @param string[] $inaccessibleFields
	 * @param array<string, string> $fieldTitles
	 * @return array<int, array{fieldId: string, fieldTitle: string, value: string, normalizedValue: string, isHidden: bool}>
	 */
	private function buildMatches(string $matchValuesJson, array $inaccessibleFields, array $fieldTitles): array
	{
		$raw = json_decode($matchValuesJson, true);
		if (!is_array($raw))
		{
			return [];
		}

		$matches = [];
		foreach ($raw as $entry)
		{
			$fieldId = (string)($entry['fieldId'] ?? '');
			if ($fieldId === '')
			{
				continue;
			}

			// Access is decided by the reader's rights, not the initiator's: the run may be
			// days old, and the field's visibility configuration may have changed since.
			$isHidden = in_array($fieldId, $inaccessibleFields, true);
			$value = (string)($entry['value'] ?? '');
			$normalizedValue = (string)($entry['normalizedValue'] ?? '');
			$strictness = MatchStrictness::tryFrom((string)($entry['matchStrictness'] ?? ''))
				?? $this->legacyMatchStrictness[$fieldId] ?? null;
			$matchedValue = $strictness === MatchStrictness::PARTIAL
				? (string)($entry['matchedValue'] ?? '')
				: '';
			if ($strictness === MatchStrictness::EXACT)
			{
				$normalizedValue = '';
			}

			// A link is stored as the identifier of the record it points at, which is what the
			// comparison needs and the last thing the user wants to read. The name takes its
			// place; a name that could not be resolved — the linked record is gone, or this
			// reader may not see it — leaves nothing rather than a bare number.
			$linkTitle = $this->linkTitles[$fieldId . '|' . $value] ?? null;
			if ($linkTitle !== null || $this->isLinkValue($fieldId))
			{
				$value = (string)$linkTitle;
				$normalizedValue = '';
				$matchedValue = '';
			}

			$matches[] = [
				'fieldId' => $fieldId,
				'fieldTitle' => $fieldTitles[$fieldId] ?? $fieldId,
				// The record's own value, shown as entered; normalizedValue explains it alongside
				// (the product owner's decision on the display of a matched value).
				'value' => $isHidden ? '' : $value,
				'normalizedValue' => $isHidden ? '' : $normalizedValue,
				'matchStrictness' => $isHidden || $strictness === MatchStrictness::TYPO ? null : $strictness?->value,
				'matchedValue' => $isHidden ? '' : $matchedValue,
				'isHidden' => $isHidden,
			];
		}

		return $matches;
	}

	private function prepareMatchStrictness(SearchRule $rule): void
	{
		$this->legacyMatchStrictness = [];
		foreach ($rule->getConditions() as $condition)
		{
			$fieldId = $condition->fieldId;
			if (!array_key_exists($fieldId, $this->legacyMatchStrictness))
			{
				$this->legacyMatchStrictness[$fieldId] = $condition->strictness;
			}
			elseif (
				$condition->strictness === MatchStrictness::EXACT
				|| $this->legacyMatchStrictness[$fieldId] === MatchStrictness::EXACT
			)
			{
				$this->legacyMatchStrictness[$fieldId] = MatchStrictness::EXACT;
			}
			elseif ($this->legacyMatchStrictness[$fieldId] !== $condition->strictness)
			{
				$this->legacyMatchStrictness[$fieldId] = null;
			}
		}
	}

	/**
	 * Resolves every link value of this page into the name of the record it points at, one query
	 * per linked type rather than one per value. Rebuilt on each read: a reader instance serves
	 * one response, and a stale name is worse than an absent one.
	 *
	 * @param array<int, string> $matchValues entityId => matchValues JSON
	 */
	private function warmLinkTitles(int $entityTypeId, int $userId, array $matchValues): void
	{
		$this->linkTitles = [];
		$this->linkFieldIds = [];

		$idsByField = [];
		foreach ($matchValues as $json)
		{
			$raw = json_decode((string)$json, true);
			if (!is_array($raw))
			{
				continue;
			}

			foreach ($raw as $entry)
			{
				$fieldId = (string)($entry['fieldId'] ?? '');
				$value = (string)($entry['value'] ?? '');
				if ($fieldId !== '' && $value !== '')
				{
					$idsByField[$fieldId][$value] = (int)$value;
				}
			}
		}

		foreach ($idsByField as $fieldId => $ids)
		{
			$targetTypeId = $this->fields->linkTargetTypeOf($entityTypeId, $fieldId);
			if ($targetTypeId === null)
			{
				continue;
			}

			$this->linkFieldIds[$fieldId] = true;
			foreach ($this->headingsOf($targetTypeId, $userId, array_values($ids)) as $id => $heading)
			{
				$this->linkTitles[$fieldId . '|' . $id] = $heading;
			}
		}
	}

	private function isLinkValue(string $fieldId): bool
	{
		return isset($this->linkFieldIds[$fieldId]);
	}

	/**
	 * Names of linked records this user may see. Permission-filtered on purpose: a link can point
	 * at a record outside the reader's own rights, and its name is as much that record's data as
	 * any other field of it.
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	private function headingsOf(int $targetTypeId, int $userId, array $ids): array
	{
		$factory = Container::getInstance()->getFactory($targetTypeId);
		if ($factory === null || $ids === [])
		{
			return [];
		}

		$headings = [];
		$items = $factory->getItemsFilteredByPermissions(
			[
				'select' => $this->headingSelect($factory),
				'filter' => ['@' . Item::FIELD_NAME_ID => $ids],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);
		foreach ($items as $item)
		{
			$headings[$item->getId()] = (string)$item->getHeading();
		}

		return $headings;
	}

	/**
	 * The least a record must carry for {@see Item::getHeading()} to answer: a title where the
	 * type has one, and the name columns a person's record builds its heading from instead.
	 *
	 * @return string[]
	 */
	private function headingSelect(Factory $factory): array
	{
		$select = [Item::FIELD_NAME_ID];
		$candidates = [
			Item::FIELD_NAME_TITLE,
			Item::FIELD_NAME_HONORIFIC,
			Item::FIELD_NAME_NAME,
			Item::FIELD_NAME_SECOND_NAME,
			Item::FIELD_NAME_LAST_NAME,
		];
		foreach ($candidates as $fieldName)
		{
			if ($factory->isFieldExists($fieldName))
			{
				$select[] = $fieldName;
			}
		}

		return $select;
	}

	/** @return string[] */
	private function inaccessibleFields(int $entityTypeId, int $userId): array
	{
		return VisibilityManager::getNotAccessibleFields($entityTypeId, null, $userId);
	}

	/** @return array<string, string> fieldId => title */
	private function fieldTitles(int $entityTypeId): array
	{
		return $this->fields->getFieldTitles($entityTypeId);
	}
}
