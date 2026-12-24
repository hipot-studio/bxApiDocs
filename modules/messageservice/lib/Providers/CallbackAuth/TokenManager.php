<?php

namespace Bitrix\MessageService\Providers\CallbackAuth;

use Bitrix\Main\Application;
use Bitrix\Main\DB\TransactionException;
use Bitrix\MessageService\Providers\Base\Option;

/**
 * Owns the secret token of a sender callback URL.
 *
 * The token lives in the encrypted sender options and is created exactly once: concurrent callers
 * race on an insert-if-absent row and the winner value is read back from the database.
 */
final class TokenManager
{
	public const OPTION_NAME = 'callback_token';
	private const TOKEN_BYTES = 32;

	private string $senderId;
	private Option $optionManager;

	public function __construct(string $senderId, Option $optionManager)
	{
		$this->senderId = $senderId;
		$this->optionManager = $optionManager;
	}

	public function get(): ?string
	{
		$token = $this->optionManager->getOption(self::OPTION_NAME);

		return is_string($token) && $token !== '' ? $token : null;
	}

	public function ensure(): string
	{
		$token = $this->get();
		if ($token !== null)
		{
			return $token;
		}

		$generated = bin2hex(random_bytes(self::TOKEN_BYTES));

		$options = $this->optionManager->getOptions();
		$options[self::OPTION_NAME] = $generated;

		// The insert read the winner back from the database, so an empty answer means the row
		// already existed without a token; that case is merged below under a row lock.
		$winner = $this->optionManager->insertIfAbsent($options);
		$winnerToken = $winner[self::OPTION_NAME] ?? null;
		if (is_string($winnerToken) && $winnerToken !== '')
		{
			return $winnerToken;
		}

		// The row existed before the insert and carries no token yet: merge the token into the
		// fresh database set under a row lock so the credentials written in parallel survive.
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$fresh = $this->optionManager->lockAndReload();
			$freshToken = $fresh[self::OPTION_NAME] ?? null;
			if (!is_string($freshToken) || $freshToken === '')
			{
				$fresh[self::OPTION_NAME] = $generated;
				$this->optionManager->setOptions($fresh);
				$freshToken = $generated;
			}
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (TransactionException $rollbackException)
			{
				// Inside an outer transaction the savepoint is already rolled back and the connection
				// only reports the nested rollback; the caller needs the failure that caused it.
			}

			$this->forgetUnsavedToken();

			throw $exception;
		}

		// Encryption may fail silently, and a token that was not stored would be generated again on
		// every call: read the row back and refuse to work with a token the sender does not have.
		$stored = $this->optionManager->lockAndReload()[self::OPTION_NAME] ?? null;
		if (!is_string($stored) || $stored !== $freshToken)
		{
			throw new \RuntimeException('The callback token was not stored for the sender ' . $this->senderId);
		}

		return $freshToken;
	}

	/**
	 * setOptions() keeps the merged set in memory before the write, and the sender instance lives for
	 * the whole hit: re-read the rolled back row so get() never hands out a token the database lacks.
	 */
	private function forgetUnsavedToken(): void
	{
		try
		{
			$this->optionManager->lockAndReload();
		}
		catch (\Throwable $reloadException)
		{
			// The original failure is more useful to the caller than a second one of the same database.
		}
	}

	public function verify(string $provided): bool
	{
		$token = $this->get();

		return $token !== null && $provided !== '' && hash_equals($token, $provided);
	}
}
