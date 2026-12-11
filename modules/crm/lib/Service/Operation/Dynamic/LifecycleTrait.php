<?php

namespace Bitrix\Crm\Service\Operation\Dynamic;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Field;
use Bitrix\Crm\Integrity\DynamicPersonIndexSynchronizer;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Service\PhotoUploadGrant;
use Bitrix\Main\Result;

trait LifecycleTrait
{
	private ?Photo $photo = null;
	private bool $personIndexSaveInProgress = false;

	private function photo(): Photo
	{
		return $this->photo ??= new Photo(
			$this,
			$this->fieldsCollection,
			$this->launchCore(...),
			$this->preparePhotoCopy(...),
			$this->preparePhotoDeleteSnapshot(...),
			function (bool $bizProc, bool $automation): void {
				if ($bizProc)
				{
					$this->runBizProc();
				}
				if ($automation)
				{
					$this->runAutomation();
				}
			},
		);
	}

	public function launch(): Result
	{
		return $this->photo()->launch();
	}

	public function setPhotoWriteInput(array|int|null $input): self
	{
		$this->photo()->setPhotoWriteInput($input);

		return $this;
	}

	public function setPhotoUploadGrant(PhotoUploadGrant $grant): self
	{
		$this->photo()->setPhotoUploadGrant($grant);

		return $this;
	}

	public function requiresPhotoRoot(): bool
	{
		return $this->photo()->requiresPhotoRoot();
	}

	public function getPhotoRootOutcome(): ?string
	{
		return $this->photo()->getPhotoRootOutcome();
	}

	public function launchWithPhotoCopyFrom(ItemIdentifier $source): Result
	{
		return $this->photo()->launchWithPhotoCopyFrom($source);
	}

	public function launchWithPhotoRestoreFromBin(int $binId): Result
	{
		return $this->photo()->launchWithPhotoRestoreFromBin($binId);
	}

	protected function preparePhotoCopy(Item $sourceOwner): Result
	{
		return $this->photo()->preparePhotoCopy($sourceOwner);
	}

	protected function preparePhotoDeleteSnapshot(PersonPhotoService $service): Result
	{
		return new Result();
	}

	protected function runSave(callable $save): Result
	{
		return DynamicPersonIndexSynchronizer::withTypeReadLock(
			$this->item->getEntityTypeId(),
			function (?\Bitrix\Crm\Model\Dynamic\Type $type) use ($save): Result {
				if (!$type || !$type->getIsInitialized())
				{
					return $this->photo()->photoError('PHOTO_OWNER_CONFLICT');
				}
				$this->personIndexSaveInProgress = SmartProcessPerson::isEnabled()
					|| $this instanceof Operation\Delete || $this instanceof Operation\Restore;
				try
				{
					return $this->photo()->checkMutationTransaction() ?? $save();
				}
				finally
				{
					$this->personIndexSaveInProgress = false;
				}
			},
		);
	}

	protected function prepareItemSave(): ?Result
	{
		return $this->photo()->prepareItemSave();
	}

	protected function beforeItemSave(): Result
	{
		return $this->photo()->applyBeforeSave();
	}

	protected function afterItemSave(): Result
	{
		return $this->photo()->completeItemSave();
	}

	protected function hasPendingChanges(): bool
	{
		return $this->photo()->hasPendingChanges();
	}

	protected function save(): Result
	{
		return Field\Photo::withManagedSave($this->item, function (): Result {
			$result = parent::save();

			return $this instanceof Operation\Add ? $this->photo()->finalizePhotoAdd($result) : $result;
		});
	}

	protected function shouldRegisterDuplicateCriteriaBeforeEffects(): bool
	{
		return true;
	}

	protected function shouldUseDeferredDuplicateRegistration(): bool
	{
		return !$this->personIndexSaveInProgress;
	}

	protected function synchronizeAfterSave(): Result
	{
		if (!$this->personIndexSaveInProgress)
		{
			return new Result();
		}
		$item = $this instanceof Operation\Delete ? $this->itemBeforeSave : $this->item;

		return $this instanceof Operation\Delete
			? DynamicPersonIndexSynchronizer::removeItem($item->getEntityTypeId(), $item->getId())
			: DynamicPersonIndexSynchronizer::synchronizeItem($item->getEntityTypeId(), $item->getId());
	}

	public function processFieldsBeforeSave(): Result
	{
		$personFields = new Operation\Action\PreparePersonFields($this->fieldsCollection);
		$personFields->prepare($this->item, $this instanceof Operation\Restore);
		$result = parent::processFieldsBeforeSave();
		if ($result->isSuccess() && !$this instanceof Operation\Restore)
		{
			$personFields->process($this->item);
		}

		return $result;
	}

	protected function shouldProcessField(Field $field, bool $afterSave): bool
	{
		if (!parent::shouldProcessField($field, $afterSave))
		{
			return false;
		}
		if ($this instanceof Operation\Restore)
		{
			return $afterSave
				? $field->getName() !== Item::FIELD_NAME_TITLE
				: !in_array($field->getName(), Operation\Action\PreparePersonFields::getFieldNames(), true);
		}

		return $afterSave || !$this->photo()->isCategoryProcessed()
			|| $field->getName() !== Item::FIELD_NAME_CATEGORY_ID;
	}
}
