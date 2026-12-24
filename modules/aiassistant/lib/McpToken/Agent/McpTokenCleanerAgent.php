<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Agent;

use Bitrix\AiAssistant\Model\McpTokenTable;
use Bitrix\Main\Type\DateTime;

/**
 * Drops MCP token rows whose life ended more than RETENTION_DAYS ago. Active and
 * non-expiring tokens are never touched: only REVOKED_AT / EXPIRES_AT decide.
 */
class McpTokenCleanerAgent
{
	public const RETENTION_DAYS = 30;
	public const BATCH_SIZE = 100;
	public const MAX_BATCHES_PER_RUN = 10;
	public const MAX_RUN_SECONDS = 1;
	public const CONTINUATION_SECONDS = 60;

	public static function clean(): string
	{
		$threshold = self::getRetentionThreshold();
		$deadline = microtime(true) + self::MAX_RUN_SECONDS;
		$lastId = 0;
		$backlogRemains = false;

		// A stable primary-key page avoids one unbounded DELETE/transaction after downtime.  A full
		// batch means there may be a backlog, so this run asks for a fast continuation; a short batch
		// proves the snapshot is drained without touching active/non-expired rows.
		for ($batch = 0; $batch < self::MAX_BATCHES_PER_RUN && microtime(true) < $deadline; $batch++)
		{
			$ids = McpTokenTable::getList([
				'select' => ['ID'],
				'filter' => self::buildExpiredFilter($threshold, $lastId),
				'order' => ['ID' => 'ASC'],
				'limit' => self::BATCH_SIZE,
			])->fetchAll();
			$ids = array_map(static fn(array $row): int => (int)$row['ID'], $ids);
			if ($ids === [])
			{
				$backlogRemains = false;
				break;
			}

			McpTokenTable::deleteByFilter(['@ID' => $ids]);
			// The page is ID ASC, so its last ID carries the cursor forward and the next batch never
			// re-walks the live head of the table again.  Deliberately not kept across runs: the next
			// run has to start at zero to reach rows with a smaller ID whose life ended meanwhile.
			$lastId = $ids[array_key_last($ids)];
			if (count($ids) < self::BATCH_SIZE)
			{
				$backlogRemains = false;
				break;
			}

			$backlogRemains = true;
		}

		if ($backlogRemains)
		{
			// Bitrix\Main\Update\Stepper uses this standard CAgent hook to change only the next
			// run; the stored daily interval remains unchanged.
			global $pPERIOD;
			$pPERIOD = self::CONTINUATION_SECONDS;
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	protected static function getRetentionThreshold(): DateTime
	{
		return (new DateTime())->add('-' . self::RETENTION_DAYS . ' days');
	}

	/** @return array<int|string, mixed> */
	protected static function buildExpiredFilter(DateTime $threshold, int $lastId = 0): array
	{
		return [
			'>ID' => $lastId,
			[
				'LOGIC' => 'OR',
				['<=REVOKED_AT' => $threshold],
				['<=EXPIRES_AT' => $threshold],
			],
		];
	}
}
