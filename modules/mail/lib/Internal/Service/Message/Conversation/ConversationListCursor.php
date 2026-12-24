<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Message\Conversation;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

final class ConversationListCursor
{
	public const ROW_CONVERSATION = 'c';
	public const ROW_DRAFT = 'd';

	private const MAX_LIST_CURSOR_LENGTH = 256;

	public static function encode(int $timestamp, string $row, int $id): string
	{
		return base64_encode(Json::encode([
			'd' => $timestamp,
			't' => $row,
			'i' => $id,
		]));
	}

	/** The page-limit exemption accepts only bounded list cursors. */
	public static function isListCursor(string $cursor): bool
	{
		return strlen($cursor) <= self::MAX_LIST_CURSOR_LENGTH && self::decode($cursor) !== null;
	}

	/** @return array{date: DateTime, id: int, row: string}|null */
	public static function decode(?string $cursor): ?array
	{
		if ($cursor === null || $cursor === '')
		{
			return null;
		}

		$decoded = base64_decode($cursor, true);
		if ($decoded === false)
		{
			return null;
		}

		try
		{
			$payload = Json::decode($decoded);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (
			!is_array($payload)
			|| !isset($payload['d'], $payload['t'], $payload['i'])
			|| !is_int($payload['d'])
			|| !is_int($payload['i'])
			|| !in_array($payload['t'], [self::ROW_CONVERSATION, self::ROW_DRAFT], true)
		)
		{
			return null;
		}

		return [
			'date' => DateTime::createFromTimestamp($payload['d']),
			'id' => $payload['i'],
			'row' => $payload['t'],
		];
	}
}
