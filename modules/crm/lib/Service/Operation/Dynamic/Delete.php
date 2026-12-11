<?php

namespace Bitrix\Crm\Service\Operation\Dynamic;

use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

class Delete extends Operation\Delete implements PhotoOperationInterface
{
	use LifecycleTrait;

	private ?array $photoDeleteSnapshot = null;
	private ?PersonPhotoService $photoDeleteService = null;
	private ?array $photoDeletePreviousBins = null;

	protected function preparePhotoDeleteSnapshot(PersonPhotoService $service): Result
	{
		$this->photoDeleteSnapshot = null;
		$this->photoDeletePreviousBins = null;
		$snapshot = $service->captureMetadataSnapshot(
			$this->item->getEntityTypeId(), $this->item->getId(), $this->hasPhotoBinAction(),
		);
		if (!$snapshot->isSuccess())
		{
			return $snapshot;
		}
		$data = $snapshot->getData();
		$this->photoDeleteSnapshot = $data;
		$this->photoDeleteService = $service;
		if ($this->item->hasField('PHOTO'))
		{
			$this->item->set('PHOTO', $data['attachedObjectId']);
		}
		$this->item->setCategoryId($data['categoryId']);
		if ($data['attachedObjectId'] > 0 && $this->hasPhotoBinAction())
		{
			if (!Loader::includeModule('recyclebin'))
			{
				return $this->photoError('PHOTO_STORAGE_FAILED');
			}
			$this->photoDeletePreviousBins = $this->findPhotoDeleteBins();
		}

		return $snapshot;
	}

	private function findPhotoDeleteBins(): array
	{
		return \Bitrix\Recyclebin\Recyclebin::findIds(
			'crm', \Bitrix\Crm\Integration\Recyclebin\Dynamic::getEntityName($this->item->getEntityTypeId()),
			[$this->item->getId()],
		);
	}

	private function enqueuePhotoDeleteSnapshot(): Result
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->item->getEntityTypeId()))
		{
			return new Result();
		}
		$snapshot = $this->photoDeleteSnapshot;
		if ($snapshot === null || $this->photoDeleteService === null
			|| $snapshot['typeId'] !== $this->item->getEntityTypeId() || $snapshot['itemId'] !== $this->item->getId())
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		if ($snapshot['attachedObjectId'] === 0)
		{
			return new Result();
		}
		$snapshot['binId'] = 0;
		$snapshot['reason'] = 'item_delete';
		if ($this->photoDeletePreviousBins !== null)
		{
			$created = array_diff_key($this->findPhotoDeleteBins(), $this->photoDeletePreviousBins);
			if (count($created) !== 1)
			{
				return $this->photoError('PHOTO_OWNER_CONFLICT');
			}
			$binId = (int)array_key_first($created);
			$bin = \Bitrix\Crm\Recycling\DynamicController::loadPhotoBin(
				$snapshot['typeId'], $binId, false, false, true,
			);
			if (!$bin->isSuccess() || $bin->getData()['snapshot'] !== $this->photoDeleteSnapshot)
			{
				return $this->photoError('PHOTO_OWNER_CONFLICT');
			}
			$snapshot['binId'] = $binId;
		}

		return $this->photoDeleteService->enqueueCleanupSnapshot($snapshot);
	}

	protected function hasPhotoBinAction(): bool
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->item->getEntityTypeId())
			|| !$this->isBeforeSaveActionsEnabled())
		{
			return false;
		}
		foreach ($this->actions[self::ACTION_BEFORE_SAVE] as $action)
		{
			if ($action instanceof Action\MoveToBin)
			{
				return true;
			}
		}

		return false;
	}

	protected function beforeDelete(): Result
	{
		return $this->enqueuePhotoDeleteSnapshot();
	}

	protected function afterDelete(): Result
	{
		return $this->photoDeleteSnapshot !== null && $this->photoDeleteService !== null
			? $this->photoDeleteService->detachDeletedPhoto($this->photoDeleteSnapshot) : new Result();
	}

	private function photoError(string $code): Result
	{
		return $this->photo()->photoError($code);
	}
}
