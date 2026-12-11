<?php

namespace Bitrix\Crm\Controller\Activity;

use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use CCrmActivity;

class Binding extends Base
{
	protected CCrmActivity $activityEntity;
	protected UserPermissions $userPermissions;

	protected function init(): void
	{
		parent::init();

		$this->activityEntity = new CCrmActivity();
		$this->userPermissions = Container::getInstance()->getUserPermissions();
	}

	public function listAction(int $activityId): ?array
	{
		if (!$this->doesActivityExist($activityId))
		{
			return null;
		}
		$bindings = $this->getExistingBindings($activityId);
		if (is_null($bindings))
		{
			return null;
		}

		// A contact or a company bound next to a record whose client field is closed to the reader is its value.
		$bindings = $this->concealment()->bindingsOfActivity($bindings);

		$result = [];
		foreach ($bindings as $binding)
		{
			$entityTypeId = (int)$binding['OWNER_TYPE_ID'];
			$entityId = (int)$binding['OWNER_ID'];
			if ($this->canView($entityTypeId, $entityId))
			{
				$result[] = [
					'entityTypeId' => $entityTypeId,
					'entityId' => $entityId,
				];
			}
		}

		return $result;
	}

	public function addAction(int $activityId, int $entityTypeId, int $entityId): ?bool
	{
		if (!$this->doesActivityExist($activityId))
		{
			return null;
		}

		if (!$this->canEdit($entityTypeId, $entityId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		if (!$this->doesEntityExist($entityTypeId, $entityId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$bindings = $this->getExistingBindings($activityId);
		if (is_null($bindings))
		{
			return null;
		}

		if (!$this->canAccessActivity($bindings))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		if ($this->isBindingClosedToReader($bindings, $entityTypeId, $entityId))
		{
			// The answer of a write that was told nothing: the one a client of a closed type not bound yet gets.
			return true;
		}

		$bindings = $this->addBinding($bindings, $entityTypeId, $entityId);
		if (is_null($bindings))
		{
			$this->addError(
				new Error(
					Loc::getMessage('CRM_ACTIVITY_BINDING_ALREADY_BOUND_ERROR'),
					'ACTIVITY_IS_ALREADY_BOUND'
				)
			);

			return null;
		}

		return $this->updateBindings($activityId, $bindings);
	}

	public function deleteAction(int $activityId, int $entityTypeId, int $entityId): ?bool
	{
		if (!$this->doesActivityExist($activityId))
		{
			return null;
		}

		if (!$this->canEdit($entityTypeId, $entityId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$bindings = $this->getExistingBindings($activityId);
		if (is_null($bindings))
		{
			return null;
		}

		$bindings = $this->isBindingClosedToReader($bindings, $entityTypeId, $entityId)
			? null
			: $this->removeBinding($bindings, $entityTypeId, $entityId)
		;
		if (is_null($bindings))
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_ACTIVITY_BINDING_NOT_BOUND_ERROR'),
				'BINDING_NOT_FOUND'
			));

			return null;
		}

		if (!count($bindings))
		{
			$this->addError(new Error(
				Loc::getMessage('CRM_ACTIVITY_BINDING_LAST_BINDING_ERROR'),
				'LAST_BINDING_CANNOT_BE_DELETED'
			));

			return null;
		}

		return $this->updateBindings($activityId, $bindings);
	}

	public function moveAction(
		int $activityId,
		int $sourceEntityTypeId,
		int $sourceEntityId,
		int $targetEntityTypeId,
		int $targetEntityId
	): ?bool
	{
		if (!$this->doesActivityExist($activityId))
		{
			return null;
		}

		if (
			!$this->canEdit($sourceEntityTypeId, $sourceEntityId)
			|| !$this->canEdit($targetEntityTypeId, $targetEntityId)
		)
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		if (!$this->doesEntityExist($targetEntityTypeId, $targetEntityId))
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		if ($sourceEntityId === $targetEntityId)
		{
			$this->addError(
				new Error(
					'Source and target entity ID cannot be equal',
					'SOURCE_AND_TARGET_ENTITY_ID_ARE_EQUAL_ERROR'
				)
			);

			return null;
		}

		if ($sourceEntityTypeId !== $targetEntityTypeId)
		{
			$this->addError(
				new Error(
					'Source and target entity types are not equal',
					'SOURCE_AND_TARGET_ENTITY_TYPES_ARE_NOT_EQUAL_ERROR'
				)
			);

			return null;
		}

		$bindings = $this->getExistingBindings($activityId);
		if (is_null($bindings))
		{
			return null;
		}

		// A target bound as a client closed to the reader is not told as bound; the source of its type is then none
		// he is given either, and the move ends there.
		if (!$this->isBindingClosedToReader($bindings, $targetEntityTypeId, $targetEntityId))
		{
			$bindings = $this->addBinding($bindings, $targetEntityTypeId, $targetEntityId);
		}
		if (is_null($bindings))
		{
			$this->addError(
				new Error(
					Loc::getMessage('CRM_ACTIVITY_BINDING_ALREADY_BOUND_ERROR'),
					'ACTIVITY_IS_ALREADY_BOUND'
				)
			);

			return null;
		}

		$bindings = $this->isBindingClosedToReader($bindings, $sourceEntityTypeId, $sourceEntityId)
			? null
			: $this->removeBinding($bindings, $sourceEntityTypeId, $sourceEntityId)
		;
		if (is_null($bindings))
		{
			$this->addError(
				new Error(
					Loc::getMessage('CRM_ACTIVITY_BINDING_NOT_BOUND_ERROR'),
					'BINDING_NOT_FOUND'
				)
			);

			return null;
		}

		return $this->updateBindings(
			$activityId,
			$bindings,
			[
				'source' => new ItemIdentifier($sourceEntityTypeId, $sourceEntityId),
				'target' => new ItemIdentifier($targetEntityTypeId, $targetEntityId),
			]
		);
	}

	protected function doesActivityExist(int $activityId): bool
	{
		$activity = $this->activityEntity::GetList(
			[],
			[
				'ID' => $activityId,
				'CHECK_PERMISSIONS' => 'N'
			],
			false,
			false,
			[
				'ID'
			]
		)?->Fetch();
		if (!$activity)
		{
			$this->addError(
				new Error(
					Loc::getMessage('CRM_TYPE_ITEM_NOT_FOUND'),
					ErrorCode::NOT_FOUND
				)
			);
		}

		return (bool)$activity;
	}

	protected function canView(int $entityTpeId, int $entityId): bool
	{
		return $this->userPermissions->item()->canRead($entityTpeId, $entityId);
	}

	protected function canEdit(int $entityTpeId, int $entityId): bool
	{
		return $this->userPermissions->item()->canUpdate($entityTpeId, $entityId);
	}

	protected function doesEntityExist(int $entityTypeId, int $entityId): bool
	{
		$factory = Container::getInstance()->getFactory($entityTypeId);
		if ($factory === null)
		{
			return true;
		}

		$dataClass = $factory->getDataClass();

		return (bool)$dataClass::query()
			->setSelect(['ID'])
			->where('ID', $entityId)
			->setLimit(1)
			->fetch()
		;
	}

	protected function canAccessActivity(array $bindings): bool
	{
		foreach ($bindings as $binding)
		{
			if ($this->canView((int)$binding['OWNER_TYPE_ID'], (int)$binding['OWNER_ID']))
			{
				return true;
			}
		}

		return false;
	}

	protected function updateBindings(int $activityId, array $bindings, array $moveBindingsMap = []): ?bool
	{
		// The bindings an activity is cut by are not rewritten by the one they are closed to; he is told nothing.
		$requested = array_values($bindings);
		$input = $this->concealment()->withoutClosedInput(['BINDINGS' => $requested], $activityId);
		$accepted = is_array($input['BINDINGS'] ?? null) ? $input['BINDINGS'] : null;
		if ($accepted === null || self::keysOfBindings($accepted) !== self::keysOfBindings($requested))
		{
			$stored = self::keysOfBindings((array)$this->activityEntity::GetBindings($activityId));
			if ($accepted === null || self::keysOfBindings($accepted) === $stored)
			{
				return true;
			}

			$bindings = $accepted;
			$moveBindingsMap = self::moveCarriedOutBy($moveBindingsMap, self::keysOfBindings($accepted));
		}

		$result = $this->activityEntity::Update(
			$activityId,
			[
				'BINDINGS' => array_values($bindings),
			],
			true,
			false,
			[
				'SKIP_CALENDAR_EVENT' => true,
				'REGISTER_SONET_EVENT' => false,
				'MOVE_BINDINGS_MAP' => $moveBindingsMap,
			]
		);
		if (!$result)
		{
			$this->addError(new Error($this->activityEntity::GetLastErrorMessage()));

			return null;
		}

		return true;
	}

	protected function getExistingBindings(int $activityId): ?array
	{
		$bindings = $this->activityEntity::GetBindings($activityId);
		if ($this->activityEntity::GetErrorCount())
		{
			$this->addError(new Error($this->activityEntity::GetLastErrorMessage()));

			return null;
		}
		if (!is_array($bindings))
		{
			return null;
		}

		return $bindings;
	}

	/**
	 * Whether the record is bound to the activity as a client closed to the reader: such a binding is none for
	 * him, and no answer tells it from a record that is not bound.
	 */
	private function isBindingClosedToReader(array $bindings, int $entityTypeId, int $entityId): bool
	{
		$key = $entityTypeId . '|' . $entityId;
		if (!in_array($key, self::keysOfBindings($bindings), true))
		{
			return false;
		}

		return !in_array($key, self::keysOfBindings($this->concealment()->bindingsOfActivity($bindings)), true);
	}

	private function concealment(): FormActivityConcealment
	{
		return FormActivityConcealment::forHitReader((int)Container::getInstance()->getContext()->getUserId());
	}

	/**
	 * @return list<string> the records of the bindings, in one order
	 */
	private static function keysOfBindings(array $bindings): array
	{
		$keys = [];
		foreach ($bindings as $binding)
		{
			$keys[] = (int)($binding['OWNER_TYPE_ID'] ?? 0) . '|' . (int)($binding['OWNER_ID'] ?? 0);
		}
		sort($keys);

		return $keys;
	}

	/**
	 * The pair of a move when the bindings that are written carry it out - the target bound, the source not;
	 * otherwise the write is no move and is told as none.
	 *
	 * @param list<string> $keys the records of the bindings that are written
	 */
	private static function moveCarriedOutBy(array $moveBindingsMap, array $keys): array
	{
		$source = $moveBindingsMap['source'] ?? null;
		$target = $moveBindingsMap['target'] ?? null;
		if (!$source instanceof ItemIdentifier || !$target instanceof ItemIdentifier)
		{
			return [];
		}

		$isBound = static fn (ItemIdentifier $record): bool => in_array(
			$record->getEntityTypeId() . '|' . $record->getEntityId(),
			$keys,
			true,
		);

		return $isBound($target) && !$isBound($source) ? $moveBindingsMap : [];
	}

	private function addBinding(array $bindings, int $entityTypeId, int $entityId): ?array
	{
		foreach ($bindings as $binding)
		{
			if (
				(int)$binding['OWNER_TYPE_ID'] === $entityTypeId
				&& (int)$binding['OWNER_ID'] === $entityId
			)
			{
				return null;
			}
		}

		$bindings[] = [
			'OWNER_TYPE_ID' => $entityTypeId,
			'OWNER_ID' => $entityId,
		];

		return $bindings;
	}

	private function removeBinding(array $bindings, int $entityTypeId, int $entityId): ?array
	{
		$bindingFound = false;
		foreach ($bindings as $iterator => $binding)
		{
			if (
				(int)$binding['OWNER_TYPE_ID'] === $entityTypeId
				&& (int)$binding['OWNER_ID'] === $entityId
			)
			{
				unset($bindings[$iterator]);
				$bindingFound = true;

				break;
			}
		}
		if (!$bindingFound)
		{
			return null;
		}

		return $bindings;
	}
}
