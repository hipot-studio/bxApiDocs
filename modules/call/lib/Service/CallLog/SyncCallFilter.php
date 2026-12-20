<?php

declare(strict_types=1);

namespace Bitrix\Call\Service\CallLog;

use Bitrix\Call\Model\CallUserLogTable;

/**
 * The filter of the journal as conditions on the facts of a call of Sync.
 *
 * Read the way {@see \Bitrix\Call\Service\CallLogService::buildQueryFilter()} reads it: STATUS takes priority over
 * TYPE, and EXCLUDE_STATUS subtracts from whatever is left. The values are not checked here - the filter of the old
 * rows refuses an unusable one before this is asked, so this class reads only what that one has let through.
 *
 * A status of the journal stands for these facts of a call of Sync:
 * - initiated - the person started it;
 * - missed - somebody else did, and the person missed it;
 * - declined - somebody else did, the person did not miss it, it ended as declined;
 * - answered - somebody else did, and neither of the above.
 *
 * A call whose initiator is not known has no side, so it stands under no status: it is shown only by a request that
 * filters by neither status nor side.
 */
final class SyncCallFilter
{
	private const STATUSES = [
		CallUserLogTable::STATUS_INITIATED,
		CallUserLogTable::STATUS_MISSED,
		CallUserLogTable::STATUS_DECLINED,
		CallUserLogTable::STATUS_ANSWERED,
	];

	private const STATUSES_OF_A_SIDE = [
		CallUserLogTable::DIRECTION_OUTGOING => [CallUserLogTable::STATUS_INITIATED],
		CallUserLogTable::DIRECTION_INCOMING => [
			CallUserLogTable::STATUS_MISSED,
			CallUserLogTable::STATUS_DECLINED,
			CallUserLogTable::STATUS_ANSWERED,
		],
	];

	/**
	 * @param array $filter Filter parameters of the journal (STATUS, TYPE, EXCLUDE_STATUS, SEARCH)
	 * @return list<SyncCallCondition>|null Null: the request filters by nothing a call of Sync is selected by. An
	 *     empty list: no call of Sync stands under the filter.
	 */
	public function conditionsOf(array $filter): ?array
	{
		$statuses = null;
		if (!empty($filter['STATUS']))
		{
			$statuses = $this->statusesNamedBy(is_array($filter['STATUS']) ? $filter['STATUS'] : [$filter['STATUS']]);
		}
		elseif (!empty($filter['TYPE']))
		{
			$statuses = self::STATUSES_OF_A_SIDE[strtolower((string)$filter['TYPE'])] ?? null;
		}

		if (!empty($filter['EXCLUDE_STATUS']))
		{
			$excluded = $this->statusesNamedBy([$filter['EXCLUDE_STATUS']]);
			$statuses = array_values(array_diff($statuses ?? self::STATUSES, $excluded));
		}

		if ($statuses === null)
		{
			return null;
		}

		return array_map($this->conditionOf(...), array_values(array_intersect(self::STATUSES, $statuses)));
	}

	private function conditionOf(string $status): SyncCallCondition
	{
		return match ($status)
		{
			CallUserLogTable::STATUS_INITIATED => new SyncCallCondition(SyncCallCondition::SIDE_SELF),
			CallUserLogTable::STATUS_MISSED => new SyncCallCondition(SyncCallCondition::SIDE_OTHER, true),
			CallUserLogTable::STATUS_DECLINED => new SyncCallCondition(SyncCallCondition::SIDE_OTHER, false, true),
			CallUserLogTable::STATUS_ANSWERED => new SyncCallCondition(SyncCallCondition::SIDE_OTHER, false, false),
		};
	}

	/**
	 * @return string[]
	 */
	private function statusesNamedBy(array $values): array
	{
		return array_map(static fn($value): string => strtolower((string)$value), $values);
	}
}
