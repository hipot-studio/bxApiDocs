<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Send;

use Bitrix\AiAssistant\RemoteMcp\Contract\McpSelectionContract;

/**
 * Normalizes the set of MCP connections a client sends along with a message.
 *
 * The messenger does not know which connections exist — that is the business of the assistant —
 * so only values that cannot be a selection at all are rejected. The order the client sent is
 * kept: an assistant that reads a single connection takes the first element of the set.
 */
final class CopilotMcpAuthIds
{
	public const DEFAULT_LIMIT = 50;

	/**
	 * @return list<int>|null Null for a value that is not a list of positive ids or is too long.
	 */
	public static function normalize(mixed $value): ?array
	{
		if (!is_array($value) || !array_is_list($value) || count($value) > self::getLimit())
		{
			return null;
		}

		$authIds = [];
		foreach ($value as $authId)
		{
			if (!is_numeric($authId) || (int)$authId <= 0)
			{
				return null;
			}

			if (!in_array((int)$authId, $authIds, true))
			{
				$authIds[] = (int)$authId;
			}
		}

		return $authIds;
	}

	public static function getLimit(): int
	{
		return self::resolveLimit(McpSelectionContract::class . '::MAX_AUTH_IDS');
	}

	/**
	 * The limit of the assistant is asked by the name of its constant, not by the loaded module:
	 * on a portal with an older aiassistant the class exists without this constant, and reading it
	 * directly would be a fatal error.
	 */
	private static function resolveLimit(string $constant): int
	{
		return defined($constant) ? (int)constant($constant) : self::DEFAULT_LIMIT;
	}
}
