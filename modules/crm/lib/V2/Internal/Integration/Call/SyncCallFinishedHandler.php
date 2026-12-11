<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Call;

use Bitrix\Call\Call;
use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatType;
use Bitrix\Crm\V2\Internal\Service\Activity\Sync\SyncActivityWriter;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;

/**
 * @internal
 */
final class SyncCallFinishedHandler
{
	public static function onCallFinished(Event $event): void
	{
		$chatId = 0;
		$activityId = 0;
		// The event is sent inline from the finish of the call: nothing may break it.
		try
		{
			$call = $event->getParameter('call');
			if (!$call instanceof Call)
			{
				return;
			}

			$chatId = (int)$call->getChatId();
			$activityId = self::findActivityId($chatId);
			if ($activityId <= 0)
			{
				return;
			}

			$finishedAt = $call->getEndDate()?->getTimestamp() ?? time();
			$result = (new SyncActivityWriter())->registerFinishedCall($activityId, $finishedAt);
			if (!$result->isSuccess())
			{
				self::logFailure($activityId, $chatId, implode('; ', $result->getErrorMessages()));
			}
		}
		catch (\Throwable $exception)
		{
			self::logFailure($activityId, $chatId, $exception->getMessage());
		}
	}

	private static function findActivityId(int $chatId): int
	{
		if ($chatId <= 0 || !Loader::includeModule('im'))
		{
			return 0;
		}

		$chat = ChatTable::getRow([
			'select' => ['ENTITY_ID'],
			'filter' => ['=ID' => $chatId, '=ENTITY_TYPE' => SyncChatType::ENTITY_TYPE],
		]);
		$activityId = (int)($chat['ENTITY_ID'] ?? 0);
		if ($activityId <= 0)
		{
			return 0;
		}

		// The chat names the activity, and the activity has to hold the chat back.
		$activity = ActivityTable::getRow([
			'select' => ['ID'],
			'filter' => [
				'=ID' => $activityId,
				'=PROVIDER_ID' => Sync::PROVIDER_ID,
				'=ASSOCIATED_ENTITY_ID' => $chatId,
			],
		]);

		return $activity ? $activityId : 0;
	}

	private static function logFailure(int $activityId, int $chatId, string $errors): void
	{
		Container::getInstance()->getLogger('Default')->warning(
			'{method}: the finished call is not counted, activity #{activityId}, chat #{chatId}: {errors}',
			[
				'method' => __METHOD__,
				'activityId' => $activityId,
				'chatId' => $chatId,
				'errors' => $errors,
			],
		);
	}
}
