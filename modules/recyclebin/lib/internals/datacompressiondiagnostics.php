<?php

namespace Bitrix\Recyclebin\Internals;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB;
use Bitrix\Main\SystemException;
use Throwable;

final class DataCompressionDiagnostics
{
	private const FRAGMENT_LENGTH = 16;
	private const SAFE_MESSAGES = [
		SystemException::class => ['Invalid recyclebin data encoding.'],
		ArgumentException::class => ['The payload is longer than ' . DataCodec::MAX_PAYLOAD_LENGTH . ' bytes'],
	];

	public static function logFailure(
		int $id,
		Throwable $exception,
		string $connectionType,
		?string $rawData,
		?string $payload,
	): void
	{
		$class = explode("\0", get_class($exception), 2)[0];
		$safeText = 'compression_failed id=' . $id . ' class=' . $class;
		if ($exception instanceof DB\Exception)
		{
			$code = self::getDatabaseCode($exception, $connectionType);
			if ($code !== null)
			{
				$safeText .= ' db_code=' . $code;
			}
		}
		elseif ($rawData !== null && $payload !== null)
		{
			$message = $exception->getMessage();
			if (
				in_array($message, self::SAFE_MESSAGES[get_class($exception)] ?? [], true)
				&& !self::hasSnapshotFragment($message, $rawData)
				&& !self::hasSnapshotFragment($message, $payload)
			)
			{
				$safeText .= ' message=' . str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $message);
			}
		}

		AddMessage2Log($safeText, 'recyclebin', 0, false);
	}

	private static function getDatabaseCode(DB\Exception $exception, string $connectionType): ?string
	{
		$databaseMessage = $exception->getDatabaseMessage();
		if ($connectionType === 'mysql')
		{
			if (
				preg_match('/\A\(([1-9][0-9]{0,4})\) /', $databaseMessage, $matches) === 1
				&& (int)$matches[1] <= 65535
			)
			{
				return $matches[1];
			}
		}
		elseif ($connectionType === 'pgsql')
		{
			if (
				preg_match('/\A(?:ERROR|FATAL|PANIC):[ \t]+([0-9A-Z]{5}):[ \t]/', $databaseMessage, $matches) === 1
				&& $matches[1] !== '00000'
				&& preg_match(
					'/\G[^\r\n]*(?:ERROR|FATAL|PANIC):[ \t]+[0-9A-Z]{5}:[ \t]/',
					$databaseMessage,
					offset: strlen($matches[0]),
				) === 0
			)
			{
				return $matches[1];
			}
		}

		return null;
	}

	private static function hasSnapshotFragment(string $message, string $snapshot): bool
	{
		$length = strlen($snapshot);
		if ($length === 0)
		{
			return false;
		}
		if ($length < self::FRAGMENT_LENGTH)
		{
			return str_contains($message, $snapshot);
		}

		$lastOffset = strlen($message) - self::FRAGMENT_LENGTH;
		for ($offset = 0; $offset <= $lastOffset; $offset++)
		{
			if (str_contains($snapshot, substr($message, $offset, self::FRAGMENT_LENGTH)))
			{
				return true;
			}
		}

		return false;
	}
}
