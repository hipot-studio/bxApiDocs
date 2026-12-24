<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\MessageList;

use Bitrix\Mail\Public\Service\Message\Conversation\Dto\ConversationItem;
use Bitrix\Main\Type\DateTime;

// Keep the nested message folder for actions even though the row does not display it.
final class ConversationItemRowBuilder
{
	public function __construct(
		private readonly MessageRowBuilder $messageRowBuilder,
	)
	{
	}

	/**
	 * @param array $item One element of a portion of the expansion
	 * @param array|null $messageRow Row of the plain list of that message, null while it is unreadable
	 * @param DirectoryFlags|null $directory Flags of the folder of the element, null while it does not
	 *                                       resolve on this screen
	 * @return array|null null for an element the screen draws no row for
	 */
	public function build(array $item, ?array $messageRow = null, ?DirectoryFlags $directory = null): ?array
	{
		return (string)($item['kind'] ?? '') === ConversationItem::KIND_MESSAGE
			? $this->buildMessage($item, $messageRow, $directory)
			: null
		;
	}

	private function buildMessage(array $item, ?array $messageRow, ?DirectoryFlags $directory): ?array
	{
		$messageId = (int)($item['messageId'] ?? 0);
		if ($messageId <= 0)
		{
			return null;
		}

		$listRow = $messageRow ?? $this->rowOfAnUnreadableMessage($messageId, (array)($item['message'] ?? []));
		$row = $this->messageRowBuilder->build(
			$listRow,
			$directory ?? new DirectoryFlags(),
			$this->messageRowBuilder->buildSliderOptions(),
		);

		if ($directory === null)
		{
			// Only a folder known to this screen can determine whether to show a star.
			$row['favoriteAvailable'] = false;
		}

		return [
			'kind' => ConversationItem::KIND_MESSAGE,
			'id' => (string)($item['id'] ?? ''),
			'rowId' => (string)$row['id'],
			'messageId' => $messageId,
			'matched' => (bool)($item['matched'] ?? false),
			'dirPath' => (string)(((array)($item['folder'] ?? []))['path'] ?? ''),
			'row' => $row,
		];
	}

	/**
	 * Messages can disappear between reads; preserve their position using the available identity fields.
	 *
	 * @param array $message Message of the element: the lightweight contract of the mobile client, or the
	 *                       identity of the message alone when the portion was asked for without the content
	 */
	private function rowOfAnUnreadableMessage(int $messageId, array $message): array
	{
		$mailboxId = (int)($message['mailboxId'] ?? 0);
		$date = (int)($message['date'] ?? 0);

		return [
			'UID_ID' => $this->readUidId($message, $mailboxId),
			'MAILBOX_ID' => $mailboxId,
			'MESSAGE_ID' => $messageId,
			'DIR_MD5' => '',
			'IS_SEEN' => ($message['isRead'] ?? false) ? 'Y' : 'N',
			'IS_OLD' => 'N',
			'SUBJECT' => (string)($message['subject'] ?? ''),
			'BODY' => '',
			'FIELD_FROM' => '',
			'FIELD_TO' => '',
			'ATTACHMENTS' => (int)($message['withAttachments'] ?? 0),
			'INTERNALDATE' => $date > 0 ? DateTime::createFromTimestamp($date) : '',
		];
	}

	private function readUidId(array $message, int $mailboxId): string
	{
		$rowId = (string)($message['uidId'] ?? '');
		$suffix = '-' . $mailboxId;

		return str_ends_with($rowId, $suffix) ? substr($rowId, 0, -strlen($suffix)) : '';
	}
}
