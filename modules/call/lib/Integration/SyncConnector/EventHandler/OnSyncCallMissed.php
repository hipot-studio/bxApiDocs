<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\SyncConnector\EventHandler;

use Bitrix\Call\Logger\Logger;
use Bitrix\Call\Service\CallLogService;
use Bitrix\Main\Event;

/**
 * syncconnector:onSyncCallMissed - people have just got a call of Sync missed, by the first handling of the event of
 * Clarion or by its repeat. Their counter of missed calls has moved, so it is published to each of them.
 *
 * Reads from the event the people alone: who missed the call is decided by syncconnector.
 */
final class OnSyncCallMissed
{
	private \Closure $publish;

	/**
	 * @param (\Closure(int): void)|null $publish publishes the counter of missed calls of the person
	 */
	public function __construct(?\Closure $publish = null)
	{
		$this->publish = $publish ?? static function (int $userId): void {
			(new CallLogService())->publishCounter($userId);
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
				'Failed to handle a missed Sync call: ' . get_class($exception)
				. ' at ' . $exception->getFile() . ':' . $exception->getLine()
			);
		}
	}

	private function onEvent(Event $event): void
	{
		$userIds = $event->getParameter('userIds');
		if (!is_array($userIds))
		{
			return;
		}

		$userIds = array_unique(array_filter(
			array_map(static fn(mixed $id): int => is_numeric($id) ? (int)$id : 0, $userIds),
			static fn(int $id): bool => $id > 0,
		));
		foreach ($userIds as $userId)
		{
			try
			{
				($this->publish)($userId);
			}
			catch (\Throwable $exception)
			{
				Logger::getInstance()->error(
					"Failed to publish the call log counter of user {$userId} after a missed Sync call: "
					. get_class($exception) . ' at ' . $exception->getFile() . ':' . $exception->getLine()
				);
			}
		}
	}
}
