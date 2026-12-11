<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Im;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifier;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * Third notification layer: a personal notification in the portal's notification center, sent on
 * every run completion regardless of how long the run took or whether the initiator is still in CRM.
 * The only class of the delivery that knows about the `im` module; its types never leave here.
 */
final class RunCompletionNotifier implements RunFinishedNotifier
{
	public function notifyRunFinished(
		int $userId,
		int $runId,
		int $entityTypeId,
		RunStatus $status,
		int $foundGroups,
	): void
	{
		if ($userId <= 0 || !$this->canSend())
		{
			// Im is optional: the run finishes and the other two notification layers work anyway.
			return;
		}

		$message = $this->buildMessage($status, $foundGroups, $entityTypeId);
		if ($message === null)
		{
			return;
		}

		\CIMNotify::Add([
			'TO_USER_ID' => $userId,
			// The initiator started the run and is its own recipient: the notification is system-wide,
			// not sent by another person.
			'FROM_USER_ID' => $userId,
			'NOTIFY_EVENT' => 'other',
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => 'crm',
			'NOTIFY_TAG' => 'CRM|DUPLICATE_SEARCH|' . $runId,
			'NOTIFY_MESSAGE' => $message,
		]);
	}

	private function buildMessage(RunStatus $status, int $foundGroups, int $entityTypeId): ?string
	{
		$listUrl = Container::getInstance()->getRouter()->getItemListUrl($entityTypeId);
		$replace = [
			'#GROUPS#' => $foundGroups,
			'#URL#' => $listUrl === null ? '' : $listUrl->getUri(),
		];

		return match ($status)
		{
			RunStatus::Done => Loc::getMessage('CRM_DUPLICATE_SEARCH_NOTIFY_DONE', $replace),
			RunStatus::Stopped => Loc::getMessage('CRM_DUPLICATE_SEARCH_NOTIFY_STOPPED', $replace),
			RunStatus::Failed => Loc::getMessage('CRM_DUPLICATE_SEARCH_NOTIFY_FAILED', $replace),
			// Cancelled means the initiator is gone: there is nobody to notify.
			default => null,
		};
	}

	private function canSend(): bool
	{
		return Loader::includeModule('im');
	}
}

