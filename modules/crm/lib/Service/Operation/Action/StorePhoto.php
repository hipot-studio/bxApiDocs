<?php

namespace Bitrix\Crm\Service\Operation\Action;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/** Applies only the exact server preparation owned by the launching operation. */
final class StorePhoto extends Action
{
	private ?array $previousSnapshot = null;
	private bool $applied = false;

	public function __construct(
		private readonly PersonPhotoService $service,
		private readonly ?array $stage,
		private readonly int $categoryId,
	)
	{
		parent::__construct();
	}

	/** Called after ordinary field validation, with the current owner locked. */
	public function apply(Item $item): Result
	{
		if ($this->applied || (int)$item->getCategoryId() !== $this->categoryId)
		{
			return $this->conflict();
		}
		$previousAttachmentId = $item->isNew() ? 0 : (int)$item->get('PHOTO');
		if ($previousAttachmentId > 0)
		{
			$proof = $this->service->managedFieldPhoto($item, $previousAttachmentId);
			if (!$proof->isSuccess())
			{
				return $proof;
			}
			$data = $proof->getData();
			$this->previousSnapshot = [
				'version' => 3, 'typeId' => $data['owner']['typeId'], 'itemId' => $data['owner']['itemId'],
				'categoryId' => $data['owner']['categoryId'], 'bFileId' => $data['bFileId'],
				'diskFileId' => $data['diskFileId'], 'attachedObjectId' => $data['attachedObjectId'],
				'storageId' => $data['storageId'], 'reason' => $this->stage === null ? 'clear' : 'replace',
			];
		}
		$item->set('PHOTO', 0);
		$this->applied = true;

		return new Result();
	}

	/** Called only after the actual item save, inside the same owned root. */
	public function process(Item $item): Result
	{
		if (!$this->applied || (int)$item->get('PHOTO') !== 0)
		{
			return $this->conflict();
		}
		if ($this->stage !== null)
		{
			$result = $this->service->bind($this->stage, $item);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		if ($this->previousSnapshot !== null)
		{
			$detached = $this->service->detachDeletedPhoto($this->previousSnapshot);
			return $detached->isSuccess()
				? $this->service->enqueueCleanupSnapshot($this->previousSnapshot) : $detached;
		}

		return new Result();
	}

	private function conflict(): Result
	{
		return (new Result())->addError(new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
	}
}
