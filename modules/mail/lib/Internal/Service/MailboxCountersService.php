<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Helper\Message;
use Bitrix\Mail\Service\ScheduledMessage\ScheduledMessageService;
use Bitrix\Main;

class MailboxCountersService
{
	public function __construct(
		private readonly ScheduledMessageService $scheduledMessageService = new ScheduledMessageService(),
	)
	{
	}

	public function getCountersForUser(int $userId, ?int $mailboxId = null): array
	{
		if ($userId <= 0)
		{
			return ['total' => 0, 'mailboxes' => [], 'folders' => null, 'scheduled' => 0];
		}

		$perMailbox = [];
		foreach (Message::getCountersForUserMailboxes($userId) as $id => $row)
		{
			$perMailbox[(int)$id] = (int)($row['UNSEEN'] ?? 0);
		}

		$folders = null;
		if ($mailboxId)
		{
			try
			{
				$mailboxHelper = Mailbox::createInstance($mailboxId);
				if ($mailboxHelper instanceof Mailbox)
				{
					$folders = $mailboxHelper->getDirsWithUnseenMailCounters();
				}
			}
			catch (Main\ObjectException)
			{
			}
		}

		// No label counters here: the left menu gets them from the labelCountersUpdated pull command.
		return [
			'total' => (int)\CUserCounter::GetValue($userId, 'mail_unseen'),
			'mailboxes' => $perMailbox,
			'folders' => $folders,
			'scheduled' => $this->getScheduledCount($userId, $mailboxId),
		];
	}

	/**
	 * The section of scheduled letters lives inside one mailbox, so outside a mailbox there is no number to
	 * show: the menu of the all mail mode keeps the counter at zero instead of summing sections the reader
	 * has nowhere to open.
	 */
	private function getScheduledCount(int $userId, ?int $mailboxId): int
	{
		if ($mailboxId === null || $mailboxId <= 0 || !Feature::isScheduledMessageAvailable())
		{
			return 0;
		}

		$result = $this->scheduledMessageService->getSectionCount($userId, $mailboxId);

		return $result->isSuccess() ? (int)$result->getData()['count'] : 0;
	}
}
