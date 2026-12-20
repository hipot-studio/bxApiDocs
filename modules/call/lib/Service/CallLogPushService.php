<?php

namespace Bitrix\Call\Service;

use Bitrix\Main\Loader;

class CallLogPushService
{
	/**
	 * Send push event about changes in call logs
	 *
	 * The side of the row and its unseen mark come with $params: both are what the row carries after the
	 * write, and only the caller knows them.
	 *
	 * @internal Called by {@see \Bitrix\Call\Service\CallLogService::addOrUpdateEvent()} and, for the live row of a
	 *           call of Sync, by {@see \Bitrix\Call\Service\CallLog\SyncCallLivePush::push()} only.
	 * @param string $command
	 * @param array{
	 *     id: int,
	 *     sourceType: string,
	 *     sourceCallId: int,
	 *     userId: int,
	 *     status: string,
	 *     statusTime: string,
	 *     oldStatus?: string,
	 *     callUuid: string|null,
	 *     callData: array,
	 *     type: string,
	 *     isUnseen: bool,
	 * } $params
	 */
	public static function sendCallLog(string $command, array $params): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		if (!Loader::includeModule('im'))
		{
			return;
		}

		$pushMessage = [
			'module_id' => 'call',
			'command' => 'Call::callLog' . $command,
			'params' => $params,
			'extra' => \Bitrix\Im\Common::getPullExtra(),
		];

		\Bitrix\Pull\Event::add([$params['userId']], $pushMessage);
	}

	/**
	 * Send push event for missed calls counter update
	 *
	 * @internal Called by two methods of {@see \Bitrix\Call\Service\CallLogService} only:
	 *           - publishCounterOnce() sends the number a refresh has stored under the lock of the badge, or,
	 *             while another process holds the lock, the number it has counted by itself, storing nothing;
	 *           - republishCounterAgent() sends only after a refresh that took the lock and rewrote the badge.
	 */
	public static function sendCounterUpdate(int $userId, int $counterValue, array $calls = []): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		if (!Loader::includeModule('im'))
		{
			return;
		}

		$pushMessage = [
			'module_id' => 'call',
			'command' => 'Call::callLogCounterUpdate',
			'params' => [
				'counterValue' => $counterValue,
				'callIds' => $calls,
			],
			'extra' => \Bitrix\Im\Common::getPullExtra(),
			'push' => [
				'send_immediately' => 'Y',
			],
		];

		\Bitrix\Pull\Event::add([$userId], $pushMessage);
	}

	/**
	 * Send push event about journal rows of a user that have been deleted
	 *
	 * One push per user, whatever the number of rows. Ids go out as strings, as the ids of the counter push do.
	 *
	 * @internal Called for {@see \Bitrix\Call\Service\CallLogService::deleteEntry()} and
	 *           {@see \Bitrix\Call\Service\CallLogService::deleteByChatId()} only, once the rows are gone, through
	 *           {@see \Bitrix\Call\Service\CallLogService::pushDeletedRows()}.
	 * @param int $userId
	 * @param int[] $callIds Ids of the deleted rows, all of them rows of the user
	 */
	public static function sendCallLogDelete(int $userId, array $callIds): void
	{
		if (!Loader::includeModule('pull'))
		{
			return;
		}

		if (!Loader::includeModule('im'))
		{
			return;
		}

		$pushMessage = [
			'module_id' => 'call',
			'command' => 'Call::callLogDelete',
			'params' => [
				'callIds' => array_map('strval', $callIds),
			],
			'extra' => \Bitrix\Im\Common::getPullExtra(),
		];

		\Bitrix\Pull\Event::add([$userId], $pushMessage);
	}
}
