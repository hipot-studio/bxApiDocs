<?php

namespace Bitrix\Crm\Controller\Action\Entity;

use Bitrix\Crm\Item;
use Bitrix\Main;
use Bitrix\Crm;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\Duplicate\GroupMergeGuard;
use Bitrix\Crm\V2\Internal\Service\Duplicate\GroupMergeRejectedException;

/**
 * Class MergeAction
 * @package Bitrix\Crm\Controller\Action\Entity
 * @example BX.ajax.runAction("crm.api.entity.mergeBatch", { data: { params: { gridId: "CONTACT_LIST", entityTypeId: 3, entityIds: [ 100, 101 ] } } });
 */
class MergeBatchAction extends Main\Engine\Action
{
	/** Nothing is merged: the records hold fields hidden from the user, who is to confirm the merge first. */
	public const STATUS_CLOSED_FIELDS = 'CLOSED_FIELDS';

	final public function run(array $params): ?array
	{
		if(!Crm\Security\EntityAuthorization::isAuthorized())
		{
			$this->addError(new Main\Error('Access denied.'));

			return null;
		}

		$entityTypeID = isset($params['entityTypeId']) ? (int)$params['entityTypeId'] : \CCrmOwnerType::Undefined;
		if($entityTypeID === \CCrmOwnerType::Undefined)
		{
			$this->addError(new Main\Error('The parameter entityTypeId is required.'));

			return null;
		}

		$entityIDs = isset($params['entityIds']) && is_array($params['entityIds']) ? $params['entityIds'] : null;
		if ($entityTypeID === \CCrmOwnerType::Deal)
		{
			$restriction = \Bitrix\Crm\Restriction\RestrictionManager::getWebFormResultsRestriction();
			if (!$restriction->hasPermission())
			{
				$restrictedItemIds = $restriction->filterRestrictedItemIds(
					$entityTypeID,
					$entityIDs,
				);
				if (!empty($restrictedItemIds))
				{
					Container::getInstance()->getLocalization()->loadMessages();
					$this->addError(new Main\Error(Main\Localization\Loc::getMessage('CRM_FEATURE_RESTRICTION_ERROR')));

					return null;
				}
			}
		}

		$factory = Container::getInstance()->getFactory($entityTypeID);
		if (!$factory)
		{
			$this->addError(Crm\Controller\ErrorCode::getOwnerNotFoundError());

			return null;
		}

		$requestedRootEntityID = is_array($entityIDs) ? (int)reset($entityIDs) : 0;
		$duplicateSearch = null;
		if (isset($params['extras']) && is_array($params['extras']) && array_key_exists('duplicateSearch', $params['extras']))
		{
			$duplicateSearch = is_array($params['extras']['duplicateSearch'])
				? $params['extras']['duplicateSearch']
				: [];
		}

		$effectiveEntityIDs = $this->filterExistsItems($factory, $entityIDs);
		$mergeGuard = new GroupMergeGuard();
		try
		{
			if (
				$requestedRootEntityID > 0
				&& (int)($duplicateSearch['runId'] ?? 0) > 0
				&& (int)($duplicateSearch['groupId'] ?? 0) > 0
				&& !in_array($requestedRootEntityID, $effectiveEntityIDs, true)
			)
			{
				throw new GroupMergeRejectedException();
			}

			if (empty($effectiveEntityIDs))
			{
				$this->addError(new Main\Error('The parameter entityIds does not contains valid elements.'));

				return null;
			}

			if(count($effectiveEntityIDs) < 2)
			{
				$this->addError(new Main\Error('The parameter entityIds must contains at least two elements.'));

				return null;
			}

			//TODO: Resolve Root entity through API
			$rootEntityID = array_shift($effectiveEntityIDs);
			if($factory->getItem($rootEntityID) === null)
			{
				return ['STATUS' => 'NOT_FOUND'];
			}

			$currentUserID = \CCrmSecurityHelper::GetCurrentUserID();

			return $mergeGuard->run(
				$duplicateSearch,
				$currentUserID,
				$entityTypeID,
				array_merge([$rootEntityID], $effectiveEntityIDs),
				function() use ($entityTypeID, $currentUserID, $effectiveEntityIDs, $rootEntityID, $params): array {
					$enablePermissionCheck = !\CCrmPerms::IsAdmin($currentUserID);
					$merger = Crm\Merger\EntityMerger::create($entityTypeID, $currentUserID, $enablePermissionCheck);
					$merger->setConflictResolutionMode(Crm\Merger\ConflictResolutionMode::ASK_USER);

					$result = [
						'STATUS' => 'SUCCESS',
						'ENTITY_IDS' => $effectiveEntityIDs,
					];

					$isClosedFieldsCheckRequested = ($params['checkClosedFields'] ?? 'N') === 'Y'
						&& ($params['closedFieldsConfirmed'] ?? 'N') !== 'Y';
					if ($isClosedFieldsCheckRequested && $merger->hasFieldsClosedToReader($effectiveEntityIDs, $rootEntityID))
					{
						$result['STATUS'] = self::STATUS_CLOSED_FIELDS;

						return $result;
					}

					try
					{
						$merger->mergeBatch($effectiveEntityIDs, $rootEntityID);
					}
					catch(Crm\Merger\EntityMergerException $error)
					{
						$result['STATUS'] = $error->getCode() === Crm\Merger\EntityMergerException::CONFLICT_OCCURRED
							? 'CONFLICT'
							: 'ERROR';
						$this->addError(new Main\Error($error->getLocalizedMessage()));
					}
					catch(\Exception $error)
					{
						$result['STATUS'] = 'ERROR';
						$this->addError(new Main\Error($error->getMessage()));
					}

					return $result;
				},
			);
		}
		catch (GroupMergeRejectedException $error)
		{
			$this->addError(new Main\Error(
				$error->getMessage(),
				GroupMergeRejectedException::ERROR_CODE,
			));

			return null;
		}
	}

	private function filterExistsItems(Crm\Service\Factory $factory, array $ids): array
	{
		$ids = array_map(static fn (mixed $id) => (int)$id, $ids);
		if (empty($ids))
		{
			return [];
		}

		$items = $factory->getItems([
			'select' => ['ID'],
			'filter' => ['@ID' => $ids],
		]);

		$existsIds = array_map(static fn (Item $item) => $item->getId(), $items);
		$isExistsCallback = static fn (int $id) => in_array($id, $existsIds, true);

		return array_filter($ids, $isExistsCallback);
	}
}
