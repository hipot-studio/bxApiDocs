<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main;

/**
 * Check errors that tell the poll agent how to handle a failed check.
 * The instruction is kept in the custom data of the error, so the check keeps its usual result
 * and the error codes of the external system.
 */
final class PollError
{
	private const RETRY_AFTER = 'pollRetryAfter';
	private const STOP = 'pollStop';
	private const UNAVAILABLE = 'pollUnavailable';

	/**
	 * Error that stops polling of the pay system until the next run, for example until the account is signed in again.
	 */
	public static function stop(string $message, int|string $code = 0, ?array $customData = null): Main\Error
	{
		return self::create($message, $code, $customData, [self::STOP => true]);
	}

	/**
	 * Error of an unavailable external system rather than of the record.
	 */
	public static function unavailable(string $message, int|string $code = 0, ?array $customData = null): Main\Error
	{
		return self::create($message, $code, $customData, [self::UNAVAILABLE => true]);
	}

	/**
	 * Error with the pause the external system asks for: polling of all records of the pay system is paused
	 * for this time, and the record is not checked earlier. Zero seconds mean the default pause.
	 */
	public static function retryAfter(
		string $message,
		int $seconds,
		int|string $code = 0,
		?array $customData = null,
	): Main\Error
	{
		return self::create($message, $code, $customData, [self::RETRY_AFTER => max(0, $seconds)]);
	}

	public static function isStop(Main\Result $result): bool
	{
		return self::hasFlag($result, self::STOP);
	}

	public static function isUnavailable(Main\Result $result): bool
	{
		return self::hasFlag($result, self::UNAVAILABLE);
	}

	/**
	 * @return int|null Seconds requested by the external system, or null when no pause is requested.
	 */
	public static function getRetryAfter(Main\Result $result): ?int
	{
		foreach ($result->getErrors() as $error)
		{
			$customData = $error->getCustomData();
			if (is_array($customData) && isset($customData[self::RETRY_AFTER]))
			{
				return max(0, (int)$customData[self::RETRY_AFTER]);
			}
		}

		return null;
	}

	private static function create(string $message, int|string $code, ?array $customData, array $flags): Main\Error
	{
		return new Main\Error($message, $code, array_merge($customData ?? [], $flags));
	}

	private static function hasFlag(Main\Result $result, string $key): bool
	{
		foreach ($result->getErrors() as $error)
		{
			$customData = $error->getCustomData();
			if (is_array($customData) && ($customData[$key] ?? false) === true)
			{
				return true;
			}
		}

		return false;
	}
}
