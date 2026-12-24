<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\Message\Conversation;

use Bitrix\Main\Type\DateTime;

final class MessageIdentity
{
	/**
	 * Builds the message identity for a placement without reading its content.
	 *
	 * @param int $mailboxId
	 * @param int $messageId
	 * @param array{uidId: string, isSeen: bool, date: DateTime|null} $placement
	 * @return array{id: int, uidId: string, mailboxId: int, isRead: bool, date: int}
	 */
	public static function build(int $mailboxId, int $messageId, array $placement): array
	{
		$date = $placement['date'] ?? null;

		return [
			'id' => $messageId,
			'uidId' => $placement['uidId'] . '-' . $mailboxId,
			'mailboxId' => $mailboxId,
			'isRead' => $placement['isSeen'],
			'date' => $date instanceof DateTime ? $date->getTimestamp() : 0,
		];
	}

	/**
	 * Splits a grid row identifier built by {@see build()}, `{uidId}-{mailboxId}`.
	 *
	 * @param string $rowId
	 * @return array{uidId: string, mailboxId: string}|null null when the identifier is malformed
	 */
	public static function parseRowId(string $rowId): ?array
	{
		$separator = strrpos($rowId, '-');
		if ($separator === false || $separator === 0)
		{
			return null;
		}

		return [
			'uidId' => substr($rowId, 0, $separator),
			'mailboxId' => substr($rowId, $separator + 1),
		];
	}
}
