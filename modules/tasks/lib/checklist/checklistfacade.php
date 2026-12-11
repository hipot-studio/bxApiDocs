<?php

namespace Bitrix\Tasks\CheckList;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Entity\DataManager;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\Entity\Query\Join;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Tasks\Access\ActionDictionary;
use Bitrix\Tasks\Access\Model\ChecklistModel;
use Bitrix\Tasks\CheckList\Internals\CheckList;
use Bitrix\Tasks\CheckList\Internals\CheckListTree;
use Bitrix\Tasks\Integration\Disk\Rest\Attachment;
use Bitrix\Tasks\Ui\Avatar;
use Bitrix\Tasks\Util\Restriction\Bitrix24Restriction\Limit\TaskLimit;
use Bitrix\Tasks\Util\Result;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\Util\UserField;
use Exception;

Loc::loadMessages(__FILE__);

/**
 * Class CheckListFacade
 *
 * @package Bitrix\Tasks\CheckList
 */
abstract class CheckListFacade
{
	public const TASK_ADD_CONTEXT = 'TASK_ADD';
	const ACTION_ADD = 0x01;
	const ACTION_MODIFY = 0x02;
	const ACTION_REMOVE = 0x03;
	const ACTION_TOGGLE = 0x04;
	const ACTION_REORDER = 0x05;

	const ACTIONS = [
		'COMMON' => [
			self::ACTION_ADD => 'ACTION_ADD',
			self::ACTION_REORDER => 'ACTION_REORDER',
		],
		'ITEM' => [
			self::ACTION_MODIFY => 'ACTION_MODIFY',
			self::ACTION_REMOVE => 'ACTION_REMOVE',
			self::ACTION_TOGGLE => 'ACTION_TOGGLE',
		],
	];

	const MOVING_POSITION_BEFORE = 'before';
	const MOVING_POSITION_AFTER = 'after';

	const MEMBER_ACCOMPLICE = 'A';
	const MEMBER_AUDITOR = 'U';

	/**
	 * The only item fields a caller of merge() may set. The owner and the entity of a saved row are
	 * decided here, not by the caller: a row of storage is what the access rules trust.
	 */
	private const MERGE_ITEM_FIELDS = [
		'ID',
		'NODE_ID',
		'PARENT_NODE_ID',
		'COPIED_ID',
		'PARENT_ID',
		'TITLE',
		'SORT_INDEX',
		'IS_COMPLETE',
		'IS_IMPORTANT',
		'MEMBERS',
		'ATTACHMENTS',
	];

	public static $entityIdName = '';
	public static $userFieldsEntityIdName = '';
	public static $commonAccessActions = [];
	public static $itemAccessActions = [];

	protected static $nodeId = 0;
	protected static $deferredActionsMode = false;
	protected static $locPrefix = 'TASKS_CHECKLIST_FACADE_';

	protected static $selectFields = [];
	protected static $filterFields = [];
	protected static $orderFields = [];
	protected static $memberFields = [
		'USER_ID',
		'USER_TYPE',
		'USER_NAME',
		'USER_LAST_NAME',
		'USER_SECOND_NAME',
		'USER_TITLE',
		'USER_LOGIN',
		'USER_PERSONAL_PHOTO',
		'USER_PERSONAL_GENDER',
	];

	public static $oldItemsToMerge = [];
	public const MERGE_PLAN_PARAMETER = '__checklistMergePlan';

	/**
	 * Returns class that extends abstract class CheckListTree.
	 * @see CheckListTree
	 *
	 * @return string
	 * @throws NotImplementedException
	 */
	public static function getCheckListTree()
	{
		throw new NotImplementedException('Default checklist tree class doesnt exist');
	}

	/**
	 * Returns table class for checklist table.
	 *
	 * @return string
	 * @throws NotImplementedException
	 */
	public static function getCheckListDataController()
	{
		throw new NotImplementedException('Default checklist table class doesnt exist');
	}

	/**
	 * Returns table class for checklist tree table.
	 *
	 * @return string
	 * @throws NotImplementedException
	 */
	public static function getCheckListTreeDataController()
	{
		throw new NotImplementedException('Default checklist tree table class doesnt exist');
	}

	/**
	 * Returns table class for checklist member table.
	 *
	 * @return string
	 * @throws NotImplementedException
	 */
	public static function getCheckListMemberDataController()
	{
		throw new NotImplementedException('Default checklist member table class doesnt exist');
	}

	/**
	 * Returns current state of deferred actions mode.
	 *
	 * @return bool
	 */
	protected static function getDeferredActionsMode()
	{
		return static::$deferredActionsMode;
	}

	/**
	 * Sets deferred actions mode to true.
	 */
	protected static function enableDeferredActionsMode()
	{
		static::$deferredActionsMode = true;
	}

	/**
	 * Sets deferred actions mode to false.
	 */
	protected static function disableDeferredActionsMode()
	{
		static::$deferredActionsMode = false;
	}

	/**
	 * @param array $select
	 * @param array $filter
	 * @param array $order
	 * @return array
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function getList(array $select = [], array $filter = [], array $order = [])
	{
		[$filteredSelect, $filteredFilter, $filteredOrder] = static::getFilteredFields($select, $filter, $order);

		/** @var DataManager $checkListDataController */
		$checkListDataController = static::getCheckListDataController();

		$query = new Query($checkListDataController::getEntity());
		$query->setSelect($filteredSelect);
		$query->setFilter($filteredFilter);
		$query->setOrder($filteredOrder);
		$query->registerRuntimeField('', new ReferenceField(
			'IT',
			static::getCheckListTreeDataController(),
			Join::on('this.ID', 'ref.CHILD_ID')->where('ref.LEVEL', 1),
			['join_type' => 'LEFT']
		));

		$checkListMemberDataController = static::getCheckListMemberDataController();
		if ($checkListMemberDataController)
		{
			$query->registerRuntimeField('', new ReferenceField(
				'IM',
				$checkListMemberDataController,
				Join::on('this.ID', 'ref.ITEM_ID'),
				['join_type' => 'LEFT']
			));
		}

		$res = $query->exec();

		$items = [];
		while ($item = $res->fetch())
		{
			$itemId = $item['ID'];

			$item = static::processItemMembers($item, $items, $select);
			$item = static::processItemAttachments($item, $select);
			$item = static::processItemCommons($item, $select);

			$items[$itemId] = $item;
		}

		return $items;
	}

	/**
	 * @param int $entityId
	 * @return array
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function getByEntityId($entityId)
	{
		return static::getList([], [static::$entityIdName => $entityId]);
	}

	/**
	 * Reads the rows the checklist rules decide by, so a caller that checks many items pays one query
	 * instead of a row read per item.
	 *
	 * @param int[] $itemIds
	 * @return array<int, ChecklistModel> item id => model of its stored row, absent for unknown ids
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function getAccessModelsByItemIds(array $itemIds): array
	{
		$itemIds = array_values(array_filter(array_unique(array_map('intval', $itemIds))));
		if (empty($itemIds))
		{
			return [];
		}

		// the select allowlist drops CREATED_BY for an entity whose items have no author column
		$rows = static::getList(['ID', static::$entityIdName, 'CREATED_BY'], ['ID' => $itemIds]);

		$models = [];
		foreach ($rows as $itemId => $row)
		{
			$models[(int)$itemId] = ChecklistModel::createFromArray($row);
		}

		return $models;
	}

	/**
	 * Tells whether the entity owns the item, by the stored row and not by the tree: an id the entity
	 * does not own is no place of its tree, whether it belongs to another entity or to nothing at all.
	 *
	 * @param int $itemId
	 * @param int $entityId
	 * @return bool
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	protected static function hasItemInEntity(int $itemId, int $entityId): bool
	{
		return !empty(static::getList(['ID'], ['ID' => $itemId, static::$entityIdName => $entityId]));
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param array $fields
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function add($entityId, $userId, $fields)
	{
		$addResult = new Result();

		// the item being added has no stored row, so the rules decide without one: the fields of the
		// request may neither name an existing item nor claim its owner
		if (!static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_ADD))
		{
			$code = 'ACTION_NOT_ALLOWED';
			$addResult = static::addErrorToResult($addResult, $code, self::ACTION_ADD);
			return $addResult;
		}

		$fieldsChecking = static::checkFieldsForAdd($fields);
		if (!$fieldsChecking->isSuccess())
		{
			$addResult->loadErrors($fieldsChecking->getErrors());
			return $addResult;
		}

		// the rights are decided for the entity, so the parent must belong to it: otherwise the new
		// item would hang an edge of this entity's tree on an item of another one
		$parentId = (int)($fields['PARENT_ID'] ?? 0);
		if ($parentId > 0 && !static::hasItemInEntity($parentId, $entityId))
		{
			return static::addErrorToResult($addResult, 'ACTION_NOT_ALLOWED', self::ACTION_ADD);
		}

		/** @var static $facade */
		$facade = static::class;
		$fields['ENTITY_ID'] = $entityId;

		$newCheckList = new CheckList(0, $userId, $facade, $fields);
		$addResult = $newCheckList->save();

		return $addResult;
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param $fields
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function update($entityId, $userId, CheckList $checkList, $fields)
	{
		$updateResult = new Result();

		$code = 'ACTION_NOT_ALLOWED';

		if (!static::isItemBoundToEntity($entityId, $checkList))
		{
			$updateResult = static::addErrorToResult($updateResult, $code, self::ACTION_MODIFY);
			return $updateResult;
		}

		if (
			array_key_exists('IS_COMPLETE', $fields)
			&& count($fields) === 1
		)
		{
			if (!static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_TOGGLE, $checkList))
			{
				$updateResult = static::addErrorToResult($updateResult, $code, self::ACTION_TOGGLE);
				return $updateResult;
			}
			$checkList->setSkipMembers();
		}
		else if (!static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $checkList))
		{
			$updateResult = static::addErrorToResult($updateResult, $code, self::ACTION_MODIFY);
			return $updateResult;
		}

		$fieldsChecking = static::checkFieldsForUpdate($fields);
		if (!$fieldsChecking->isSuccess())
		{
			$updateResult->loadErrors($fieldsChecking->getErrors());
			return $updateResult;
		}

		// a re-parenting reaches the tree the same way an add does; the zero parent is the root of the
		// entity's own tree and needs no such check
		if (array_key_exists('PARENT_ID', $fields))
		{
			$parentId = (int)$fields['PARENT_ID'];
			if ($parentId > 0 && !static::hasItemInEntity($parentId, $entityId))
			{
				return static::addErrorToResult($updateResult, $code, self::ACTION_MODIFY);
			}
		}

		$checkList->setFields($fields);
		$updateResult = $checkList->save();

		static::onAfterUpdate($entityId);
		return $updateResult;
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param array $fields
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function updateComposite(int $entityId, int $userId, CheckList $checkList, array $fields): Result
	{
		$updateCompositeResult = new Result();

		foreach ($checkList->getDescendants() as $descendant)
		{
			$updateCompositeResult->setData(
				array_merge(
					($updateCompositeResult->getData() ?? []),
					static::updateDescendant($entityId, $userId, $descendant, $fields)->getData(),
				)
			);
		}

		if (
			array_key_exists('IS_COMPLETE', $fields)
			&& count($fields) === 1
			&& static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_TOGGLE, $checkList)
		)
		{
			$updateResult = static::update($entityId, $userId, $checkList, $fields);
			if ($updateResult->isSuccess())
			{
				$updateCompositeResult->setData(
					array_merge(
						($updateCompositeResult->getData() ?? []),
						[$updateResult]
					)
				);
			}
		}

		return $updateCompositeResult;
	}

	/**
	 * One step of the updateComposite() recursion: updates the subtree of a descendant.
	 */
	protected static function updateDescendant(int $entityId, int $userId, CheckList $descendant, array $fields): Result
	{
		return static::updateComposite($entityId, $userId, $descendant, $fields);
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result|bool
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function delete($entityId, $userId, $checkList)
	{
		$deleteResult = new Result();

		if (!static::isItemBoundToEntity($entityId, $checkList))
		{
			$code = 'ACTION_NOT_ALLOWED';
			$deleteResult = static::addErrorToResult($deleteResult, $code, self::ACTION_REMOVE);
			return $deleteResult;
		}

		$items = static::getByEntityId($entityId);
		$itemsTree = static::getObjectStructuredRoots($items, $entityId, $userId);

		$id = $checkList->getFields()['ID'];
		$checkListWithSubTree = null;

		/** @var CheckList $item */
		foreach ($itemsTree as $item)
		{
			if ($checkListWithSubTree = $item->findById($id))
			{
				break;
			}
		}

		if ($checkListWithSubTree !== null)
		{
			$deleteCompositeResult = static::deleteComposite($entityId, $userId, $checkListWithSubTree);
			if (!$deleteCompositeResult->isSuccess())
			{
				$deleteResult->loadErrors($deleteCompositeResult->getErrors());
				return $deleteResult;
			}
		}

		return $deleteResult;
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function deleteComposite($entityId, $userId, $checkList)
	{
		$deleteCompositeResult = new Result();

		foreach ($checkList->getDescendants() as $descendant)
		{
			$deleteCompositeResult->loadErrors(static::deleteDescendant($entityId, $userId, $descendant)->getErrors());
			if (!$deleteCompositeResult->isSuccess())
			{
				return $deleteCompositeResult;
			}
		}

		$deleteLeafResult = static::deleteLeaf($entityId, $userId, $checkList);
		if (!$deleteLeafResult->isSuccess())
		{
			$deleteCompositeResult->loadErrors($deleteLeafResult->getErrors());
		}

		return $deleteCompositeResult;
	}

	/**
	 * One step of the deleteComposite() recursion: deletes the subtree of a descendant.
	 */
	protected static function deleteDescendant($entityId, $userId, CheckList $descendant): Result
	{
		return static::deleteComposite($entityId, $userId, $descendant);
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 * @throws ObjectPropertyException
	 * @throws Exception
	 */
	public static function deleteLeaf($entityId, $userId, $checkList)
	{
		/** @noinspection PhpVariableNamingConventionInspection */
		global $USER_FIELD_MANAGER;

		$deleteLeafResult = new Result();

		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_REMOVE))
		{
			return $refusal;
		}

		$id = $checkList->getFields()['ID'];

		try
		{
			if (static::$userFieldsEntityIdName)
			{
				$USER_FIELD_MANAGER->Delete(static::$userFieldsEntityIdName, $id);
			}
		}
		catch (Exception $exception)
		{
			$deleteLeafResult = static::addErrorToResult($deleteLeafResult, 'USER_FIELD_DELETE_FAILED');
			static::logError($exception->getMessage());
		}

		/** @var DataManager $memberDataController */
		$memberDataController = static::getCheckListMemberDataController();
		if ($memberDataController)
		{
			$members = $memberDataController::getList([
				'select' => ['ID'],
				'filter' => ['ITEM_ID' => $id]
			])->fetchAll();
			foreach ($members as $member)
			{
				$memberDeleteResult = $memberDataController::delete($member['ID']);
				if (!$memberDeleteResult->isSuccess())
				{
					$deleteLeafResult = static::addErrorToResult($deleteLeafResult, 'MEMBER_DELETE_FAILED');
					static::logError($memberDeleteResult->getErrorMessages()[0]);
				}
			}
		}

		/** @var CheckListTree $checkListTree */
		$checkListTree = static::getCheckListTree();
		$treeDeleteResult = $checkListTree::delete($id, ['DELETE_SUBTREE' => true]);
		if (!$treeDeleteResult->isSuccess())
		{
			$deleteLeafResult->loadErrors($treeDeleteResult->getErrors());
		}

		/** @var DataManager $checkListDataController */
		$checkListDataController = static::getCheckListDataController();
		$tableDeleteResult = $checkListDataController::delete($id);
		if (!$tableDeleteResult->isSuccess())
		{
			$deleteLeafResult = static::addErrorToResult($deleteLeafResult, 'CHECKLIST_DELETE_FAILED');
			static::logError($tableDeleteResult->getErrorMessages()[0]);
		}

		static::doDeletePostActions($entityId, $userId, ['CHECKLIST' => $checkList]);

		return $deleteLeafResult;
	}

	/**
	 * Deletes all checklists of entity.
	 * Works much slower than deleteByEntityIdOnLowLevel because of recursion,
	 * but checks rights and does post actions.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function deleteByEntityId($entityId, $userId)
	{
		$checkListItems = static::getList(['ID', 'PARENT_ID'], [static::$entityIdName => $entityId]);
		$checkListItemsTree = static::getObjectStructuredRoots($checkListItems, $entityId, $userId);

		foreach ($checkListItemsTree as $item)
		{
			/** @var CheckList $item */
			static::deleteComposite($entityId, $userId, $item);
		}
	}

	/**
	 * Deletes all checklists of entity.
	 * Works much faster than deleteByEntityId.
	 * This function doesn't check rights and doesn't do post actions.
	 *
	 * @param int $entityId
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function deleteByEntityIdOnLowLevel($entityId)
	{
		$checkLists = array_keys(static::getList(['ID', 'TITLE'], [static::$entityIdName => $entityId]));
		static::deleteByCheckListsIds($checkLists);
	}

	/**
	 * @param array $checkLists
	 * @throws NotImplementedException
	 */
	private static function deleteByCheckListsIds($checkLists)
	{
		/** @noinspection PhpVariableNamingConventionInspection */
		global $USER_FIELD_MANAGER;

		if (!$checkLists)
		{
			return;
		}

		$checkListsIds = '(' . implode(',', array_map('intval', $checkLists)) . ')';

		$dataControllers = [
			static::getCheckListDataController(),
			static::getCheckListTreeDataController(),
		];

		$checkListMemberDataController = static::getCheckListMemberDataController();
		if ($checkListMemberDataController)
		{
			$dataControllers[] = $checkListMemberDataController;
		}

		foreach ($dataControllers as $controller)
		{
			$controller::deleteByCheckListsIds($checkListsIds);
		}

		if (static::$userFieldsEntityIdName)
		{
			foreach ($checkLists as $id)
			{
				$USER_FIELD_MANAGER->Delete(static::$userFieldsEntityIdName, $id);
			}
		}
	}

	/**
	 * Sets new checklists for entity by merging with old ones
	 * (runs through $newItems, adds completely new to entity, detects differences and changes inner data of
	 * changed checklists, deletes all old checklists it did not traverse through).
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param array $newItems
	 * @param array $parameters
	 * @param array|null $trustedPlan plan of prepareMergePlan() authorized by the server, never taken from a request
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws SystemException
	 */
	public static function merge($entityId, $userId, $newItems, $parameters = [], ?array $trustedPlan = null)
	{
		$plan = $trustedPlan;
		unset($parameters[self::MERGE_PLAN_PARAMETER]);
		if ($plan === null)
		{
			$planResult = static::prepareMergePlan($entityId, $userId, $newItems);
			if (!$planResult->isSuccess())
			{
				return $planResult;
			}

			$plan = $planResult->getData()['PLAN'];
		}
		elseif (($plan['ENTITY_ID'] ?? null) !== (int)$entityId || ($plan['USER_ID'] ?? null) !== (int)$userId)
		{
			return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
		}

		$removeIds = $plan['REMOVE_IDS'] ?? null;
		if (
			!is_array($plan['OLD_ITEMS'] ?? null)
			|| !is_array($plan['ROOTS'] ?? null)
			|| !is_array($removeIds)
		)
		{
			return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
		}

		$checkedRemoveIds = [];
		foreach ($removeIds as $id)
		{
			if (!is_int($id) && !(is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1))
			{
				return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
			}

			$id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($id === false)
			{
				return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
			}

			$checkedRemoveIds[$id] = $id;
		}

		if ($checkedRemoveIds)
		{
			$ownedItems = static::getList(
				['ID'],
				[static::$entityIdName => $entityId, 'ID' => array_values($checkedRemoveIds)],
			);
			if (count($ownedItems) !== count($checkedRemoveIds))
			{
				return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
			}
		}

		$plan['REMOVE_IDS'] = array_values($checkedRemoveIds);

		$mergeResult = new Result();
		$previousItemsToMerge = static::$oldItemsToMerge;
		$mergeCompleted = false;
		static::$oldItemsToMerge = $plan['OLD_ITEMS'];

		static::doMergePreActions($entityId, $userId);

		static::enableDeferredActionsMode();

		try
		{
			if (empty($plan['ROOTS']))
			{
				static::deleteByCheckListsIds($plan['REMOVE_IDS']);
				static::doDeletePostActions($entityId, $userId, ['ITEMS' => static::$oldItemsToMerge]);

				static::doMergePostActions($entityId, $userId, ['PARAMETERS' => $parameters]);

				return $mergeResult;
			}

			$traversedItems = [];

			foreach ($plan['ROOTS'] as $item)
			{
				/** @var CheckList $item */
				$saveResult = $item->save();
				if (!$saveResult->isSuccess())
				{
					$mergeResult->loadErrors($saveResult->getErrors());

					return $mergeResult;
				}

				/** @var CheckList $savedItem */
				$savedItem = $saveResult->getData()['ITEM'];
				$traversedItems[] = $savedItem->toItemsArray();
			}

			$traversedItems = array_merge(...$traversedItems);
			$mergeResult->setData(['TRAVERSED_ITEMS' => $traversedItems]);

			$itemsToRemoveKeys = $plan['REMOVE_IDS'];
			$itemsToRemove = array_filter(
				static::$oldItemsToMerge,
				static function ($item) use ($itemsToRemoveKeys)
				{
					return in_array((int)$item['ID'], $itemsToRemoveKeys, true);
				},
			);

			static::deleteByCheckListsIds($itemsToRemoveKeys);
			static::doDeletePostActions($entityId, $userId, ['ITEMS' => $itemsToRemove]);

			static::doMergePostActions($entityId, $userId, ['ITEMS' => $traversedItems, 'PARAMETERS' => $parameters]);

			$mergeCompleted = true;
		}
		finally
		{
			static::disableDeferredActionsMode();
			if (!$mergeCompleted)
			{
				static::$oldItemsToMerge = $previousItemsToMerge;
			}
		}

		try
		{
			static::onAfterMerge($traversedItems, $userId, $entityId, $parameters);
		}
		finally
		{
			static::$oldItemsToMerge = $previousItemsToMerge;
		}

		return $mergeResult;
	}

	public static function prepareMergePlan(int $entityId, int $userId, array $newItems): Result
	{
		$result = new Result();
		$oldItems = static::getList([], [static::$entityIdName => $entityId]);
		$newItems = static::getFilteredItemsToMerge($newItems);
		$newItemsTree = static::getArrayStructuredRoots($newItems, 'PARENT_NODE_ID');
		$checkedItemsCount = 0;

		if (
			!static::checkMergeItemIds($newItemsTree, $oldItems, $checkedItemsCount)
			|| $checkedItemsCount !== count($newItems)
		)
		{
			return static::addErrorToResult($result, 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
		}

		if (TaskLimit::isLimitExceeded())
		{
			foreach ($newItems as &$newItem)
			{
				unset($newItem['MEMBERS']);
			}
			unset($newItem);
		}

		$newItems = static::normalizeInvalidSortIndexesByPayloadOrder($newItems, 'PARENT_NODE_ID');
		$roots = static::getObjectStructuredRoots(
			$newItems,
			$entityId,
			$userId,
			'PARENT_NODE_ID',
			shouldRecountSortIndexes: false,
		);

		$finalItems = [];
		$collect = static function (CheckList $item, int $parentId) use (&$collect, &$finalItems): void {
			$fields = $item->getFields();
			$fields['PARENT_ID'] = $parentId;
			$finalItems[$item->getNodeId()] = $fields;
			$childParentId = (int)($fields['ID'] ?? 0);
			foreach ($item->getDescendants() as $child)
			{
				$collect($child, $childParentId > 0 ? $childParentId : -1);
			}
		};
		foreach ($roots as $root)
		{
			$collect($root, 0);
		}
		$expectedIds = array_values(array_filter(array_map('intval', array_column($newItems, 'ID')), static fn ($id): bool => $id > 0));
		$plannedIds = array_values(array_filter(array_map('intval', array_column($finalItems, 'ID')), static fn ($id): bool => $id > 0));
		sort($expectedIds);
		sort($plannedIds);
		if (
			count($finalItems) !== count($newItems)
			|| $expectedIds !== $plannedIds
			|| count($expectedIds) !== count(array_unique($expectedIds))
		)
		{
			return static::addErrorToResult($result, 'ACTION_NOT_ALLOWED', self::ACTION_MODIFY);
		}

		$keptIds = array_filter(array_column($finalItems, 'ID'), static fn ($id): bool => (int)$id > 0);
		$removeIds = array_diff(array_keys($oldItems), $keptIds);

		$result->setData(['PLAN' => [
			'ENTITY_ID' => $entityId,
			'USER_ID' => $userId,
			'OLD_ITEMS' => $oldItems,
			'ROOTS' => $roots,
			'FINAL_ITEMS' => $finalItems,
			'REMOVE_IDS' => $removeIds,
		]]);

		return $result;
	}

	/**
	 * Deletes the checklist snapshot that was checked for access.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws SystemException
	 */
	public static function deleteAll($entityId, $userId)
	{
		$deleteResult = new Result();
		$items = static::getList(
			['ID', static::$entityIdName, 'CREATED_BY', 'TITLE'],
			[static::$entityIdName => $entityId]
		);

		if (empty($items))
		{
			if (!static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT))
			{
				return static::addErrorToResult($deleteResult, 'ACTION_NOT_ALLOWED', self::ACTION_REMOVE);
			}

			return $deleteResult;
		}

		foreach ($items as $item)
		{
			$accessModel = ChecklistModel::createFromArray($item);
			if (!static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $accessModel))
			{
				return static::addErrorToResult($deleteResult, 'ACTION_NOT_ALLOWED', self::ACTION_REMOVE);
			}
		}

		static::doMergePreActions($entityId, $userId);
		static::enableDeferredActionsMode();

		try
		{
			static::deleteByCheckListsIds(array_keys($items));
			static::doDeletePostActions($entityId, $userId, ['ITEMS' => $items]);
			static::doMergePostActions($entityId, $userId, ['PARAMETERS' => []]);
		}
		finally
		{
			static::disableDeferredActionsMode();
		}

		return $deleteResult;
	}

	/**
	 * Moves item before or after another item depending on position.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $itemToMove
	 * @param int $relatedItemId
	 * @param string $position
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function moveItem(
		$entityId,
		$userId,
		$itemToMove,
		$relatedItemId,
		$position = self::MOVING_POSITION_AFTER
	)
	{
		$moveResult = new Result();

		if (
			!static::isItemBoundToEntity($entityId, $itemToMove)
			|| !static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $itemToMove)
		)
		{
			$code = 'ACTION_NOT_ALLOWED';
			$moveResult = static::addErrorToResult($moveResult, $code, self::ACTION_REORDER);
			return $moveResult;
		}

		$items = static::getByEntityId($entityId);
		$relatedItemId = (int)$relatedItemId;

		if (!isset($items[$relatedItemId]))
		{
			$code = 'ACTION_NOT_ALLOWED';
			$moveResult = static::addErrorToResult($moveResult, $code, self::ACTION_REORDER);
			return $moveResult;
		}

		$itemToMoveFields = $itemToMove->getFields();
		$itemToMoveId = (int)$itemToMoveFields['ID'];

		$sortIndex = (int)$items[$relatedItemId]['SORT_INDEX'];
		$newParentId = (int)$items[$relatedItemId]['PARENT_ID'];

		$previousParentId = $newParentId;
		$visitedParentIds = [];

		while ($previousParentId !== 0)
		{
			if ($previousParentId === $itemToMoveId)
			{
				$moveResult = static::addErrorToResult($moveResult, 'NO_LOOPS_AVAILABLE');
				return $moveResult;
			}

			// walking a chain that left the entity's own items or already looped inside them would
			// never reach the moved item and would never end; and such a parent is no place of this
			// entity's tree, so the move is refused the way any item the entity does not own is
			if (!isset($items[$previousParentId]) || isset($visitedParentIds[$previousParentId]))
			{
				$code = 'ACTION_NOT_ALLOWED';
				$moveResult = static::addErrorToResult($moveResult, $code, self::ACTION_REORDER);
				return $moveResult;
			}

			$visitedParentIds[$previousParentId] = true;
			$previousParentId = (int)$items[$previousParentId]['PARENT_ID'];
		}

		$newFields = [
			'SORT_INDEX' => ($position === static::MOVING_POSITION_BEFORE? $sortIndex : $sortIndex + 1)
		];

		if ((int)$itemToMoveFields['PARENT_ID'] !== $newParentId)
		{
			$newFields['PARENT_ID'] = $newParentId;
		}

		$itemToMove->setFields($newFields);
		$moveResult = $itemToMove->save();

		return $moveResult;
	}

	/**
	 * Completes checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function complete($entityId, $userId, $checkList)
	{
		$completeResult = static::update($entityId, $userId, $checkList, ['IS_COMPLETE' => true]);
		return $completeResult;
	}

	/**
	 * Completes all checklists recursively starting from $checkList.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function completeAll(int $entityId, int $userId, CheckList $checkList): Result
	{
		$completeAllResult = new Result();

		if (!static::isItemBoundToEntity($entityId, $checkList))
		{
			$code = 'ACTION_NOT_ALLOWED';
			$completeAllResult = static::addErrorToResult($completeAllResult, $code, self::ACTION_TOGGLE);
			return $completeAllResult;
		}

		$items = static::getByEntityId($entityId);
		$itemsTree = static::getObjectStructuredRoots($items, $entityId, $userId);

		/** @var CheckList $item */
		foreach ($itemsTree as $item)
		{
			if ($checkListToComplete = $item->findById($checkList->getFields()['ID']))
			{
				return static::updateComposite($entityId, $userId, $checkListToComplete, ['IS_COMPLETE' => 'Y']);
			}
		}

		return $completeAllResult;
	}


	/**
	 * Renews checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function renew($entityId, $userId, $checkList)
	{
		$renewResult = static::update($entityId, $userId, $checkList, ['IS_COMPLETE' => false]);
		return $renewResult;
	}

	/**
	 * Adds members to checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param $members
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function addMembers($entityId, $userId, $checkList, $members)
	{
		$addMembersResult = new Result();

		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_MODIFY))
		{
			return $refusal;
		}

		$fieldsChecking = static::checkFields(['MEMBERS' => $members]);
		if (!$fieldsChecking->isSuccess())
		{
			$addMembersResult->loadErrors($fieldsChecking->getErrors());
			return $addMembersResult;
		}

		$members = array_map(
			static function($data)
			{
				return (!is_array($data)? ['TYPE' => $data] : $data);
			},
			$members
		);

		$checkList->addMembers($members);
		$addMembersResult = $checkList->save();

		return $addMembersResult;
	}

	/**
	 * Removes members from checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param $membersIds
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function removeMembers($entityId, $userId, $checkList, $membersIds)
	{
		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_MODIFY))
		{
			return $refusal;
		}

		$checkList->removeMembers($membersIds);
		$removeMembersResult = $checkList->save();

		return $removeMembersResult;
	}

	/**
	 * Attaches file represented by base64 content to checklist.
	 * This function uploads file on bitrix24 disk before attaching.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param array $attachmentParameters - consists of NAME => (string)$name and CONTENT => (base64)$content
	 * @return Result
	 */
	public static function addAttachmentByContent($entityId, $userId, $checkList, $attachmentParameters)
	{
		$addAttachmentResult = new Result();

		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_MODIFY))
		{
			return $refusal;
		}

		try
		{
			Attachment::add($checkList->getFields()['ID'], $attachmentParameters, [
				'USER_ID' => $userId,
				'ENTITY_ID' => static::$userFieldsEntityIdName,
				'FIELD_NAME' => 'UF_CHECKLIST_FILES',
			]);
		}
		catch (Exception $exception)
		{
			$addAttachmentResult = static::addErrorToResult($addAttachmentResult, 'ATTACHMENT_ADDING_FAILED');
			return $addAttachmentResult;
		}

		$addAttachmentResult->setData(['ITEM' => $checkList]);

		return $addAttachmentResult;
	}

	/**
	 * Attaches file from bitrix24 disk to checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param array $filesIds
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function addAttachmentsFromDisk($entityId, $userId, $checkList, $filesIds)
	{
		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_MODIFY))
		{
			return $refusal;
		}

		$checkList->addAttachments($filesIds);
		$addAttachmentsResult = $checkList->save();

		return $addAttachmentsResult;
	}

	/**
	 * Removes attachments from checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param array $attachmentsIds
	 * @return Result
	 * @throws ArgumentException
	 * @throws NotImplementedException
	 * @throws ObjectException
	 * @throws ObjectPropertyException
	 * @throws SqlQueryException
	 * @throws SystemException
	 */
	public static function removeAttachments($entityId, $userId, $checkList, $attachmentsIds)
	{
		if ($refusal = static::guardItemWrite($entityId, $userId, $checkList, self::ACTION_MODIFY))
		{
			return $refusal;
		}

		$checkList->removeAttachments($attachmentsIds);
		$removeAttachmentsResult = $checkList->save();

		return $removeAttachmentsResult;
	}

	public static function checkAccess($entityId, $userId, $action, $params = null)
	{
		$accessController = static::getAccessControllerClass();
		return $accessController::can($userId, $action, $entityId, $params);
	}

	/**
	 * Checks that the item an operation is addressed to belongs to the entity it is performed on.
	 *
	 * An item carrying no ENTITY_ID passes on purpose: adding an item asks for rights before the
	 * entity is assigned to it, so at that point there is nothing to compare against. The check
	 * therefore covers an existing item only as far as the caller supplies its binding, and a
	 * caller addressing an existing item is required to read it with the entity in the filter.
	 * An item built from a bare ID carries no binding and is not verified here.
	 *
	 * @param int $entityId
	 * @param CheckList $checkList
	 * @return bool
	 */
	protected static function isItemBoundToEntity($entityId, $checkList): bool
	{
		$itemEntityId = (int)($checkList->getFields()['ENTITY_ID'] ?? 0);

		return $itemEntityId <= 0 || $itemEntityId === (int)$entityId;
	}

	/**
	 * Checks that the item belongs to the entity and that the user may edit its checklist.
	 * A single item write refusing by ACTION_CHECKLIST_EDIT must go through this guard; one refusing
	 * by another action, or leaving the rights to the calls it delegates to, still has to check
	 * isItemBoundToEntity() on its own.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 * @param int $action action code the refusal is reported for
	 * @return Result|null refusal result, or null when the write is allowed
	 */
	protected static function guardItemWrite($entityId, $userId, $checkList, int $action): ?Result
	{
		if (
			static::isItemBoundToEntity($entityId, $checkList)
			&& static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $checkList)
		)
		{
			return null;
		}

		return static::addErrorToResult(new Result(), 'ACTION_NOT_ALLOWED', $action);
	}

	abstract protected static function getAccessControllerClass(): string;

	/**
	 * Checks if action is allowed for user and entity.
	 *
	 * @param int $entityId
	 * @param ?CheckList $checkList
	 * @param int $userId
	 * @param $actionId
	 * @return bool
	 */
	public static function isActionAllowed($entityId, $checkList, $userId, $actionId)
	{
		$action = ActionDictionary::ACTION_CHECKLIST_EDIT;

		if ($actionId == self::ACTION_ADD)
		{
			$action = ActionDictionary::ACTION_CHECKLIST_ADD;
		}
		elseif ($actionId == self::ACTION_TOGGLE)
		{
			$action = ActionDictionary::ACTION_CHECKLIST_TOGGLE;
		}

		return static::checkAccess($entityId, $userId, $action, $checkList);
	}

	/**
	 * Returns array of roots with subtrees as array structures.
	 *
	 * @param array $sourceArray
	 * @param string $keyToParent
	 * @return array
	 */
	public static function getArrayStructuredRoots(array $sourceArray, $keyToParent = 'PARENT_ID')
	{
		$roots = [];
		$result = [];

		foreach ($sourceArray as $id => $item)
		{
			if (!isset($sourceArray[$id]['SUB_TREE']))
			{
				$sourceArray[$id]['SUB_TREE'] = [];
			}

			if ($item[$keyToParent] && isset($sourceArray[$item[$keyToParent]]))
			{
				$sourceArray[$item[$keyToParent]]['SUB_TREE'][$id] =& $sourceArray[$id];
			}
			else
			{
				$roots[] = $id;
			}
		}

		foreach ($roots as $root)
		{
			$result[$root] = $sourceArray[$root];
		}

		return $result;
	}

	/**
	 * Keeps unique integer indexes, including sparse ones, and normalizes only invalid sibling sets.
	 * Empty parent identifiers belong to the root sibling set.
	 */
	private static function normalizeInvalidSortIndexesByPayloadOrder(array $items, string $keyToParent): array
	{
		$siblingItemKeys = [];

		foreach ($items as $itemKey => $item)
		{
			$parentNodeId = (string)($item[$keyToParent] ?? 0);
			$parentNodeId = $parentNodeId === '' || !isset($items[$parentNodeId]) ? '0' : $parentNodeId;
			$siblingItemKeys[$parentNodeId][] = $itemKey;
		}

		foreach ($siblingItemKeys as $itemKeys)
		{
			$uniqueSortIndexes = [];

			foreach ($itemKeys as $itemKey)
			{
				$sortIndex = $items[$itemKey]['SORT_INDEX'] ?? null;
				$sortIndex = filter_var($sortIndex, FILTER_VALIDATE_INT);
				if ($sortIndex === false || isset($uniqueSortIndexes[$sortIndex]))
				{
					break;
				}

				$uniqueSortIndexes[$sortIndex] = true;
			}

			if (count($uniqueSortIndexes) === count($itemKeys))
			{
				continue;
			}

			foreach ($itemKeys as $sortIndex => $itemKey)
			{
				$items[$itemKey]['SORT_INDEX'] = $sortIndex;
			}
		}

		return $items;
	}

	/**
	 * Returns array of roots with subtrees as object structures.
	 *
	 * @param array $items
	 * @param int $entityId
	 * @param int $userId
	 * @param string $keyToParent
	 * @param bool $shouldRecountSortIndexes
	 * @return array
	 * @throws NotImplementedException
	 */
	public static function getObjectStructuredRoots(
		$items,
		$entityId,
		$userId,
		$keyToParent = 'PARENT_ID',
		bool $shouldRecountSortIndexes = true
	)
	{
		$result = [];

		$arrayStructuredRoots = static::getArrayStructuredRoots($items, $keyToParent);
		foreach ($arrayStructuredRoots as $root)
		{
			$checkList = static::makeCheckListItem(
				$root,
				$entityId,
				$userId,
				$shouldRecountSortIndexes,
			);
			$checkList->setFields(['PARENT_ID' => 0]);

			$result[] = $checkList;
		}

		return $result;
	}

	/**
	 * @param array $root
	 * @param int $entityId
	 * @param int $userId
	 * @param bool $shouldRecountSortIndexes
	 * @return CheckList
	 * @throws NotImplementedException
	 */
	private static function makeCheckListItem(
		$root,
		$entityId,
		$userId,
		bool $shouldRecountSortIndexes = true
	)
	{
		static::$nodeId++;

		$nodeId = (isset($root['NODE_ID'])? $root['NODE_ID'] : static::$nodeId);
		$fields = $root;
		$fields['ENTITY_ID'] = $entityId;
		/** @var CheckListFacade $facade */
		$facade = static::class;

		$tree = new CheckList($nodeId, $userId, $facade, $fields, $shouldRecountSortIndexes);

		foreach ($root['SUB_TREE'] as $item)
		{
			$tree->add(static::makeCheckListItem($item, $entityId, $userId, $shouldRecountSortIndexes));
		}

		return $tree;
	}

	/**
	 * Drops the item fields a caller may not set, so a row written by a request never gets its owner
	 * from that request. Callers that copy rows of storage keep their fields: they build the items
	 * through getObjectStructuredRoots() and do not go through merge().
	 *
	 * @param array $items
	 * @return array
	 */
	private static function getFilteredItemsToMerge(array $items): array
	{
		$allowedFields = array_flip(self::MERGE_ITEM_FIELDS);

		return array_map(
			static function($item) use ($allowedFields)
			{
				return (is_array($item) ? array_intersect_key($item, $allowedFields) : $item);
			},
			$items
		);
	}

	/**
	 * @param array $items
	 * @param array $entityItems
	 * @param int $checkedItemsCount
	 * @return bool
	 */
	private static function checkMergeItemIds(
		array $items,
		array $entityItems,
		int &$checkedItemsCount,
	): bool
	{
		foreach ($items as $item)
		{
			$checkedItemsCount++;

			if (isset($item['ID']) && !isset($entityItems[(int)$item['ID']]))
			{
				return false;
			}

			if (!static::checkMergeItemIds($item['SUB_TREE'] ?? [], $entityItems, $checkedItemsCount))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Checks fields before adding checklist.
	 *
	 * @param array $fields
	 * @return Result
	 */
	public static function checkFieldsForAdd(array $fields)
	{
		return static::checkFields($fields, ['MODE' => 'add']);
	}

	/**
	 * Checks fields before updating checklist.
	 *
	 * @param array $fields
	 * @return Result
	 */
	public static function checkFieldsForUpdate(array $fields)
	{
		return static::checkFields($fields, ['MODE' => 'update']);
	}

	/**
	 * @param array $fields
	 * @param array $parameters
	 * @return Result
	 */
	private static function checkFields(array $fields, array $parameters = [])
	{
		$checkResult = new Result();

		if (!array_key_exists('TITLE', $fields) && $parameters['MODE'] === 'add')
		{
			$checkResult = static::addErrorToResult($checkResult, 'EMPTY_TITLE');
		}
		else if (empty($fields) && $parameters['MODE'] === 'update')
		{
			$checkResult = static::addErrorToResult($checkResult, 'EMPTY_FIELDS');
		}

		$allowedFields = ['TITLE', 'PARENT_ID', 'SORT_INDEX', 'IS_COMPLETE', 'IS_IMPORTANT', 'MEMBERS', 'ATTACHMENTS'];
		foreach (array_keys($fields) as $fieldName)
		{
			if (!in_array($fieldName, $allowedFields, true))
			{
				$checkResult = static::addErrorToResult($checkResult, 'NOT_ALLOWED_FIELD', $fieldName);
			}
		}

		if (array_key_exists('MEMBERS', $fields))
		{
			if (!$fields['MEMBERS'])
			{
				$fields['MEMBERS'] = [];
			}

			foreach ($fields['MEMBERS'] as $id => $data)
			{
				$type = $data;

				if (is_array($data))
				{
					$type = $data['TYPE'];
				}

				if (!in_array($type, [self::MEMBER_ACCOMPLICE, self::MEMBER_AUDITOR], true))
				{
					$checkResult = static::addErrorToResult($checkResult, 'WRONG_MEMBER_TYPE', $type);
				}
			}
		}

		return $checkResult;
	}

	/**
	 * @param array $select
	 * @param array $filter
	 * @param array $order
	 * @return array
	 */
	private static function getFilteredFields($select, $filter, $order)
	{
		return [
			static::getFilteredSelect($select),
			static::getFilteredFilter($filter),
			static::getFilteredOrder($order),
		];
	}

	/**
	 * @param array $select
	 * @return array
	 */
	private static function getFilteredSelect($select)
	{
		$filteredSelect = [];

		if (empty($select))
		{
			$select = static::$selectFields;
		}

		foreach (array_values($select) as $field)
		{
			if (in_array($field, static::$selectFields, true))
			{
				if ($field === 'MEMBERS')
				{
					foreach (static::$memberFields as $userField)
					{
						if ($userField === 'USER_ID')
						{
							$value = 'IM.USER_ID';
						}
						else if ($userField === 'USER_TYPE')
						{
							$value = 'IM.TYPE';
						}
						else
						{
							$value = 'IM.USER.'.str_replace('USER_', '', $userField);
						}

						$filteredSelect[$userField] = $value;
					}
					continue;
				}

				if ($field === 'PARENT_ID')
				{
					$filteredSelect[$field] = 'IT.PARENT_ID';
					continue;
				}

				if ($field === 'ATTACHMENTS')
				{
					if (ModuleManager::isModuleInstalled('disk'))
					{
						$filteredSelect[] = 'UF_CHECKLIST_FILES';
					}
					continue;
				}

				$filteredSelect[] = $field;
			}
		}

		if (!in_array('ID', $filteredSelect, true))
		{
			$filteredSelect[] = 'ID';
		}

		return $filteredSelect;
	}

	/**
	 * @param array $filter
	 * @return array
	 */
	private static function getFilteredFilter($filter)
	{
		$filteredFilter = [];

		foreach ($filter as $field => $value)
		{
			if (in_array($field, static::$filterFields, true))
			{
				if ($field === 'PARENT_ID')
				{
					$filteredFilter['IT.PARENT_ID'] = $value;
					continue;
				}

				$filteredFilter[$field] = $value;
			}
		}

		return $filteredFilter;
	}

	/**
	 * @param array $order
	 * @return array
	 */
	private static function getFilteredOrder($order)
	{
		$filteredOrder = [];
		$availableSorts = ['asc', 'desc', 'ASC', 'DESC'];

		if (empty($order))
		{
			$order = [static::$entityIdName => 'DESC', 'SORT_INDEX' => 'ASC', 'ID' => 'DESC'];
		}

		foreach ($order as $field => $sort)
		{
			if (in_array($field, static::$orderFields, true) && in_array($sort, $availableSorts, true))
			{
				if ($field === 'PARENT_ID')
				{
					$filteredOrder['IT.PARENT_ID'] = $sort;
					continue;
				}

				$filteredOrder[$field] = $sort;
			}
		}

		return $filteredOrder;
	}

	/**
	 * @param array $item
	 * @param array $items
	 * @param array $select
	 * @return array
	 */
	private static function processItemMembers($item, $items, $select)
	{
		$processedItem = $item;

		if (empty($select) || in_array('MEMBERS', $select, true))
		{
			$processedItem['MEMBERS'] = [];

			$id = $processedItem['ID'];
			$userId = $processedItem['USER_ID'] ?? null;

			if (
				isset($userId)
				|| (
					array_key_exists($id, $items)
					&& $items[$id]
				)
			)
			{
				$userFields = [];

				foreach (static::$memberFields as $field)
				{
					$userFields[str_replace('USER_', '', $field)] = $processedItem[$field];
				}

				$member = [
					'ID' => $userId,
					'TYPE' => $processedItem['USER_TYPE'],
					'NAME' => User::formatName($userFields),
					'PERSONAL_PHOTO' => $processedItem['USER_PERSONAL_PHOTO'],
					'PERSONAL_GENDER' => $processedItem['USER_PERSONAL_GENDER'],
					'IMAGE' => Avatar::getSrc($processedItem['USER_PERSONAL_PHOTO']),
					'IS_COLLABER' => $userId && \Bitrix\Tasks\Integration\Extranet\User::isCollaber($userId),
				];

				if (isset($items[$id]))
				{
					$items[$id]['MEMBERS'][] = $member;
					return $items[$id];
				}

				$processedItem['MEMBERS'][] = $member;
			}

			foreach (static::$memberFields as $field)
			{
				unset($processedItem[$field]);
			}
		}

		return $processedItem;
	}

	/**
	 * @param array $item
	 * @param array $select
	 * @return array
	 */
	private static function processItemAttachments($item, $select)
	{
		$processedItem = $item;

		if (
			(empty($select) || in_array('ATTACHMENTS', $select, true))
			&& ModuleManager::isModuleInstalled('disk')
		)
		{
			/** @noinspection PhpVariableNamingConventionInspection */
			global $USER_FIELD_MANAGER;

			$processedItem['ATTACHMENTS'] = [];

			if ($processedItem['UF_CHECKLIST_FILES'] ?? null)
			{
				$userFields = $USER_FIELD_MANAGER->GetUserFields(static::$userFieldsEntityIdName, $item['ID'], LANGUAGE_ID);
				$value = $userFields['UF_CHECKLIST_FILES']['VALUE'];

				if (!UserField::isValueEmpty($value))
				{
					foreach ($value as $attachmentId)
					{
						$processedItem['ATTACHMENTS'][$attachmentId] = Attachment::getById($attachmentId);
					}
					$processedItem['UF_CHECKLIST_FILES'] = $userFields['UF_CHECKLIST_FILES'];
				}
			}
		}

		return $processedItem;
	}

	/**
	 * @param array $item
	 * @param array $select
	 * @return array
	 */
	private static function processItemCommons($item, $select)
	{
		$processedItem = $item;

		if (array_key_exists('PARENT_ID', $processedItem) && $processedItem['PARENT_ID'] === null)
		{
			$processedItem['PARENT_ID'] = 0;
		}

		if (array_key_exists(static::$entityIdName, $processedItem))
		{
			$processedItem['ENTITY_ID'] = $processedItem[static::$entityIdName];
		}

		if (!empty($select) && !in_array('ID', $select, true))
		{
			unset($processedItem['ID']);
		}

		return $processedItem;
	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @param array $items rows read from storage, so the rules may trust their owner and binding
	 * @return mixed
	 */
	public static function fillActionsForItems($entityId, $userId, $items)
	{
		if (empty($items))
		{
			return $items;
		}

		$items = array_map(
			static function($item) use ($entityId, $userId)
			{
				$checkList = ChecklistModel::createFromArray($item);

				// both actions of the drawing contract are the very same right, so it is checked once
				$canEdit = static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_EDIT, $checkList);

				$item['ACTION'] = [
					'MODIFY' => $canEdit,
					'REMOVE' => $canEdit,
					'TOGGLE' => static::checkAccess($entityId, $userId, ActionDictionary::ACTION_CHECKLIST_TOGGLE, $checkList),
				];

				return $item;
			},
			$items
		);

		return $items;
	}

	/**
	 * @param Result $result
	 * @param string $code
	 * @param mixed $argument
	 * @return Result
	 */
	protected static function addErrorToResult($result, $code, $argument = null)
	{
		$actions = static::ACTIONS['COMMON'] + static::ACTIONS['ITEM'];
		$replaces = [
			'NOT_ALLOWED_FIELD' => '#FIELD_NAME#',
			'WRONG_MEMBER_TYPE' => '#TYPE#',
		];

		if ($code === 'ACTION_NOT_ALLOWED' && isset($actions[$argument]))
		{
			$actionName = Loc::getMessage(static::$locPrefix.$actions[$argument]);
			$message = str_replace('#ACTION_NAME#', $actionName, Loc::getMessage(static::$locPrefix.$code));
		}
		else if (array_key_exists($code, $replaces))
		{
			$message = str_replace($replaces[$code], $argument, Loc::getMessage(static::$locPrefix.$code));
		}
		else
		{
			$message = Loc::getMessage(static::$locPrefix.$code);
		}

		$result->addError($code, $message);

		return $result;
	}

	/**
	 * Returns checklists with actions for entity if entity is accessible for reading.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @return array
	 */
	public static function getItemsForEntity($entityId, $userId)
	{
		return [];
	}

	/**
	 * Does some actions after adding checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $checkList
	 */
	public static function doAddPostActions($entityId, $userId, $checkList)
	{

	}

	/**
	 * Does some actions after updating checklist.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param CheckList $oldCheckList
	 * @param CheckList $newCheckList
	 */
	public static function doUpdatePostActions($entityId, $userId, $oldCheckList, $newCheckList)
	{

	}

	/**
	 * Does some actions after deleting checklists.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param array $data
	 */
	public static function doDeletePostActions($entityId, $userId, $data = [])
	{

	}

	/**
	 * Does some actions before merging checklists.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param array $data
	 */
	public static function doMergePreActions($entityId, $userId, $data = [])
	{

	}

	/**
	 * Does some actions after merging checklists.
	 *
	 * @param int $entityId
	 * @param int $userId
	 * @param array $data
	 */
	public static function doMergePostActions($entityId, $userId, $data = [])
	{

	}

	/**
	 * Returns array of fields suitable for table data adding or updating.
	 *
	 * @param array $fields
	 * @return array
	 */
	public static function getFieldsForTable($fields)
	{
		return [];
	}

	/**
	 * Logs error message.
	 *
	 * @param string $message
	 */
	public static function logError($message)
	{

	}

	/**
	 * @param int $entityId
	 * @param int $userId
	 * @return array
	 */
	protected static function fillCommonAccessActions($entityId, $userId)
	{
		return [];
	}

	/**
	 * @param int $entityId
	 * @param CheckList $checkList
	 * @param int $userId
	 * @return array
	 */
	protected static function fillItemAccessActions($entityId, $checkList, $userId)
	{
		return [];
	}

	protected static function onAfterMerge(array $traversedItems, int $userId, int $taskId, array $parameters): void
	{
	}

	protected static function onAfterUpdate(int $taskId): void
	{
	}
}
