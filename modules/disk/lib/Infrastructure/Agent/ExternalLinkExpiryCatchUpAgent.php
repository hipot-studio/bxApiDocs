<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Internals\ExternalLinkTable;

/**
 * Puts the agent of a link for the editing sessions opened by public links before the update which brought the agent:
 * they were let in without it, and an editor which stays open would go on saving after the lifetime of its link has
 * run out. A link whose lifetime has run out already gets an agent which runs at once.
 *
 * Runs once, over the links of the sessions still being edited in portions by the id of the link, and takes itself
 * away after the last one (Bitrix24 task 794271).
 */
final class ExternalLinkExpiryCatchUpAgent
{
	public const PORTION_SIZE = 100;

	public static function run(int $afterLinkId = 0, int $portionSize = self::PORTION_SIZE): string
	{
		$portionSize = max(1, $portionSize);
		$linkIds = self::findLinkIdsOfEditingSessions($afterLinkId, $portionSize);
		if ($linkIds === [])
		{
			return '';
		}

		$links = ExternalLinkTable::getList([
			'select' => ['ID', 'DEATH_TIME'],
			'filter' => [
				'@ID' => $linkIds,
				'!=DEATH_TIME' => null,
			],
		]);
		while ($link = $links->fetch())
		{
			ExternalLinkExpirySessionTerminationAgent::scheduleIfAbsent((int)$link['ID'], $link['DEATH_TIME']);
		}

		return count($linkIds) < $portionSize ? '' : self::getName((int)end($linkIds), $portionSize);
	}

	public static function getName(int $afterLinkId = 0, int $portionSize = self::PORTION_SIZE): string
	{
		return self::class . "::run({$afterLinkId}, {$portionSize});";
	}

	/**
	 * @return int[] the ids of the links, ascending, which editing sessions of the editor server not ended yet were
	 *     opened by
	 */
	private static function findLinkIdsOfEditingSessions(int $afterLinkId, int $limit): array
	{
		$rows = DocumentSessionTable::getList([
			'select' => ['EXTERNAL_LINK_ID'],
			'filter' => ['>EXTERNAL_LINK_ID' => $afterLinkId]
				+ ExternalLinkExpirySessionTerminationAgent::getEditingSessionFilter(),
			'group' => ['EXTERNAL_LINK_ID'],
			'order' => ['EXTERNAL_LINK_ID' => 'ASC'],
			'limit' => $limit,
		]);

		$linkIds = [];
		while ($row = $rows->fetch())
		{
			$linkIds[] = (int)$row['EXTERNAL_LINK_ID'];
		}

		return $linkIds;
	}
}
