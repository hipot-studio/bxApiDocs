<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Enum\Mailbox\EntityOptionsType;
use Bitrix\Mail\Helper\Mailbox\Options\EntityDataHelper;
use Bitrix\Mail\Imap;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * The folders the portal failed to subscribe to, kept in the data of the mailbox until the synchronization of the
 * tree subscribes them.
 *
 * Only the subscriptions of the portal are repeated: a folder the user unsubscribed from in another client is not
 * on the list and stays as it is.
 */
final class FailedSubscriptions
{
	public const PROPERTY_NAME = 'FOLDER_FAILED_SUBSCRIPTIONS';
	public const RETRY_ATTEMPTS = 3;
	public const RETRY_BUDGET_SEC = 2.0;
	private const LOGGER_ID = 'mail.Folder';

	private readonly ?LoggerInterface $logger;
	private readonly \Closure $clock;

	/**
	 * @param null|\Closure(): float $clock seconds, microtime(true) when not given
	 */
	public function __construct(?LoggerInterface $logger = null, ?\Closure $clock = null)
	{
		$this->logger = $logger ?? (new LoggerFactory())->createById(self::LOGGER_ID);
		$this->clock = $clock ?? static fn (): float => microtime(true);
	}

	public function mark(int $mailboxId, string $path): void
	{
		$paths = $this->read($mailboxId);
		if (!in_array($path, $paths, true))
		{
			$paths[] = $path;
			$this->write($mailboxId, $paths);
		}
	}

	public function unmark(int $mailboxId, string $path): void
	{
		$paths = $this->read($mailboxId);
		if (in_array($path, $paths, true))
		{
			$this->write($mailboxId, array_values(array_diff($paths, [$path])));
		}
	}

	/**
	 * @return string[]
	 */
	public function read(int $mailboxId): array
	{
		$value = EntityDataHelper::getValue(
			$mailboxId,
			EntityOptionsType::Mailbox,
			(string)$mailboxId,
			self::PROPERTY_NAME,
		);
		$paths = $value === null ? null : json_decode($value, true);

		return is_array($paths) ? array_values(array_map('strval', $paths)) : [];
	}

	/**
	 * Subscribes the folders of the list again, within a budget, so that a slow server does not hold the letters of
	 * the synchronization back: no more folders than the budget allows, and each answer is awaited only for the time
	 * left of it. A folder the tree no longer has is dropped from the list; a refusal of the server and a
	 * folder the budget did not reach keep the folder there for the next synchronization, the untried ones first.
	 *
	 * @param string[] $treePaths the paths of the folders of the tree
	 * @param int $maxAttempts how many folders one call asks the server about
	 * @param float $budgetSec how long one call may ask the server
	 */
	public function retry(
		int $mailboxId,
		Imap $client,
		array $treePaths,
		int $maxAttempts = self::RETRY_ATTEMPTS,
		float $budgetSec = self::RETRY_BUDGET_SEC,
	): void
	{
		$paths = $this->read($mailboxId);
		if ($paths === [])
		{
			return;
		}

		$deadline = ($this->clock)() + $budgetSec;
		$attempts = 0;
		$untried = [];
		$refused = [];
		foreach ($paths as $path)
		{
			if (!in_array($path, $treePaths, true))
			{
				continue;
			}

			if ($attempts >= $maxAttempts || ($this->clock)() >= $deadline)
			{
				$untried[] = $path;

				continue;
			}

			$attempts++;
			// The answer is awaited only for the rest of the budget, in whole seconds the link counts in
			$error = null;
			$timeout = max(1, (int)floor($deadline - ($this->clock)()));
			$subscribed = $client->withReadTimeout(
				$timeout,
				static function () use ($client, $path, &$error): bool {
					return $client->subscribe($path, $error);
				},
			);
			if (!$subscribed)
			{
				$refused[] = $path;
				$this->logger?->warning('Folder subscription failed again', [
					'mailboxId' => $mailboxId,
					'path' => $path,
					'error' => is_scalar($error) ? (string)$error : '',
				]);
			}
		}

		$left = [...$untried, ...$refused];
		if ($left !== $paths)
		{
			$this->write($mailboxId, $left);
		}
	}

	/**
	 * @param string[] $paths
	 */
	private function write(int $mailboxId, array $paths): void
	{
		EntityDataHelper::setValue(
			$mailboxId,
			EntityOptionsType::Mailbox,
			(string)$mailboxId,
			self::PROPERTY_NAME,
			json_encode(array_values($paths), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
		);
	}
}
