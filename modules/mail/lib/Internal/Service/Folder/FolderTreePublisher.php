<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Internals\MailboxAccessTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Loader;

/**
 * Tells every employee of a mailbox that its folder tree changed, so the web and the mobile client reread
 * it; the counters event that follows rebuilds the left menu of the web the usual way.
 */
final class FolderTreePublisher
{
	public const COMMAND = 'mailboxFoldersChanged';

	public const ACTION_CREATED = 'created';

	public const ACTIONS = [
		self::ACTION_CREATED,
	];

	private readonly \Closure $isPullAvailable;
	private readonly \Closure $recipients;
	private readonly \Closure $send;
	private readonly \Closure $sendCounters;

	/**
	 * @param null|\Closure(): bool $isPullAvailable
	 * @param null|\Closure(int): int[] $recipients the users of the mailbox
	 * @param null|\Closure(int[], array): void $send user ids, the message of the event
	 * @param null|\Closure(int): void $sendCounters mailbox id
	 */
	public function __construct(
		?\Closure $isPullAvailable = null,
		?\Closure $recipients = null,
		?\Closure $send = null,
		?\Closure $sendCounters = null,
	)
	{
		$this->isPullAvailable = $isPullAvailable ?? static fn (): bool => Loader::includeModule('pull');
		$this->recipients = $recipients ?? self::recipientsOf(...);
		$this->send = $send ?? self::sendEvent(...);
		$this->sendCounters = $sendCounters ?? self::sendCountersEvent(...);
	}

	/**
	 * @throws ArgumentException for an action outside ACTIONS
	 */
	public function publish(int $mailboxId, int $dirId, string $action): void
	{
		if (!in_array($action, self::ACTIONS, true))
		{
			throw new ArgumentException('Unknown folder tree action', 'action');
		}

		if (!($this->isPullAvailable)())
		{
			return;
		}

		// The counters event of the mailbox flushes the pull queue at once, so it goes first and the change of the
		// tree waits in the queue for the end of the hit
		($this->sendCounters)($mailboxId);

		$userIds = ($this->recipients)($mailboxId);
		if ($userIds !== [])
		{
			($this->send)($userIds, [
				'module_id' => 'mail',
				'command' => self::COMMAND,
				'params' => [
					'mailboxId' => $mailboxId,
					'dirId' => $dirId,
					'action' => $action,
				],
			]);
		}
	}

	/**
	 * The owner and the users the mailbox is shared with; a mailbox is shared with users only, by U-codes.
	 *
	 * @return int[]
	 */
	public static function recipientsOf(int $mailboxId): array
	{
		$userIds = [];

		$mailbox = MailboxTable::getRow(['select' => ['USER_ID'], 'filter' => ['=ID' => $mailboxId]]);
		if ((int)($mailbox['USER_ID'] ?? 0) > 0)
		{
			$userIds[(int)$mailbox['USER_ID']] = true;
		}

		$rows = MailboxAccessTable::getList([
			'select' => ['ACCESS_CODE'],
			'filter' => ['=MAILBOX_ID' => $mailboxId],
		]);
		while ($row = $rows->fetch())
		{
			if (preg_match('/^U(\d+)$/', (string)$row['ACCESS_CODE'], $matches) && (int)$matches[1] > 0)
			{
				$userIds[(int)$matches[1]] = true;
			}
		}

		return array_keys($userIds);
	}

	/**
	 * The pull module sends the queue after the hit, so the clients hear of a change only once it is committed.
	 */
	private static function sendEvent(array $userIds, array $message): void
	{
		\Bitrix\Pull\Event::add($userIds, $message);
	}

	private static function sendCountersEvent(int $mailboxId): void
	{
		// The counters of the left menu are counted for the current user; an agent has none
		if (!is_object($GLOBALS['USER'] ?? null))
		{
			return;
		}

		$engine = Mailbox::createInstance($mailboxId, false);
		if ($engine instanceof Mailbox)
		{
			$engine->sendCountersEvent();
		}
	}
}
