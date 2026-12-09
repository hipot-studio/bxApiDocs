<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Agent;

use Bitrix\Bizproc\Internal\Service\AiAgentGrid\LaunchConfirmationService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

/**
 * Periodic cleanup of the AI agent copies whose launch was neither confirmed by the setup wizard nor abandoned
 * explicitly: the tab was closed, the network was gone or an old client never reported the exit.
 *
 * The explicit exit deletes a copy at once and does not depend on this agent at all. The agent is the safety net
 * only: it takes the copies marked earlier than {@see self::TTL_SECONDS} ago and hands them to
 * {@see LaunchConfirmationService::cleanupExpired()}, which owns the claim of a marker, the orphan markers and the
 * postponing of a copy that failed to go. A copy that never carried the marker - one launched before the release
 * or confirmed already - is never selected. A run is bounded by time, {@see self::PASS_SECONDS}, not by a number of
 * copies: agents of a portal without cron run on hits.
 *
 * One instance of the agent runs under a stable name once a day, every {@see self::PERIOD_SECONDS} seconds, so an
 * abandoned copy goes within one period after its {@see self::TTL_SECONDS} has run out: 24 to 48 hours after its
 * marker. The pass is an internal system context and reads neither $USER nor CurrentUser.
 */
final class AbandonedAiAgentLaunchCleanupAgent
{
	/**
	 * Interval of the schedule, once a day; mirrored by install/migrations/agents.php and by the updater.
	 */
	public const PERIOD_SECONDS = 86400;

	/**
	 * Age of the marker a copy is considered abandoned at.
	 */
	public const TTL_SECONDS = 86400;

	/**
	 * Budget of one run: no copy is taken after it, the rest is left for the next run, the oldest first.
	 */
	public const PASS_SECONDS = 3.0;

	public function __construct(
		private readonly LaunchConfirmationService $launchConfirmationService,
	) {}

	/**
	 * Entry point of the schedule; the name of the agent is returned even when the pass failed, so a failure of
	 * one run never removes the schedule. The platform calls it statically, so the agent is composed here: it is
	 * the only place the agent takes its service out of the service locator.
	 */
	public static function runAgent(): string
	{
		try
		{
			(new self(ServiceLocator::getInstance()->get(LaunchConfirmationService::class)))->run();
		}
		catch (\Throwable)
		{
			// The next run repeats the pass; a copy that failed to go is journaled by the service itself.
		}

		return __METHOD__ . '();';
	}

	/**
	 * Runs one pass over the copies marked earlier than TTL before $now, bounded by $passSeconds of wall time.
	 *
	 * @return int the number of deleted copies
	 */
	public function run(?DateTime $now = null, ?float $passSeconds = null): int
	{
		$before = DateTime::createFromTimestamp(($now ?? new DateTime())->getTimestamp() - self::TTL_SECONDS);
		$deadline = hrtime(true) + ($passSeconds ?? self::PASS_SECONDS) * 1e9;

		return $this->launchConfirmationService->cleanupExpired($before, $deadline);
	}
}
