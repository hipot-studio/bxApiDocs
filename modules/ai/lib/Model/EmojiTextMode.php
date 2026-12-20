<?php

declare(strict_types=1);

namespace Bitrix\AI\Model;

/**
 * How texts with 4-byte UTF-8 symbols are stored over a database connection.
 */
enum EmojiTextMode
{
	case Raw;
	case Encoded;

	/**
	 * A charset that is unknown, including a failed query, gives Encoded: it never corrupts data,
	 * and reading always decodes.
	 */
	public static function fromSessionCharsets(?string $client, ?string $connection, ?string $results): self
	{
		foreach ([$client, $connection, $results] as $charset)
		{
			if ($charset === null || strtolower($charset) !== 'utf8mb4')
			{
				return self::Encoded;
			}
		}

		return self::Raw;
	}
}
