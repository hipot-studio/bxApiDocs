<?php

declare(strict_types=1);

namespace Bitrix\AI\Model;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;

/**
 * Decides once per connection and hit whether the session stores 4-byte UTF-8 as is.
 *
 * The session charsets are measured, not taken from the settings: after_connect may run SET NAMES,
 * which neither .settings.php nor the client library knows about.
 */
final class EmojiTextModeResolver
{
	/** @var \WeakMap<Connection, EmojiTextMode>|null */
	private static ?\WeakMap $modes = null;

	public static function forConnection(Connection $connection): EmojiTextMode
	{
		if ($connection->getType() !== 'mysql')
		{
			return EmojiTextMode::Raw;
		}

		self::$modes ??= new \WeakMap();
		if (!isset(self::$modes[$connection]))
		{
			self::$modes[$connection] = self::queryMode($connection);
		}

		return self::$modes[$connection];
	}

	/**
	 * @internal for tests after SET NAMES
	 */
	public static function reset(): void
	{
		self::$modes = null;
	}

	private static function queryMode(Connection $connection): EmojiTextMode
	{
		try
		{
			$row = $connection->query(
				'SELECT @@character_set_client AS C, @@character_set_connection AS N, @@character_set_results AS R'
			)->fetch();
		}
		catch (SqlQueryException)
		{
			return EmojiTextMode::fromSessionCharsets(null, null, null);
		}

		return EmojiTextMode::fromSessionCharsets($row['C'] ?? null, $row['N'] ?? null, $row['R'] ?? null);
	}
}
