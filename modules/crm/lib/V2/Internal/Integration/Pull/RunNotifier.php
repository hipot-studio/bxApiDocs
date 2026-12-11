<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Pull;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifier;
use Bitrix\Main\Loader;

/**
 * Second notification layer: a `pull` event to a page the initiator still has open (EVT-02).
 * The only class of the delivery that knows about the `pull` module; its types never leave here.
 */
final class RunNotifier implements RunFinishedNotifier
{
	public function notifyRunFinished(
		int $userId,
		int $runId,
		int $entityTypeId,
		RunStatus $status,
		int $foundGroups,
	): void
	{
		if ($userId <= 0 || !Loader::includeModule('pull'))
		{
			// Pull is optional: without it the run still finishes, the user just sees the result later.
			return;
		}

		\Bitrix\Pull\Event::add($userId, [
			'module_id' => 'crm',
			'command' => 'duplicateSearch.runFinished',
			'params' => [
				'runId' => $runId,
				'entityTypeId' => $entityTypeId,
				// The wire vocabulary of run states is one and the same everywhere: state, not status.
				'state' => $status->value,
				'foundGroups' => $foundGroups,
			],
		]);
	}
}

