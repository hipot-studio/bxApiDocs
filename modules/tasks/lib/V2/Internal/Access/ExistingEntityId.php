<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Access;

use Bitrix\Main\Error;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Entity\EntityCollectionInterface;
use Bitrix\Tasks\V2\Internal\Entity\EntityInterface;
use Bitrix\Tasks\V2\Internal\Integration\Im\Entity\Message;

final class ExistingEntityId
{
	public static function normalize(mixed $id): ?int
	{
		if (is_int($id))
		{
			return $id > 0 ? $id : null;
		}

		if (!is_string($id) || $id === '' || preg_match('/^[0-9]+$/D', $id) !== 1)
		{
			return null;
		}

		$id = ltrim($id, '0');
		if ($id === '')
		{
			return null;
		}

		$maxId = (string)PHP_INT_MAX;
		if (
			strlen($id) > strlen($maxId)
			|| (strlen($id) === strlen($maxId) && strcmp($id, $maxId) > 0)
		)
		{
			return null;
		}

		return (int)$id;
	}

	public static function isPositive(mixed $id): bool
	{
		return self::normalize($id) !== null;
	}

	public static function errorFor(EntityInterface|EntityCollectionInterface $entity): Error
	{
		$sample = $entity instanceof EntityCollectionInterface
			? self::firstItem($entity)
			: $entity;

		return self::errorForClass($sample === null ? '' : $sample::class);
	}

	public static function errorForClass(string $className): Error
	{
		return match (true)
		{
			is_a($className, Entity\Task::class, true),
			is_a($className, Entity\Task\GanttLink::class, true),
			is_a($className, Entity\TaskCollection::class, true) => new Error(
				'Task ID must be a positive integer',
				'INVALID_TASK_ID',
			),
			is_a($className, Entity\Template::class, true),
			is_a($className, Entity\Template\TemplateCollection::class, true) => new Error(
				'Template ID must be a positive integer',
				'INVALID_TEMPLATE_ID',
			),
			is_a($className, Entity\Group::class, true) => new Error(
				'Group ID must be a positive integer',
				'INVALID_GROUP_ID',
			),
			is_a($className, Entity\Flow::class, true) => new Error(
				'Flow ID must be a positive integer',
				'INVALID_FLOW_ID',
			),
			is_a($className, Entity\Result::class, true),
			is_a($className, Entity\ResultCollection::class, true) => new Error(
				'Result ID must be a positive integer',
				'INVALID_RESULT_ID',
			),
			is_a($className, Entity\Task\Reminder::class, true),
			is_a($className, Entity\Task\ReminderCollection::class, true) => new Error(
				'Reminder ID must be a positive integer',
				'INVALID_REMINDER_ID',
			),
			is_a($className, Entity\Task\ElapsedTime::class, true) => new Error(
				'Elapsed time ID must be a positive integer',
				'INVALID_ELAPSED_TIME_ID',
			),
			is_a($className, Entity\CheckList\CheckListItem::class, true) => new Error(
				'Check list item ID must be a positive integer',
				'INVALID_CHECK_LIST_ITEM_ID',
			),
			is_a($className, Entity\UserCollection::class, true) => new Error(
				'User ID must be a positive integer',
				'INVALID_USER_ID',
			),
			is_a($className, Message::class, true) => new Error(
				'Message ID must be a positive integer',
				'INVALID_MESSAGE_ID',
			),
			default => new Error(
				'ID must be a positive integer',
				'INVALID_ENTITY_ID',
			),
		};
	}

	private static function firstItem(EntityCollectionInterface $collection): ?EntityInterface
	{
		foreach ($collection as $item)
		{
			if ($item instanceof EntityInterface)
			{
				return $item;
			}
		}

		return null;
	}
}
