<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Helper\Message\Loader\MessageFilter;
use Bitrix\Mail\Helper\Message\Loader\MessageLoader;
use Bitrix\Mail\Helper\Message\Loader\QueryBuilder;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\MailMessageTable;
use Bitrix\Mail\Public\Service\Message\Conversation\MessageIdentity;
use Bitrix\Main\Type\DateTime;

final class MessageListRowReader
{
	private const UNSHOWN_FIELDS = ['BODY', 'HEADER'];

	/**
	 * @param MessageFilter $filter Narrows the reading the way its caller narrows the page it builds
	 * @param int[] $messageIds
	 * @param array<int, string> $rowIds Row of the grid a message is to be read as, `{uidId}-{mailboxId}`,
	 *                                   by the identifier of the message; see {@see foldByMessage()}
	 * @return array<int, array> rows by the identifier of the message
	 */
	public function readRows(MessageFilter $filter, array $messageIds, array $rowIds = []): array
	{
		$messageIds = array_values(array_filter(array_unique(array_map('intval', $messageIds))));
		if ($messageIds === [])
		{
			return [];
		}

		$query = QueryBuilder::buildWebMessagesDetailsQuery($messageIds, $filter->getArray());
		$uidIds = [];
		foreach ($messageIds as $messageId)
		{
			$rowParts = MessageIdentity::parseRowId($rowIds[$messageId] ?? '');
			if ($rowParts === null)
			{
				$uidIds = [];
				break;
			}
			$uidIds[] = $rowParts['uidId'];
		}
		if ($uidIds !== [])
		{
			$query->whereIn('MESSAGE_UID.ID', array_values(array_unique($uidIds)));
		}

		$query->setSelect(array_filter(
			$query->getSelect(),
			static fn(mixed $field): bool => !in_array($field, self::UNSHOWN_FIELDS, true),
		));

		return MessageLoader::decorateListRows(
			MessageLoader::prepareBindings(
				$this->readBodiesOfUntitled($this->foldByMessage($query->fetchAll(), $rowIds)),
			),
			$filter->getUserId(),
			$filter->needsAttachmentsStack(),
		);
	}

	/**
	 * Read bodies only for empty subjects, matching the plain row subject fallback.
	 *
	 * @param array<int, array> $rows rows by the identifier of the message
	 * @return array<int, array>
	 */
	private function readBodiesOfUntitled(array $rows): array
	{
		$messageIds = [];
		foreach ($rows as $messageId => $row)
		{
			if (trim((string)($row['SUBJECT'] ?? '')) === '')
			{
				$messageIds[] = (int)$messageId;
			}
		}

		if ($messageIds === [])
		{
			return $rows;
		}

		$bodies = MailMessageTable::getList([
			'select' => ['ID', 'BODY'],
			'filter' => ['@ID' => $messageIds],
		]);
		while ($body = $bodies->fetch())
		{
			$rows[(int)$body['ID']]['BODY'] = (string)$body['BODY'];
		}

		return $rows;
	}

	/**
	 * @param int[] $messageIds
	 * @return array<int, array{MESSAGE_ID: int, MAILBOX_ID: int, MAILBOX_EMAIL: string, FIELD_FROM: string,
	 *     FIELD_TO: string}> fields by the identifier of the message; a message of another mailbox is not read
	 */
	public function readAddressFields(int $mailboxId, array $messageIds): array
	{
		$messageIds = array_values(array_filter(array_unique(array_map('intval', $messageIds))));
		if ($messageIds === [])
		{
			return [];
		}

		$fields = [];
		$rows = MailMessageTable::getList([
			'select' => ['ID', 'MAILBOX_ID', 'MAILBOX_EMAIL' => 'MAILBOX.EMAIL', 'FIELD_FROM', 'FIELD_TO'],
			'filter' => [
				'=MAILBOX_ID' => $mailboxId,
				'@ID' => $messageIds,
			],
		]);
		while ($row = $rows->fetch())
		{
			$fields[(int)$row['ID']] = [
				'MESSAGE_ID' => (int)$row['ID'],
				'MAILBOX_ID' => (int)$row['MAILBOX_ID'],
				'MAILBOX_EMAIL' => (string)$row['MAILBOX_EMAIL'],
				'FIELD_FROM' => (string)$row['FIELD_FROM'],
				'FIELD_TO' => (string)$row['FIELD_TO'],
			];
		}

		return $fields;
	}

	// Compare rows against the previous opening: rendering overwrites the stored timestamp.
	public function readDateLastOpening(int $mailboxId): int
	{
		$row = MailEntityOptionsTable::getList([
			'select' => ['DATE_INSERT'],
			'filter' => [
				'=MAILBOX_ID' => $mailboxId,
				'=ENTITY_TYPE' => 'MAILBOX',
				'=ENTITY_ID' => $mailboxId,
				'=PROPERTY_NAME' => 'LAST_MAIL_OPENING',
			],
		])->fetch();

		return (int)makeTimeStamp($row['DATE_INSERT'] ?? new DateTime());
	}

	/**
	 * Prefer the selected placement and its read state over newer copies in Bin or Spam.
	 * If that placement disappears, omit the message; deleting a substituted Bin copy is permanent.
	 *
	 * @param array<int, string> $rowIds row of the grid by the identifier of the message
	 * @return array<int, array> rows by the identifier of the message
	 */
	private function foldByMessage(array $rows, array $rowIds): array
	{
		$messages = [];

		foreach ($rows as $row)
		{
			$messageId = (int)$row['MESSAGE_ID'];
			if (isset($rowIds[$messageId]))
			{
				if ($rowIds[$messageId] === $row['UID_ID'] . '-' . $row['MAILBOX_ID'])
				{
					$messages[$messageId] = $row;
				}

				continue;
			}

			if (!isset($messages[$messageId]))
			{
				$messages[$messageId] = $row;

				continue;
			}

			$messages[$messageId]['IS_SEEN'] = max($messages[$messageId]['IS_SEEN'], $row['IS_SEEN']);
		}

		return $messages;
	}
}
