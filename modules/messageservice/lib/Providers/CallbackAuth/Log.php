<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Data\Cache;

/**
 * Neutral journal of refused callbacks and failed re-registrations.
 *
 * A line carries the sender, the category or stage and the attempt only: no token, no request
 * body and no provider error text reach the journal.
 */
final class Log
{
	public const CATEGORY_DENIED = 'denied';
	public const CATEGORY_LEGACY = 'legacy';
	public const CATEGORY_HOST_NOT_CONFIGURED = 'host-not-configured';

	public const STAGE_CALLBACK_SET = 'callback/set';
	public const STAGE_CALLBACK_ADD = 'callback/add';

	private const MODULE_ID = 'messageservice';

	private const THROTTLE_TTL = 60;
	private const THROTTLE_DIR = '/messageservice/callback_auth_log';

	/** @var callable|null */
	private static $writer = null;

	public static function setWriter(?callable $writer): void
	{
		self::$writer = $writer;
		Cache::clearCache(true, self::THROTTLE_DIR);
	}

	public function line(string $senderId, string $category, int $attempt): string
	{
		return sprintf('callback auth: sender=%s category=%s attempt=%d', $senderId, $category, $attempt);
	}

	/**
	 * Anonymous requests produce these lines, so a sender and category get at most one line a minute: a flood of
	 * refused callbacks must not grow the shared journal or queue on its lock.
	 */
	public function neutral(string $senderId, string $category, int $attempt): void
	{
		if ($this->isThrottled($senderId . ':' . $category))
		{
			return;
		}

		$this->write($this->line($senderId, $category, $attempt));
	}

	public function registrationError(string $senderId, string $stage, int $attempt): void
	{
		$this->write(
			sprintf('callback registration: sender=%s stage=%s attempt=%d', $senderId, $stage, $attempt)
		);
	}

	private function isThrottled(string $key): bool
	{
		$cache = Cache::createInstance();
		if ($cache->initCache(self::THROTTLE_TTL, $key, self::THROTTLE_DIR))
		{
			return true;
		}

		$cache->startDataCache();
		$cache->endDataCache(['logged' => true]);

		return false;
	}

	private function write(string $line): void
	{
		if (self::$writer !== null)
		{
			(self::$writer)($line);

			return;
		}

		AddMessage2Log($line, self::MODULE_ID, 0);
	}
}
