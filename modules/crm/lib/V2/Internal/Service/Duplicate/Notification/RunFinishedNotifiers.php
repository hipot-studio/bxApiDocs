<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Notification;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;

/**
 * Calls both finish-notification layers for a run that has just reached a terminal status, each
 * isolated from the other's failure (С2): a throw from one — the module is installed but the call
 * itself fails, as opposed to `Loader::includeModule()` returning `false`, which each layer
 * already handles on its own — must not skip the other layer, and must not propagate into a
 * caller that would otherwise mistake it for something unrelated (a failed pass, in
 * `SearchRunner`'s case).
 *
 * Both `SearchRunner` (a run finishing at the end of a pass) and `RunQueue` (a `Waiting` run
 * stopped before the agent ever took it) reach a terminal status this way (С3) and owe the
 * initiator the same two layers, so the isolation lives here once instead of being duplicated in
 * both callers.
 */
final class RunFinishedNotifiers
{
	public static function notifyBoth(
		RunFinishedNotifier $notifier,
		RunFinishedNotifier $personalNotifier,
		int $userId,
		int $runId,
		int $entityTypeId,
		RunStatus $status,
		int $foundGroups,
	): void
	{
		self::notifyOne($notifier, $userId, $runId, $entityTypeId, $status, $foundGroups);
		self::notifyOne($personalNotifier, $userId, $runId, $entityTypeId, $status, $foundGroups);
	}

	private static function notifyOne(
		RunFinishedNotifier $notifier,
		int $userId,
		int $runId,
		int $entityTypeId,
		RunStatus $status,
		int $foundGroups,
	): void
	{
		try
		{
			$notifier->notifyRunFinished($userId, $runId, $entityTypeId, $status, $foundGroups);
		}
		catch (\Throwable $exception)
		{
			// The run has already reached its terminal status; the other layer still gets its
			// chance regardless of what happened to this one.
			Container::getInstance()->getLogger('Agent')->error(
				'duplicate search run {runId} notification failed: {message}',
				['runId' => $runId, 'message' => $exception->getMessage()],
			);
		}
	}
}

