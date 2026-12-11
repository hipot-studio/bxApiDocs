<?php

namespace Bitrix\Crm\Activity\Provider;

use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\TimelineActivitySync;
use Bitrix\Crm\Recycling\ActivityController as RecycleBin;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Integration\Im\SyncChatCloser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class Sync extends Base
{
	public const PROVIDER_ID = 'CRM_SYNC';
	public const TYPE_SYNC = 'SYNC';

	public static function getId(): string
	{
		return self::PROVIDER_ID;
	}

	public static function getName(): string
	{
		return (string)Loc::getMessage('CRM_ACTIVITY_PROVIDER_SYNC_NAME');
	}

	public static function getTypes(): array
	{
		$typeName = (string)Loc::getMessage('CRM_ACTIVITY_PROVIDER_SYNC_TYPE_NAME');

		return [
			[
				'NAME' => $typeName,
				'PROVIDER_ID' => self::getId(),
				'PROVIDER_TYPE_ID' => self::TYPE_SYNC,
				'DIRECTIONS' => [
					\CCrmActivityDirection::Incoming => $typeName,
				],
			],
		];
	}

	public static function isAvailable(): bool
	{
		return Feature::enabled(TimelineActivitySync::class);
	}

	public static function onAfterUpdate(
		int $id,
		array $changedFields,
		array $oldFields,
		array $newFields,
		array $params = null
	)
	{
		$wasCompleted = ($oldFields['COMPLETED'] ?? '') === 'Y';
		$isCompleted = ($newFields['COMPLETED'] ?? '') === 'Y';
		if ($wasCompleted === $isCompleted)
		{
			return;
		}

		$chatId = self::getChatId($id, $newFields);
		$closer = new SyncChatCloser();
		if (!$closer->isBoundToActivity($chatId, $id))
		{
			return;
		}

		$result = $closer->setReadOnly($chatId, $isCompleted);
		if (!$result->isSuccess())
		{
			self::logChatFailure('The read-only state of the chat is not changed', $id, $chatId, $result);
		}
	}

	public static function deleteAssociatedEntity($entityId, array $activity, array $options = [])
	{
		$result = new Result();

		$activityId = (int)($activity['ID'] ?? 0);
		$chatId = (int)$entityId;
		// the chat waits in the recycle bin together with the activity until it is erased from there
		$isErasingFromRecycleBin = !empty($options['IS_ERASING_FROM_RECYCLE_BIN']);
		if (
			!$isErasingFromRecycleBin
			&& $activityId > 0
			&& RecycleBin::getInstance()->getRecyclingEntityId($activityId) > 0
		)
		{
			return $result;
		}

		$closer = new SyncChatCloser();
		if (!$closer->isBoundToActivity($chatId, $activityId))
		{
			return $result;
		}

		$deleteResult = $closer->delete($chatId);
		if (!$deleteResult->isSuccess())
		{
			self::logChatFailure('The chat is not deleted with the activity', $activityId, $chatId, $deleteResult);
		}

		return $result->addErrors($deleteResult->getErrors());
	}

	private static function getChatId(int $activityId, array $activityFields): int
	{
		// the lifecycle service of V2 hands over no columns the update did not write
		if (isset($activityFields['ASSOCIATED_ENTITY_ID']))
		{
			return (int)$activityFields['ASSOCIATED_ENTITY_ID'];
		}

		$row = ActivityTable::getRow([
			'select' => ['ASSOCIATED_ENTITY_ID'],
			'filter' => ['=ID' => $activityId],
		]);

		return (int)($row['ASSOCIATED_ENTITY_ID'] ?? 0);
	}

	private static function logChatFailure(string $message, int $activityId, int $chatId, Result $failure): void
	{
		Container::getInstance()->getLogger('Default')->warning(
			'{method}: {message}, activity #{activityId}, chat #{chatId}: {errors}',
			[
				'method' => __METHOD__,
				'message' => $message,
				'activityId' => $activityId,
				'chatId' => $chatId,
				'errors' => implode('; ', $failure->getErrorMessages()),
			],
		);
	}
}
