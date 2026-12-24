<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\Internal\Service\Trash\TrashSessionTerminator;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Goes over the objects of a job of the trash can left by its pass: the safeguard put before the pass, should the
 * process die in it, or the objects the budget of the pass ran out on. The name carries the ids of its objects with
 * the deletion of each, a portion of them at most; a pass of the agent goes on with what is left of them in a
 * minute. What a pass leaves open of an object goes to an agent of the object carrying the deletion of the object,
 * see TrashSessionTerminationAgent.
 */
final class TrashSessionTerminationJobAgent
{
	public const CONTINUATION_INTERVAL = SubtreeSessionTerminationAgent::CONTINUATION_INTERVAL;
	public const RETRY_INTERVAL = SubtreeSessionTerminationAgent::RETRY_INTERVAL;

	/**
	 * Objects in the name of one agent. The whole name is a key of the index on the name, and PostgreSQL refuses a key
	 * of a B-tree over about 2.7 KB: fifty ids with their deletions keep the name about 1.7 KB long at most.
	 */
	public const PORTION_SIZE = 50;

	/**
	 * @param array<int, int> $runs the deletions of the objects by id
	 * @return int[] the ids of the agents, one per portion of the objects
	 */
	public static function schedule(array $runs, int $interval): array
	{
		$agentIds = [];
		foreach (array_chunk($runs, self::PORTION_SIZE, true) as $portion)
		{
			$agentId = \CAgent::AddAgent(
				self::getName($portion),
				'disk',
				'N',
				$interval,
				next_exec: self::getNextExec($interval),
				existError: false,
			);
			if ($agentId)
			{
				$agentIds[] = (int)$agentId;
			}
		}

		return $agentIds;
	}

	/**
	 * Hands the objects left by a pass of the job to new agents going on with them shortly, and takes the agents of
	 * the job away. The new agents are put first, so that the objects left are never without one; an agent whose name
	 * is that of a new one is the same record and is kept, put to go on shortly.
	 *
	 * @param int[] $agentIds the agents of the job
	 * @param array<int, int> $runsLeft the deletions of the objects left by id
	 */
	public static function handOver(array $agentIds, array $runsLeft): void
	{
		$newAgentIds = $runsLeft === []
			? []
			: self::schedule($runsLeft, self::CONTINUATION_INTERVAL)
		;
		$keptAgentIds = array_intersect($agentIds, $newAgentIds);
		foreach ($keptAgentIds as $agentId)
		{
			\CAgent::Update((int)$agentId, [
				'AGENT_INTERVAL' => self::CONTINUATION_INTERVAL,
				'NEXT_EXEC' => self::getNextExec(self::CONTINUATION_INTERVAL),
			]);
		}
		self::remove(array_diff($agentIds, $keptAgentIds));
	}

	/**
	 * @param int[] $agentIds
	 */
	public static function remove(array $agentIds): void
	{
		foreach ($agentIds as $agentId)
		{
			\CAgent::Delete((int)$agentId);
		}
	}

	/**
	 * Tells whether an agent of a job is to go over the object. The pass of a deletion is not over while either an
	 * agent of a job or an agent of the object itself (TrashSessionTerminationAgent) is put for it; this one tells of
	 * the former only.
	 */
	public static function hasAgentsOf(int $objectId): bool
	{
		// an id goes after the bracket or a comma and before its arrow: 12 is not found in the list of 123
		foreach (["::run([{$objectId} =>%", "::run([%, {$objectId} =>%"] as $pattern)
		{
			$agents = \CAgent::GetList(['ID' => 'ASC'], [
				'MODULE_ID' => 'disk',
				'NAME' => self::class . $pattern,
			]);
			if ($agents->Fetch())
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, int> $runs the deletions of the objects by id
	 */
	public static function run(array $runs): string
	{
		$runs = self::normalize($runs);
		if ($runs === [])
		{
			return '';
		}

		$runsLeft = ServiceLocator::getInstance()
			->get(TrashSessionTerminator::class)
			->goOnWithJob($runs)
		;
		if ($runsLeft === [])
		{
			return '';
		}

		// the interval of the next run, read by CAgent::ExecuteAgents() after this one
		global $pPERIOD;
		$pPERIOD = self::CONTINUATION_INTERVAL;

		return self::getName($runsLeft);
	}

	/**
	 * @param array<int, int> $runs the deletions of the objects by id
	 */
	public static function getName(array $runs): string
	{
		$list = [];
		foreach (self::normalize($runs) as $objectId => $run)
		{
			$list[] = "{$objectId} => {$run}";
		}

		return self::class . '::run([' . implode(', ', $list) . ']);';
	}

	/**
	 * @return array<int, int> positive ids and deletions, the name is evaluated as code
	 */
	private static function normalize(array $runs): array
	{
		$normalized = [];
		foreach ($runs as $objectId => $run)
		{
			if ((int)$objectId > 0 && (int)$run > 0)
			{
				$normalized[(int)$objectId] = (int)$run;
			}
		}

		return $normalized;
	}

	private static function getNextExec(int $interval): string
	{
		return \ConvertTimeStamp(time() + \CTimeZone::GetOffset() + $interval, 'FULL');
	}
}
