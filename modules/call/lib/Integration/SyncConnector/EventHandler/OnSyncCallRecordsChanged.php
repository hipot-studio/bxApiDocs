<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\SyncConnector\EventHandler;

use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Service\CallLog\SyncCallLivePush;
use Bitrix\Main\Event;

/**
 * syncconnector:onSyncCallRecordsChanged - the records of a call of Sync of some people have appeared or changed. Each
 * of them gets the row of the call on their open lists ({@see SyncCallLivePush}).
 *
 * Reads from the event the chat of the call, the key of the call and the people, scalars alone: whom to tell is
 * decided by syncconnector, and what the row holds is read from it again. An event without them is no work.
 */
final class OnSyncCallRecordsChanged
{
	private \Closure $push;

	/**
	 * @param (\Closure(int, string, list<int>): void)|null $push sends the live row of the call of the chat to the
	 *     people; {@see SyncCallLivePush::push()} by default
	 */
	public function __construct(?\Closure $push = null)
	{
		$this->push = $push ?? static function (int $chatId, string $callKey, array $userIds): void {
			(new SyncCallLivePush())->push($chatId, $callKey, $userIds);
		};
	}

	public static function handle(Event $event): void
	{
		(new self())->run($event);
	}

	/**
	 * The handling of the event that never throws: a failure is a line of the journal of the module.
	 */
	public function run(Event $event): void
	{
		try
		{
			$this->onEvent($event);
		}
		catch (\Throwable $exception)
		{
			Logger::getInstance()->error(
				'Failed to handle the changed records of a Sync call: ' . get_class($exception)
				. ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);
		}
	}

	private function onEvent(Event $event): void
	{
		$chatId = $event->getParameter('chatId');
		$chatId = is_numeric($chatId) ? (int)$chatId : 0;
		$callKey = $event->getParameter('callKey');
		$userIds = $event->getParameter('userIds');
		if ($chatId <= 0 || !is_string($callKey) || $callKey === '' || !is_array($userIds))
		{
			return;
		}

		$userIds = array_values(array_unique(array_filter(
			array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $userIds),
			static fn(int $id): bool => $id > 0,
		)));
		if ($userIds === [])
		{
			return;
		}

		($this->push)($chatId, $callKey, $userIds);
	}
}
