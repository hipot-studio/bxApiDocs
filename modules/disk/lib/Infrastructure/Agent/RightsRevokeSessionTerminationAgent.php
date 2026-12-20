<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeTerminationCursor;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Goes on with the termination of sessions after a revoke of rights for an object whose pass left sessions open.
 *
 * The rest of a subtree a pass ran out of time on is gone over a minute later: until then a revoked editor may
 * still save. A round which ended with a drop the server did not take is repeated after a longer pause, since
 * the server is likely to be away for a while; the editor server keeps a document for a day, so the agent gives
 * up after about a day of such rounds. An object has one agent at most: a new revoke replaces it.
 */
final class RightsRevokeSessionTerminationAgent
{
	public const CONTINUATION_INTERVAL = 60;
	public const RETRY_INTERVAL = 900;
	private const MAX_ATTEMPTS = 96;

	public static function schedule(int $objectId, RightsRevokeTerminationCursor $cursor): void
	{
		self::removeAgentsOf($objectId);

		$interval = self::getInterval($cursor);
		\CAgent::AddAgent(
			self::getName($objectId, 1, $cursor),
			'disk',
			'N',
			$interval,
			next_exec: \ConvertTimeStamp(time() + \CTimeZone::GetOffset() + $interval, 'FULL'),
			existError: false,
		);
	}

	/**
	 * The agents of the object are taken away, when a pass has left nothing open.
	 */
	public static function unschedule(int $objectId): void
	{
		self::removeAgentsOf($objectId);
	}

	/**
	 * @param int $attempt the round of repeated drops, from 1
	 * @param int $hasFailures 1 when a drop failed earlier in the round being gone on with
	 * @param int $continuation 1 when the round is gone on with after $resumeAfterId, 0 when a new one starts;
	 *     an agent put before the flag existed has none, and tells it by $resumeAfterId alone
	 * @param int $resumeDepth the depth of $resumeAfterId in the subtree; an agent put before the depth was kept
	 *     has none, and its round starts afresh
	 * @param int $roundStartedAt the timestamp the round started at, put together with the depth
	 */
	public static function run(
		int $objectId,
		int $attempt,
		int $resumeAfterId = 0,
		int $hasFailures = 0,
		int $continuation = -1,
		int $resumeDepth = -1,
		int $roundStartedAt = 0,
	): string
	{
		$object = BaseObject::loadById($objectId);
		if (!$object instanceof BaseObject)
		{
			return '';
		}

		$cursor = ServiceLocator::getInstance()
			->get(RightsRevokeSessionTerminator::class)
			->terminateAll($object, new RightsRevokeTerminationCursor(
				$resumeAfterId,
				$hasFailures === 1,
				$continuation < 0 ? null : $continuation === 1,
				$resumeDepth === -1 ? null : $resumeDepth,
				$roundStartedAt > 0 ? $roundStartedAt : null,
			))
		;
		if ($cursor === null)
		{
			return '';
		}

		if (!$cursor->isContinuation())
		{
			if ($attempt >= self::MAX_ATTEMPTS)
			{
				return '';
			}
			$attempt++;
		}

		// the interval of the next run, read by CAgent::ExecuteAgents() after this one
		global $pPERIOD;
		$pPERIOD = self::getInterval($cursor);

		return self::getName($objectId, $attempt, $cursor);
	}

	public static function getName(int $objectId, int $attempt, RightsRevokeTerminationCursor $cursor): string
	{
		$hasFailures = (int)$cursor->hasFailures;
		$continuation = (int)$cursor->isContinuation();

		$resumeAfterId = $cursor->resumeAfterId;
		$place = $cursor->resumeDepth === null
			? ''
			: ", {$cursor->resumeDepth}, " . (int)$cursor->roundStartedAt
		;

		return self::class
			. "::run({$objectId}, {$attempt}, {$resumeAfterId}, {$hasFailures}, {$continuation}{$place});"
		;
	}

	public static function getInterval(RightsRevokeTerminationCursor $cursor): int
	{
		return $cursor->isContinuation() ? self::CONTINUATION_INTERVAL : self::RETRY_INTERVAL;
	}

	private static function removeAgentsOf(int $objectId): void
	{
		// the comma after the id keeps the agents of the object 12 apart from those of the object 123
		$agents = \CAgent::GetList(['ID' => 'ASC'], [
			'MODULE_ID' => 'disk',
			'NAME' => self::class . "::run({$objectId},%",
		]);
		while ($agent = $agents->Fetch())
		{
			\CAgent::Delete((int)$agent['ID']);
		}
	}
}
