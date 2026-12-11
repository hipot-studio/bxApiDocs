<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Notification;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;

/**
 * Contract of a notification layer told about a finished run. Two implementations exist,
 * `Integration\Pull\RunNotifier` and `Integration\Im\RunCompletionNotifier`; the executor calls
 * both through this interface so a test can substitute either without touching the optional
 * module it wraps.
 */
interface RunFinishedNotifier
{
	public function notifyRunFinished(
		int $userId,
		int $runId,
		int $entityTypeId,
		RunStatus $status,
		int $foundGroups,
	): void;
}

