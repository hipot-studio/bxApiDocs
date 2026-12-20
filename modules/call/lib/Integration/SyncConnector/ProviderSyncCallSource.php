<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\SyncConnector;

use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Service\CallLog\SyncCallCondition;
use Bitrix\Call\Service\CallLog\SyncCallEntry;
use Bitrix\Call\Service\CallLog\SyncCallPageRequest;
use Bitrix\Call\Service\CallLog\SyncCallSource;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\SyncConnector\Public\Command\SyncCall\DeleteSyncCallCommand;
use Bitrix\SyncConnector\Public\Command\SyncCall\DeleteSyncCallCommandHandler;
use Bitrix\SyncConnector\Public\Command\SyncCall\MarkAllSyncCallsSeenCommand;
use Bitrix\SyncConnector\Public\Command\SyncCall\MarkSyncCallsSeenCommand;
use Bitrix\SyncConnector\Public\Command\SyncCall\MarkSyncCallsSeenCommandHandler;
use Bitrix\SyncConnector\Public\Provider\SyncCall\SyncCallClause;
use Bitrix\SyncConnector\Public\Provider\SyncCall\SyncCallListResult;
use Bitrix\SyncConnector\Public\Provider\SyncCall\SyncCallQuery;
use Bitrix\SyncConnector\Public\Provider\SyncCallProvider;

/**
 * The history of the calls of Sync for the journal, read through the public provider of module syncconnector and
 * changed through its public command.
 *
 * The rule of the port that the calls of a chat im does not have are not handed out is the rule of the provider:
 * its reads leave such calls out ({@see SyncCallProvider}), and nothing here checks the chat again.
 *
 * The only class of the module that knows syncconnector. The module is optional, and the version installed may be
 * older than the methods asked here, so the module missing is an empty answer and so is anything thrown behind the
 * provider - a \Throwable and not an \Exception, since an older module answers with an \Error of a method or a class
 * that is not there. Such a failure goes to the journal of the module without the data of people: the class of what
 * was thrown and where, not its message, which may quote a query with ids in it.
 */
final class ProviderSyncCallSource implements SyncCallSource
{
	private const MODULE_ID = 'syncconnector';

	private \Closure $isModuleIncluded;

	private \Closure $providerFactory;

	private \Closure $deleteCommand;

	private \Closure $markSeenCommand;

	private \Closure $markAllSeenCommand;

	private ?object $provider = null;

	/**
	 * @param (\Closure(): bool)|null $isModuleIncluded whether the module can be used; includes it by default
	 * @param (\Closure(): SyncCallProvider)|null $providerFactory asked once, and only once the module is included
	 * @param (\Closure(int, int): Result)|null $deleteCommand runs the deletion of the row of the person, by the
	 *     person and the row; asked only once the module is included
	 * @param (\Closure(int, list<int>): Result)|null $markSeenCommand marks the rows of the person seen, at most
	 *     MarkSyncCallsSeenCommandHandler::IDS_MAX at once; asked only once the module is included
	 * @param (\Closure(int): Result)|null $markAllSeenCommand marks every missed row of the person not seen seen,
	 *     data `ids`; asked only once the module is included
	 */
	public function __construct(
		?\Closure $isModuleIncluded = null,
		?\Closure $providerFactory = null,
		?\Closure $deleteCommand = null,
		?\Closure $markSeenCommand = null,
		?\Closure $markAllSeenCommand = null,
	)
	{
		$this->isModuleIncluded = $isModuleIncluded ?? static fn(): bool => Loader::includeModule(self::MODULE_ID);
		$this->providerFactory = $providerFactory ?? static fn(): SyncCallProvider => new SyncCallProvider();
		$this->deleteCommand = $deleteCommand
			?? static fn(int $userId, int $id): Result => (new DeleteSyncCallCommand($userId, $id))->run();
		$this->markSeenCommand = $markSeenCommand
			?? static fn(int $userId, array $ids): Result => (new MarkSyncCallsSeenCommand($userId, $ids))->run();
		$this->markAllSeenCommand = $markAllSeenCommand
			?? static fn(int $userId): Result => (new MarkAllSyncCallsSeenCommand($userId))->run();
	}

	public function page(SyncCallPageRequest $request): array
	{
		return $this->guarded(__FUNCTION__, [], function (object $provider) use ($request): array {
			$result = $provider->listByQuery(new SyncCallQuery(
				$request->userId,
				$request->limit,
				$request->beforeStartedAt,
				$request->beforeId,
				$request->conditions === null ? null : array_map(self::clauseOf(...), $request->conditions),
				$request->chatIds,
			));

			if (!$result->isSuccess())
			{
				$codes = array_map(static fn($error): string => (string)$error->getCode(), $result->getErrors());
				Logger::getInstance()->error('Sync call history refused a call log page: ' . implode(', ', $codes));

				return [];
			}

			/** @var SyncCallListResult $list */
			$list = $result->getData()['list'];

			return array_map(self::entryOf(...), $list->items);
		});
	}

	public function getOfUser(int $userId, int $id): ?SyncCallEntry
	{
		return $this->guarded(
			__FUNCTION__,
			null,
			static function (object $provider) use ($userId, $id): ?SyncCallEntry {
				$item = $provider->getOfUser($userId, $id);

				return $item === null ? null : self::entryOf($item);
			},
		);
	}

	public function chatsOfUser(int $userId): array
	{
		return $this->guarded(__FUNCTION__, [], static function (object $provider) use ($userId): array {
			return array_map(
				static fn(array $chat): array => ['chatId' => (int)$chat['chatId'], 'kind' => (string)$chat['kind']],
				$provider->chatsOfUser($userId),
			);
		});
	}

	public function delete(int $userId, int $id): bool
	{
		return $this->attempted(__FUNCTION__, false, function () use ($userId, $id): bool {
			/** @var Result $result */
			$result = ($this->deleteCommand)($userId, $id);
			if ($result->isSuccess())
			{
				return true;
			}

			// A row that is not there is an answer and not a failure; anything else is told to the journal.
			$codes = array_map(static fn($error): string => (string)$error->getCode(), $result->getErrors());
			if ($codes !== [DeleteSyncCallCommandHandler::ERROR_NOT_FOUND])
			{
				Logger::getInstance()->error('Sync call history refused a call log delete: ' . implode(', ', $codes));
			}

			return false;
		});
	}

	public function countUnseenMissed(int $userId): int
	{
		return $this->guarded(
			__FUNCTION__,
			0,
			static fn(object $provider): int => (int)$provider->countUnseenMissed($userId),
		);
	}

	public function markSeen(int $userId, array $ids): bool
	{
		return $this->attempted(__FUNCTION__, false, function () use ($userId, $ids): bool {
			// Read here and not earlier: without the module there is no such class.
			$chunks = array_chunk(array_values($ids), MarkSyncCallsSeenCommandHandler::IDS_MAX);
			$isMarked = $chunks !== [];
			foreach ($chunks as $chunk)
			{
				/** @var Result $result */
				$result = ($this->markSeenCommand)($userId, $chunk);
				if (!$result->isSuccess())
				{
					$this->logRefusal('seen mark', $result);
					$isMarked = false;
				}
			}

			return $isMarked;
		});
	}

	public function markAllSeen(int $userId): ?array
	{
		// Without the module there is nothing to mark; a failure past it may have written a part of the marks.
		if (!($this->isModuleIncluded)())
		{
			return [];
		}

		return $this->attempted(__FUNCTION__, null, function () use ($userId): ?array {
			/** @var Result $result */
			$result = ($this->markAllSeenCommand)($userId);
			if (!$result->isSuccess())
			{
				$this->logRefusal('seen mark of all', $result);

				return null;
			}

			return array_map('intval', $result->getData()['ids'] ?? []);
		});
	}

	public function recordsOfCall(string $callKey, array $userIds): array
	{
		return $this->guarded(__FUNCTION__, [], static function (object $provider) use ($callKey, $userIds): array {
			$records = [];
			foreach ($provider->recordsOfCall($callKey, $userIds) as $item)
			{
				$records[(int)$item['userId']] = self::entryOf($item);
			}

			return $records;
		});
	}

	private function logRefusal(string $what, Result $result): void
	{
		$codes = array_map(static fn($error): string => (string)$error->getCode(), $result->getErrors());
		Logger::getInstance()->error("Sync call history refused a call log {$what}: " . implode(', ', $codes));
	}

	/**
	 * Runs a read against the provider; the module missing or anything thrown is the empty answer.
	 *
	 * @template T
	 * @param \Closure(object): T $read
	 * @param T $empty
	 * @return T
	 */
	private function guarded(string $method, mixed $empty, \Closure $read): mixed
	{
		return $this->attempted($method, $empty, function () use ($read): mixed {
			$this->provider ??= ($this->providerFactory)();

			return $read($this->provider);
		});
	}

	/**
	 * Runs $work once the module is included; the module missing or anything thrown is the empty answer.
	 *
	 * @template T
	 * @param \Closure(): T $work
	 * @param T $empty
	 * @return T
	 */
	private function attempted(string $method, mixed $empty, \Closure $work): mixed
	{
		try
		{
			if (!($this->isModuleIncluded)())
			{
				return $empty;
			}

			return $work();
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				"Sync call history failed the call log on {$method}: " . get_class($exception)
				. ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);

			return $empty;
		}
	}

	private static function clauseOf(SyncCallCondition $condition): SyncCallClause
	{
		return new SyncCallClause(
			$condition->side === SyncCallCondition::SIDE_SELF ? SyncCallClause::SIDE_SELF : SyncCallClause::SIDE_OTHER,
			$condition->missed,
			$condition->declined,
		);
	}

	private static function entryOf(array $item): SyncCallEntry
	{
		return new SyncCallEntry(
			(int)$item['id'],
			(int)$item['chatId'],
			(string)$item['kind'],
			isset($item['initiatorUserId']) ? (int)$item['initiatorUserId'] : null,
			(int)$item['startedAt'],
			isset($item['durationSec']) ? (int)$item['durationSec'] : null,
			isset($item['outcome']) ? (string)$item['outcome'] : null,
			(bool)$item['isMissed'],
			(bool)($item['isSeen'] ?? false),
		);
	}
}
