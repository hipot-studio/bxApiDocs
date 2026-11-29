<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Main\Application;
use Throwable;

final class ConfirmedCommitScheduler
{
	public static function schedule(callable $callback, ?AuditTransaction $transaction = null): void
	{
		$guardedCallback = static function () use ($callback): void {
			try
			{
				$callback();
			}
			catch (Throwable $exception)
			{
				try
				{
					LoggerFactory::create('creator_notify')->error(
						'Creator notification callback failed: {message}',
						['message' => $exception->getMessage()],
					);
				}
				catch (Throwable)
				{
					// Logging must not change the committed operation's outcome.
				}
			}
		};

		if ($transaction !== null)
		{
			$transaction->tryAddAfterConfirmedCommit($guardedCallback);

			return;
		}

		$connection = Application::getConnection();
		if (
			!AuditTransaction::isActive($connection)
			&& !(new AuditTransaction($connection))->hasOpenDatabaseTransaction()
		)
		{
			$guardedCallback();

			return;
		}

		AuditTransaction::run(
			static function (AuditTransaction $owner) use ($guardedCallback): bool {
				$owner->addAfterConfirmedCommit($guardedCallback);

				return true;
			},
			$connection,
		);
	}
}
