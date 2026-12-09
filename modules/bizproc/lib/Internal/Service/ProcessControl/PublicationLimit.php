<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Internal\Model\ProcessControl\ProcessControlHandlerLimitTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Type\DateTime;

/**
 * The limit of a handler of the node «Шаблон опубликован», ADR §3.9: by publications through REST the handler is
 * started no more than {@see self::LIMIT} times a fixed window of {@see self::WINDOW} seconds, all the sources
 * together. The window is begun by the first such start; a start beyond the limit is refused.
 *
 * A start is claimed atomically: of parallel publications the lock of the row lets no more than the limit through.
 * A publication is dispatched after its commit, with no transaction around the claim, so a refused claim waits only
 * for the statement of the winner. The handlers whose running window is used up are read first, by one query for
 * the whole event, and refused with no write: a window read as used up is used up, and a publication through REST
 * past the limits costs no query per handler. Only the other handlers are claimed, one by one.
 */
class PublicationLimit
{
	public const LIMIT = 10;
	public const WINDOW = 300;

	/** @var \Closure(): int the current Unix timestamp */
	private readonly \Closure $clock;

	/**
	 * @param ?\Closure(): int $clock null - the system clock
	 */
	public function __construct(?\Closure $clock = null)
	{
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Claims a start of each handler by a publication through REST, none for an empty list: one query for the event
	 * and one to four queries per handler with starts left.
	 *
	 * @param list<int> $handlerIds
	 * @return list<int> the handlers refused, their limit of the window being used up
	 */
	public function claim(array $handlerIds): array
	{
		$handlerIds = array_values(array_filter(
			array_unique(array_map('intval', $handlerIds)),
			static fn(int $handlerId): bool => $handlerId > 0,
		));
		if ($handlerIds === [])
		{
			return [];
		}

		$now = ($this->clock)();
		$nowTime = DateTime::createFromTimestamp($now);
		$windowEdge = DateTime::createFromTimestamp($now - self::WINDOW);

		$usedUp = $this->findUsedUp($handlerIds, $windowEdge);
		$refused = [];
		foreach ($handlerIds as $handlerId)
		{
			if (isset($usedUp[$handlerId]) || !$this->take($handlerId, $nowTime, $windowEdge))
			{
				$refused[] = $handlerId;
			}
		}

		return $refused;
	}

	/**
	 * @param non-empty-list<int> $handlerIds
	 * @return array<int, true> the handlers whose running window has no starts left
	 */
	private function findUsedUp(array $handlerIds, DateTime $windowEdge): array
	{
		$rows = ProcessControlHandlerLimitTable::getList([
			'select' => ['HANDLER_TEMPLATE_ID'],
			'filter' => [
				'@HANDLER_TEMPLATE_ID' => $handlerIds,
				'>WINDOW_STARTED_AT' => $windowEdge,
				'>=STARTS' => self::LIMIT,
			],
		]);

		$usedUp = [];
		while ($row = $rows->fetch())
		{
			$usedUp[(int)$row['HANDLER_TEMPLATE_ID']] = true;
		}

		return $usedUp;
	}

	/**
	 * A running window with starts left is counted into, an expired one is begun anew, a missing one is added. When
	 * the add finds the row a parallel publication has just added, the running window is tried once more: without
	 * it the loser of the race for the first window would be refused at one start.
	 */
	private function take(int $handlerId, DateTime $now, DateTime $windowEdge): bool
	{
		return
			$this->countStart($handlerId, $windowEdge)
			|| $this->reopenWindow($handlerId, $now, $windowEdge)
			|| $this->openWindow($handlerId, $now)
			|| $this->countStart($handlerId, $windowEdge)
		;
	}

	/**
	 * Step 1: one more start of the running window, while the window has starts left.
	 */
	protected function countStart(int $handlerId, DateTime $windowEdge): bool
	{
		$counted = ProcessControlHandlerLimitTable::updateByFilter(
			[
				'=HANDLER_TEMPLATE_ID' => $handlerId,
				'>WINDOW_STARTED_AT' => $windowEdge,
				'<STARTS' => self::LIMIT,
			],
			['STARTS' => new SqlExpression('?# + 1', 'STARTS')],
		);

		return $counted > 0;
	}

	/**
	 * Step 2: a new window begun by the start, the stored one being over.
	 */
	protected function reopenWindow(int $handlerId, DateTime $now, DateTime $windowEdge): bool
	{
		$reopened = ProcessControlHandlerLimitTable::updateByFilter(
			[
				'=HANDLER_TEMPLATE_ID' => $handlerId,
				'<=WINDOW_STARTED_AT' => $windowEdge,
			],
			['WINDOW_STARTED_AT' => $now, 'STARTS' => 1],
		);

		return $reopened > 0;
	}

	/**
	 * Step 3: the first window of the handler, begun by the start.
	 */
	protected function openWindow(int $handlerId, DateTime $now): bool
	{
		return ProcessControlHandlerLimitTable::insertIgnore($handlerId, $now, 1);
	}
}
