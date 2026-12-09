<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Internal\Model\ProcessControl\ProcessControlPauseTable;
use Bitrix\Main\Type\DateTime;

/**
 * The pause of a pair (handler, source) of the node «Шаблон опубликован», ADR §3.8: a start of the handler by a
 * publication of the source pauses the pair for {@see self::PAUSE} seconds. A publication through REST within the
 * pause does not start the handler and does not prolong the pause; a publication from the editor is not limited by
 * the pause and begins or restarts it.
 *
 * A pair is claimed atomically: of two parallel publications the lock of the row lets one through. A publication is
 * dispatched after its commit, with no transaction around the claim, so a refused claim waits only for the statement
 * of the winner. The pairs in the pause are read first, by one query for the whole event, and refused with no write:
 * a pair read as paused is paused, and a publication through REST while the pauses run costs no query per pair.
 * Only the pairs read as free are claimed, one by one.
 */
class PublicationPause
{
	public const PAUSE = 300;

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
	 * Claims the starts of the handlers by a publication of the source, none for an empty list: through REST one
	 * query for the event and one to two queries per pair not in the pause, from the editor one query for the event.
	 *
	 * @param list<int> $handlerIds
	 * @param bool $restart true - a publication from the editor: the pause is begun or restarted, nothing is refused
	 * @return list<int> the handlers refused, their pair being in the pause
	 */
	public function claim(int $sourceTemplateId, array $handlerIds, bool $restart): array
	{
		if ($sourceTemplateId <= 0)
		{
			return [];
		}

		$handlerIds = array_values(array_filter(
			array_unique(array_map('intval', $handlerIds)),
			static fn(int $handlerId): bool => $handlerId > 0,
		));
		if ($handlerIds === [])
		{
			return [];
		}

		$now = DateTime::createFromTimestamp(($this->clock)());
		$until = DateTime::createFromTimestamp($now->getTimestamp() + self::PAUSE);

		if ($restart)
		{
			$this->restart($handlerIds, $sourceTemplateId, $until);

			return [];
		}

		$paused = $this->findPaused($handlerIds, $sourceTemplateId, $now);
		$refused = [];
		foreach ($handlerIds as $handlerId)
		{
			if (isset($paused[$handlerId]) || !$this->take($handlerId, $sourceTemplateId, $now, $until))
			{
				$refused[] = $handlerId;
			}
		}

		return $refused;
	}

	/**
	 * @param non-empty-list<int> $handlerIds
	 * @return array<int, true> the handlers whose pair with the source is in the pause at the moment
	 */
	private function findPaused(array $handlerIds, int $sourceTemplateId, DateTime $now): array
	{
		$rows = ProcessControlPauseTable::getList([
			'select' => ['HANDLER_TEMPLATE_ID'],
			'filter' => [
				'=SOURCE_TEMPLATE_ID' => $sourceTemplateId,
				'@HANDLER_TEMPLATE_ID' => $handlerIds,
				'>PAUSED_UNTIL' => $now,
			],
		]);

		$paused = [];
		while ($row = $rows->fetch())
		{
			$paused[(int)$row['HANDLER_TEMPLATE_ID']] = true;
		}

		return $paused;
	}

	/**
	 * An expired pause is taken by the conditional update, a missing one by the insert; a pause still running
	 * changes neither.
	 */
	private function take(int $handlerId, int $sourceTemplateId, DateTime $now, DateTime $until): bool
	{
		$updated = ProcessControlPauseTable::updateByFilter(
			[
				'=HANDLER_TEMPLATE_ID' => $handlerId,
				'=SOURCE_TEMPLATE_ID' => $sourceTemplateId,
				'<=PAUSED_UNTIL' => $now,
			],
			['PAUSED_UNTIL' => $until],
		);
		if ($updated > 0)
		{
			return true;
		}

		// no row added - the pair is in the pause
		return ProcessControlPauseTable::insertIgnore($handlerId, $sourceTemplateId, $until);
	}

	/**
	 * Begins or restarts the pauses of all the pairs by one upsert.
	 *
	 * @param non-empty-list<int> $handlerIds
	 */
	private function restart(array $handlerIds, int $sourceTemplateId, DateTime $until): void
	{
		ProcessControlPauseTable::addMergeMulti(
			array_map(
				static fn(int $handlerId): array => [
					'HANDLER_TEMPLATE_ID' => $handlerId,
					'SOURCE_TEMPLATE_ID' => $sourceTemplateId,
					'PAUSED_UNTIL' => $until,
				],
				$handlerIds,
			),
			true,
		);
	}
}
