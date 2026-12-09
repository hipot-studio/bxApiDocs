<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

/**
 * Marks that bizproc itself is changing the members of a chat of a process, so the handler of the events of im
 * does not take that write for an invitation by a person. The scope belongs to one chat: a write into one chat
 * leaves an invitation into another chat recognized.
 *
 * Every new path by which the module writes the members of a chat goes through run().
 *
 * @internal
 */
final class ChatMembershipWriteScope
{
	/** @var array<int, int> depth of the open scopes by the id of the chat */
	private static array $depthByChatId = [];

	public static function run(int $chatId, callable $write): mixed
	{
		self::$depthByChatId[$chatId] = (self::$depthByChatId[$chatId] ?? 0) + 1;

		try
		{
			return $write();
		}
		finally
		{
			self::$depthByChatId[$chatId]--;
			if (self::$depthByChatId[$chatId] <= 0)
			{
				unset(self::$depthByChatId[$chatId]);
			}
		}
	}

	public static function isOpen(int $chatId): bool
	{
		return $chatId > 0 && (self::$depthByChatId[$chatId] ?? 0) > 0;
	}
}
