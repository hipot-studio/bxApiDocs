<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Sender\Avatar;

use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Internals\MailboxDirectoryTable;
use Bitrix\Mail\MailMessageUidTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;

/**
 * Tells which messages are live incoming ones in their own mailbox: a placement that is not deleted, not hidden
 * and belongs to the active generation, and no live placement in an outgoing folder. When the expected sender
 * is given, the message must also be from that address by the reading of SenderAddress.
 */
final class IncomingPlacementCheck
{
	private \Closure $fetchPlacements;

	/**
	 * @param \Closure|null $fetchPlacements fn(int[] $mailboxIds, int[] $messageIds, bool $withSender):
	 *                                       iterable<array{MESSAGE_ID, MAILBOX_ID, IS_OUTCOME, FIELD_FROM?}>
	 *                                       - live placements of the messages.
	 */
	public function __construct(?\Closure $fetchPlacements = null)
	{
		$this->fetchPlacements = $fetchPlacements ?? $this->fetchLivePlacements(...);
	}

	/**
	 * @param array<int, int> $mailboxIdByMessageId Mailbox the message is expected in, by message id.
	 * @param array<int, string> $senderByMessageId Normalized address the message is expected from, by message id.
	 * @return int[] Ids of the messages that are live and incoming in that mailbox.
	 */
	public function filterLive(array $mailboxIdByMessageId, array $senderByMessageId = []): array
	{
		$expected = [];
		foreach ($mailboxIdByMessageId as $messageId => $mailboxId)
		{
			$messageId = (int)$messageId;
			$mailboxId = (int)$mailboxId;
			if ($messageId > 0 && $mailboxId > 0)
			{
				$expected[$messageId] = $mailboxId;
			}
		}

		if ($expected === [])
		{
			return [];
		}

		$isOutcome = [];
		try
		{
			$rows = ($this->fetchPlacements)(
				array_values(array_unique($expected)),
				array_keys($expected),
				$senderByMessageId !== [],
			);
			foreach ($rows as $row)
			{
				$messageId = (int)($row['MESSAGE_ID'] ?? 0);
				if (!isset($expected[$messageId]) || (int)($row['MAILBOX_ID'] ?? 0) !== $expected[$messageId])
				{
					continue;
				}

				if (
					isset($senderByMessageId[$messageId])
					&& SenderAddress::normalize((string)($row['FIELD_FROM'] ?? '')) !== $senderByMessageId[$messageId]
				)
				{
					continue;
				}

				$isOutcome[$messageId] = ($isOutcome[$messageId] ?? false)
					|| (int)($row['IS_OUTCOME'] ?? 0) === MailboxDirectoryTable::ACTIVE
				;
			}
		}
		catch (\Throwable)
		{
			return [];
		}

		return array_keys(array_filter($isOutcome, static fn(bool $outcome): bool => !$outcome));
	}

	/**
	 * @param int[] $mailboxIds
	 * @param int[] $messageIds
	 */
	private function fetchLivePlacements(array $mailboxIds, array $messageIds, bool $withSender): iterable
	{
		$select = ['MESSAGE_ID', 'MAILBOX_ID', 'IS_OUTCOME' => 'DIRECTORY.IS_OUTCOME'];
		if ($withSender)
		{
			$select['FIELD_FROM'] = 'MESSAGE_TABLE.FIELD_FROM';
		}

		$query = MailMessageUidTable::query()
			->registerRuntimeField(
				new Reference(
					'DIRECTORY',
					MailboxDirectoryTable::class,
					Join::on('this.MAILBOX_ID', 'ref.MAILBOX_ID')
						->whereColumn('this.DIR_MD5', 'ref.DIR_MD5'),
					['join_type' => Join::TYPE_INNER],
				),
			)
			->setSelect($select)
			->addFilter('@MAILBOX_ID', $mailboxIds)
			->addFilter('@MESSAGE_ID', $messageIds)
			->addFilter('=DELETE_TIME', 0)
			->addFilter('!@IS_OLD', MailMessageUidTable::HIDDEN_STATUSES)
		;
		// The folders take the scope of the generation serving the mailbox, not its pointer alone
		QueryBuilder::addGenerationScope($query, $mailboxIds, '');
		QueryBuilder::addGenerationScope($query, $mailboxIds, 'DIRECTORY.');

		return $query->fetchAll();
	}
}
