<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\CheckList\Internals\CheckList;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\UI;
use Bitrix\Tasks\Util;
use Bitrix\Tasks\Util\User;
use Throwable;

class TaskCheckListCompletionFacade extends TaskCheckListFacade
{
	private static bool $hasDeferredUpdates = false;

	public static function completeBatch(int $taskId, int $userId, array $itemsFields): Result
	{
		return static::mutate(
			$taskId,
			static fn (): Result => static::completeBatchLocked($taskId, $userId, $itemsFields),
		);
	}

	protected static function loadStoredItems(int $taskId, array $itemIds): array
	{
		return static::getList([], ['ID' => $itemIds, 'TASK_ID' => $taskId]);
	}

	/**
	 * The refusal the per-item path gives through CheckListFacade::update().
	 */
	private static function toggleNotAllowedResult(): Util\Result
	{
		return static::addErrorToResult(new Util\Result(), 'ACTION_NOT_ALLOWED', static::ACTION_TOGGLE);
	}

	private static function completeBatchLocked(int $taskId, int $userId, array $itemsFields): Result
	{
		$result = new Result();
		if (empty($itemsFields))
		{
			return $result;
		}

		$storedItems = static::loadStoredItems($taskId, array_keys($itemsFields));
		if (count($storedItems) !== count($itemsFields))
		{
			return $result->addErrors(static::missingItemResult()->getErrors()->toArray());
		}

		$items = [];
		foreach (array_keys($itemsFields) as $itemId)
		{
			$storedFields = $storedItems[$itemId] ?? null;
			if ($storedFields === null)
			{
				return $result->addErrors(static::missingItemResult()->getErrors()->toArray());
			}

			$storedFields['ENTITY_ID'] = $taskId;
			$item = new CheckList(0, $userId, static::class, $storedFields);
			if (!static::checkAccess($taskId, $userId, ActionDictionary::ACTION_CHECKLIST_TOGGLE, $item))
			{
				return $result->addErrors(static::toggleNotAllowedResult()->getErrors()->toArray());
			}

			$items[] = $item;
		}

		$toggledDate = new DateTime(UI::formatDateTime(User::getTime($userId)));
		$checkListDataController = static::getCheckListDataController();
		try
		{
			$checkListDataController::updateByFilter(
				['@ID' => array_keys($itemsFields)],
				[
					'IS_COMPLETE' => 'Y',
					'TOGGLED_BY' => $userId,
					'TOGGLED_DATE' => $toggledDate,
				],
			);
		}
		catch (Throwable $throwable)
		{
			return $result->addError(Error::createFromThrowable($throwable));
		}

		foreach ($items as $oldItem)
		{
			$newItem = $oldItem->copy();
			$newItem->setSkipMembers();
			$newItem->setFields(['IS_COMPLETE' => true]);
			static::doUpdatePostActions($taskId, $userId, $oldItem, $newItem);
		}

		static::onAfterUpdate($taskId);

		return $result;
	}

	public static function runDeferred(int $taskId, int $userId, array $itemsFields, callable $callback): mixed
	{
		return static::mutate(
			$taskId,
			static fn (): mixed => static::runDeferredLocked($taskId, $userId, $itemsFields, $callback),
		);
	}

	private static function runDeferredLocked(int $taskId, int $userId, array $itemsFields, callable $callback): mixed
	{
		$previousItems = static::$oldItemsToMerge;
		self::$hasDeferredUpdates = false;
		static::doMergePreActions($taskId, $userId);
		static::$oldItemsToMerge = static::indexItemsById($itemsFields);
		static::enableDeferredActionsMode();

		$callbackResult = null;
		try
		{
			$callbackResult = $callback();

			return $callbackResult;
		}
		finally
		{
			try
			{
				if (
					self::$hasDeferredUpdates
					&& (
						!($callbackResult instanceof Result)
						|| $callbackResult->isSuccess()
					)
				)
				{
					static::doMergePostActions($taskId, $userId, ['PARAMETERS' => []]);
					static::flushTimeline($taskId);
				}
			}
			finally
			{
				static::disableDeferredActionsMode();
				static::$oldItemsToMerge = $previousItems;
				self::$hasDeferredUpdates = false;
			}
		}
	}

	private static function indexItemsById(array $itemsFields): array
	{
		$itemsById = [];
		foreach ($itemsFields as $id => $fields)
		{
			$itemId = (int)($fields['ID'] ?? $id);
			$itemsById[$itemId] = $fields;
		}

		return $itemsById;
	}

	protected static function onAfterUpdate(int $taskId): void
	{
		if (static::getDeferredActionsMode())
		{
			self::$hasDeferredUpdates = true;

			return;
		}

		parent::onAfterUpdate($taskId);
	}

	protected static function flushTimeline(int $taskId): void
	{
		parent::onAfterUpdate($taskId);
	}
}
