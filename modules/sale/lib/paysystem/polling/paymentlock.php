<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main\Application;

/**
 * Lock of a polled payment, reentrant within the process.
 * The poll agent holds it for the whole poll of a record, and the pay system check called by the agent takes it again.
 * Nested GET_LOCK of one name behaves differently on MySQL 5.6, MySQL 5.7+ and PostgreSQL, so a repeated acquire
 * in the same process only increments the counter and does not reach the database.
 */
final class PaymentLock
{
	public const TIMEOUT = 10;

	private const NAME_PREFIX = 'sale_ps_poll_';

	/** @var array<string, int> Acquire count of the locks held by the process, by lock name. */
	private static array $held = [];

	/** @var array<string, true> Locks kept until the end of the request, by lock name. Each one owns one acquire. */
	private static array $deferred = [];

	private static bool $shutdownRegistered = false;

	public static function acquire(int $paymentId, int $timeout = self::TIMEOUT): bool
	{
		$name = self::getName($paymentId);
		if (isset(self::$held[$name]))
		{
			self::$held[$name]++;

			return true;
		}

		if (!Application::getConnection()->lock($name, $timeout))
		{
			return false;
		}

		self::$held[$name] = 1;

		return true;
	}

	public static function release(int $paymentId): void
	{
		$name = self::getName($paymentId);
		if (isset(self::$deferred[$name]) && self::$held[$name] <= 1)
		{
			return;
		}

		self::releaseByName($name);
	}

	private static function releaseByName(string $name): void
	{
		if (!isset(self::$held[$name]))
		{
			return;
		}

		if (--self::$held[$name] > 0)
		{
			return;
		}

		unset(self::$held[$name]);
		Application::getConnection()->unlock($name);
	}

	/**
	 * Keeps the lock acquired by the caller until the end of the request instead of releasing it.
	 * The pay system check returns an incoming payment to Service::check(), and the core applies the fields,
	 * marks the payment as paid and saves the order only after the handler has returned. A parallel check
	 * waiting for the lock would otherwise see the record without the paid transaction and report it again.
	 * The call takes the place of release(): the first call turns the caller's acquire into the kept one,
	 * a repeated call for a kept lock releases the caller's acquire as usual.
	 * On MySQL 5.6 a later GET_LOCK of another name releases the kept lock in the database. This is acceptable:
	 * by that time the order is saved, and the kept lock only has to cover the save.
	 */
	public static function holdUntilShutdown(int $paymentId): void
	{
		$name = self::getName($paymentId);
		if (!isset(self::$held[$name]))
		{
			return;
		}

		if (isset(self::$deferred[$name]))
		{
			self::release($paymentId);

			return;
		}

		self::$deferred[$name] = true;
		if (!self::$shutdownRegistered)
		{
			self::$shutdownRegistered = true;
			register_shutdown_function([self::class, 'releaseHeld']);
		}
	}

	/**
	 * Releases the locks kept by holdUntilShutdown(): all of them, or the lock of the given payment only.
	 * A lock that is still acquired by an outer caller stays held until its release.
	 * The kernel closes the connection before the shutdown functions run, and the closed connection
	 * has already dropped its locks, so the state is cleared without a new connection.
	 */
	public static function releaseHeld(?int $paymentId = null): void
	{
		$names = $paymentId === null ? array_keys(self::$deferred) : [self::getName($paymentId)];
		$isConnected = Application::getConnection()->isConnected();
		foreach ($names as $name)
		{
			if (!isset(self::$deferred[$name]))
			{
				continue;
			}

			unset(self::$deferred[$name]);
			if (!$isConnected)
			{
				unset(self::$held[$name]);

				continue;
			}

			self::releaseByName($name);
		}
	}

	private static function getName(int $paymentId): string
	{
		return self::NAME_PREFIX . $paymentId;
	}
}
