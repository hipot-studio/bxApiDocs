<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\Main\Application;

final class InteractiveTurnStartLock
{
	private const LOCK_TIMEOUT = 5;

	public function execute(int $chatId, callable $callback): mixed
	{
		$lockKey = self::buildLockKey($chatId);
		if ($lockKey === null)
		{
			return null;
		}

		$connection = Application::getConnection();
		if (!$connection->lock($lockKey, self::LOCK_TIMEOUT))
		{
			return null;
		}

		try
		{
			return $callback();
		}
		finally
		{
			$connection->unlock($lockKey);
		}
	}

	public static function buildLockKey(int $chatId): ?string
	{
		return $chatId > 0 ? "aiassistant_turn_start_{$chatId}" : null;
	}
}
