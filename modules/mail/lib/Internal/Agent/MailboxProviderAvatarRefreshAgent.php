<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Agent;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\AvatarResourceService;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderAvatarDownloader;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderAvatarLocator;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderAvatarRefresher;
use Bitrix\Mail\Internal\Service\Mailbox\Avatar\ProviderRequestDeadline;
use Bitrix\Main\Application;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Checks the imported pictures of the mailboxes against the accounts they came from, once a week each. A run
 * takes the few resources checked longest ago and starts a check only while the rest of its time holds one more;
 * the check time of a resource, moved by every finished check, is the only cursor of the walk.
 *
 * Every check is handed the deadline of the run, so its requests to the provider — the renewal of the token,
 * the profile and the download — end by TIME_BUDGET seconds after the start of the run; what the run spends on
 * the portal itself (the database, the processing of the picture) comes on top. A check the deadline cut short
 * ends as a temporary refusal.
 */
final class MailboxProviderAvatarRefreshAgent
{
	public const CHECK_INTERVAL = 604800;
	public const BATCH_SIZE = 10;
	public const TIME_BUDGET = 30;

	/**
	 * Seconds a check is expected to take before one has shown otherwise: the profile and the download of the
	 * portrait waiting out their limits once. An estimate, not the bound: the deadline of the run bounds every
	 * check, while the estimate keeps a check from starting where the deadline would likely cut it short, so a
	 * check that took longer raises the expectation for the rest of the run.
	 */
	public const CHECK_COST = ProviderAvatarLocator::PROFILE_TIME_BUDGET + ProviderAvatarDownloader::TIME_BUDGET;
	public const PERIOD = 3600;
	public const BACKLOG_PERIOD = 600;

	/** Another write held the mailbox: it stays due and is taken again by the next run. */
	private const RETRIED_OUTCOMES = [
		ProviderAvatarRefresher::OUTCOME_BUSY,
		ProviderAvatarRefresher::OUTCOME_SUPERSEDED,
	];

	public static function getName(): string
	{
		return self::class . '::run();';
	}

	public static function run(): string
	{
		if (!Feature::isMailboxProviderAvatarAvailable())
		{
			return self::getName();
		}

		$resources = new AvatarResourceService();
		$refresher = new ProviderAvatarRefresher($resources);
		$backlog = self::processBatch(
			$resources->findDueProviderResources(...),
			static fn(int $mailboxId, ProviderRequestDeadline $deadline): Result
				=> $refresher->refresh($mailboxId, null, $deadline),
			static function (int $resourceId) use ($resources): void {
				$resources->touchProviderCheck($resourceId);
			},
			static fn(): float => microtime(true),
			static fn(\Throwable $exception) => Application::getInstance()
				->getExceptionHandler()
				->writeToLog($exception),
		);
		self::planNextRun($backlog);

		return self::getName();
	}

	/**
	 * The queued resource is marked checked after every finished refresh of its mailbox, a failed one included,
	 * unless the refresh has taken care of it itself: the refresher marks only the resource the mailbox points to,
	 * and a resource the mailbox no longer points to would otherwise keep the head of the queue.
	 *
	 * A run the time cut short asks for the shorter period only when its checks worked: a provider that fails or
	 * hangs is not asked again in ten minutes.
	 *
	 * @param callable $refresh fn(int $mailboxId, ProviderRequestDeadline $deadline): Result
	 * @param callable $clock fn(): int|float — the time of the portal in seconds, the deadline of the run kept on it
	 *
	 * @return bool whether due resources are left over for the next run
	 */
	private static function processBatch(
		callable $findDue,
		callable $refresh,
		callable $touch,
		callable $clock,
		callable $logException,
	): bool
	{
		$startedAt = $clock();
		$deadline = new ProviderRequestDeadline($startedAt + self::TIME_BUDGET, \Closure::fromCallable($clock));
		try
		{
			$due = $findDue(
				DateTime::createFromTimestamp((int)floor($startedAt - self::CHECK_INTERVAL)),
				self::BATCH_SIZE,
			);
		}
		catch (\Throwable $exception)
		{
			self::log($logException, $exception);

			return false;
		}

		$expectedCost = self::CHECK_COST;
		$failed = false;
		foreach ($due as $item)
		{
			$checkStartedAt = $clock();
			if ($checkStartedAt - $startedAt + $expectedCost > self::TIME_BUDGET)
			{
				return !$failed;
			}

			$data = [];
			try
			{
				$result = $refresh((int)$item['mailboxId'], $deadline);
				$data = $result instanceof Result ? $result->getData() : [];
			}
			catch (\Throwable $exception)
			{
				self::log($logException, $exception);
			}
			$expectedCost = max($expectedCost, $clock() - $checkStartedAt);
			$outcome = $data['outcome'] ?? null;
			$failed = $failed || $outcome === null || $outcome === ProviderAvatarRefresher::OUTCOME_FAILED;

			$resourceId = (int)$item['resourceId'];
			if (
				!in_array($outcome, self::RETRIED_OUTCOMES, true)
				&& (int)($data['resourceId'] ?? 0) !== $resourceId
			)
			{
				try
				{
					$touch($resourceId);
				}
				catch (\Throwable $exception)
				{
					self::log($logException, $exception);
				}
			}
		}

		return count($due) >= self::BATCH_SIZE;
	}

	private static function planNextRun(bool $backlog): void
	{
		global $pPERIOD;
		$pPERIOD = $backlog ? self::BACKLOG_PERIOD : self::PERIOD;
	}

	private static function log(callable $logException, \Throwable $exception): void
	{
		try
		{
			$logException($exception);
		}
		catch (\Throwable)
		{
			// A broken journal must not cost the rest of the batch.
		}
	}
}
