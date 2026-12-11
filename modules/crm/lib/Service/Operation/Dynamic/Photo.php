<?php

namespace Bitrix\Crm\Service\Operation\Dynamic;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Field;
use Bitrix\Crm\Field\Collection;
use Bitrix\Crm\Integrity\DynamicPersonIndexSynchronizer;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\Operation;
use Bitrix\Crm\Service\Operation\Action;
use Bitrix\Crm\Service\PersonPhotoService;
use Bitrix\Crm\Service\PhotoUploadGrant;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class Photo
{
	private readonly Item $item;
	private bool $photoWriteInputSet = false;
	private array|int|null $photoWriteInput = null;
	private ?PhotoUploadGrant $photoUploadGrant = null;
	private ?string $photoRootOutcome = null;
	private ?Action\StorePhoto $storePhoto = null;
	private bool $photoRootLaunching = false;
	private bool $photoCategoryProcessed = false;
	private ?array $photoCopyContext = null;
	private ?array $photoRestoreContext = null;
	private bool $photoBinLaunching = false;

	public function __construct(
		private readonly Operation $operation,
		private readonly ?Collection $fieldsCollection,
		private readonly \Closure $launchCore,
		private readonly \Closure $prepareCopy,
		private readonly \Closure $prepareDeleteSnapshot,
		private readonly \Closure $afterCommit,
	)
	{
		$this->item = $operation->getItem();
	}

	public function launch(): Result
	{
		if (!$this->photoBinLaunching && $this->operation instanceof Operation\Delete
			&& \CCrmOwnerType::isPossibleDynamicTypeId($this->item->getEntityTypeId()))
		{
			return $this->launchPhotoDelete();
		}
		if ($this->hasManagedPhoto() && !$this->photoWriteInputSet && $this->item->isChanged('PHOTO'))
		{
			$this->photoWriteInputSet = true;
			$this->photoWriteInput = (int)$this->item->get('PHOTO');
		}
		if (!$this->requiresPhotoRoot())
		{
			return ($this->launchCore)();
		}

		$service = $this->personPhotoService();
		if (!$service->requireDiskAvailable($this->item->getEntityTypeId())->isSuccess())
		{
			$this->photoWriteInputSet = false;
			$this->photoWriteInput = null;
			$this->photoUploadGrant = null;
			$this->item->set('PHOTO', $this->item->isNew() ? 0 : (int)$this->item->remindActual('PHOTO'));

			return ($this->launchCore)();
		}
		$this->photoRootOutcome = 'ConfirmedRollback';
		if (!Operation\TransactionWrapper::canRunPhotoRoot())
		{
			return $this->photoError('PHOTO_STORAGE_FAILED');
		}
		$input = $this->requestedPhoto();
		if ($this->photoUploadGrant === null && is_int($input) && $input !== 0)
		{
			return $this->photoError('PHOTO_FILE_NOT_ALLOWED');
		}
		$preflight = $this->preparePhotoTarget();
		if (!$preflight->isSuccess())
		{
			return $preflight;
		}
		$stage = null;
		if ($this->photoUploadGrant !== null || is_array($input))
		{
			$prepared = $this->photoUploadGrant !== null
				? $this->preparePhotoGrant($service, $this->photoUploadGrant)
				: $this->preparePhotoUpload($service, $input);

			if (!$prepared->isSuccess())
			{
				return (new Result())->addErrors($prepared->getErrors());
			}
			$stage = $prepared->getData();
		}

		return $this->runPreparedPhotoRoot($service, $stage, function (): Result {
			return DynamicPersonIndexSynchronizer::withTypeReadLock(
				$this->item->getEntityTypeId(),
				function (?\Bitrix\Crm\Model\Dynamic\Type $type): Result {
					if (!$type || !$type->getIsInitialized()
						|| !$type->getIsPersonEnabled() || !SmartProcessPerson::isEnabled())
					{
						return $this->photoError('PHOTO_OWNER_CONFLICT');
					}
					$reload = $this->reloadPhotoForSave();
					if ($reload !== null && !$reload->isSuccess())
					{
						return $reload;
					}
					$this->photoRootLaunching = true;
					try
					{
						return ($this->launchCore)();
					}
					finally
					{
						$this->photoRootLaunching = false;
					}
				},
			);
		});
	}

	/** Source identity is intent; all access and current-owner proofs are resolved on the server. */
	public function launchWithPhotoCopyFrom(ItemIdentifier $source): Result
	{
		$this->photoRootOutcome = 'ConfirmedRollback';
		if ((!($this->operation instanceof Operation\Add) && !($this->operation instanceof Operation\Update))
			|| $this->operation instanceof Operation\Restore || !$this->hasManagedPhoto() || $this->photoCopyContext !== null
			|| ($this->operation instanceof Operation\Add && !$this->item->isNew())
			|| !Operation\TransactionWrapper::canRunPhotoRoot())
		{
			return $this->photoError('PHOTO_STORAGE_FAILED');
		}
		$target = $this->preparePhotoTarget();
		if (!$target->isSuccess())
		{
			return $target;
		}
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($source->getEntityTypeId()))
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$service = $this->personPhotoService();
		$admission = DynamicPersonIndexSynchronizer::withTypeReadLock(
			$source->getEntityTypeId(),
			function (?\Bitrix\Crm\Model\Dynamic\Type $type): Result {
				if (!$type || !$type->getIsInitialized())
				{
					return $this->photoError('PHOTO_OWNER_CONFLICT');
				}

				return new Result();
			},
		);
		if (!$admission->isSuccess())
		{
			return $admission;
		}
		$preflight = $service->preflightCopyForOperation($source, $this->item, $this->operation);
		if (!$preflight->isSuccess())
		{
			return $preflight;
		}
		$sourceOwner = $preflight->getData()['source'];
		$fingerprint = $this->copyFingerprint($sourceOwner, $preflight->getData()['proof']);
		$prepared = ($this->prepareCopy)($sourceOwner);
		if (!$prepared->isSuccess())
		{
			return (new Result())->addErrors($prepared->getErrors());
		}
		$stage = $prepared->getData();
		$this->photoCopyContext = [
			'source' => $source, 'fingerprint' => $fingerprint, 'consumed' => false,
		];
		if ($this->operation instanceof Operation\Add)
		{
			$this->item->set('PHOTO', 0);
		}

		return $this->runPreparedPhotoRoot($service, $stage, function () use ($source): Result {
			return $this->withPhotoCopyTypeLocks($source, function (): Result {
				if ($this->operation instanceof Operation\Update)
				{
					$verified = $this->lockAndVerifyPhotoCopy();
					if (!$verified->isSuccess())
					{
						return $verified;
					}
					$reload = $this->reloadPhotoForSave();
					if ($reload !== null && !$reload->isSuccess())
					{
						return $reload;
					}
				}
				$this->photoRootLaunching = true;
				try
				{
					return ($this->launchCore)();
				}
				finally
				{
					$this->photoRootLaunching = false;
				}
			});
		});
	}

	private function runPreparedPhotoRoot(
		PersonPhotoService $service,
		?array $stage,
		callable $launcher,
	): Result
	{
		$isCopy = $this->photoCopyContext !== null;
		$uploadGrant = $isCopy ? null : $this->photoUploadGrant;
		$this->storePhoto = new Action\StorePhoto($service, $stage, (int)$this->item->getCategoryId());
		$isBizProcEnabled = $this->operation->isBizProcEnabled();
		$isAutomationEnabled = $this->operation->isAutomationEnabled();
		$this->operation->disableBizProc()->disableAutomation();
		$uploader = Container::getInstance()->getFileUploader();
		$uploader->beginDeferredPersistentDeletions();
		$wrapper = new Operation\TransactionWrapper($this->operation);
		try
		{
			$result = $wrapper->runPhotoRoot($launcher);
			$this->photoRootOutcome = $result->getData()['outcome'];
		}
		finally
		{
			$this->storePhoto = null;
			$this->photoCopyContext = null;
			$this->photoCategoryProcessed = false;
			if ($stage !== null && isset($result))
			{
				if (in_array($this->photoRootOutcome, ['Committed', 'ConfirmedRollback'], true))
				{
					$result->addErrors($service->releasePreparation($stage)->getErrors());
				}
			}
			if ($wrapper->isCommitted())
			{
				$uploader->commitDeferredPersistentDeletions();
				$uploadGrant?->removeCommittedSource();
			}
			else
			{
				$uploader->rollbackDeferredPersistentDeletions();
				if ($this->photoRootOutcome === 'ConfirmedRollback')
				{
					$uploadGrant?->restore();
				}
			}
		}
		$data = $result->getData();
		unset($data['outcome'], $data['prepared']);
		$result->setData($data);
		if ($this->photoRootOutcome === 'Committed')
		{
			$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
			if (!$isCopy && $factory?->isRecurringSupported() && $this->item->getIsRecurring())
			{
				return $result;
			}
			($this->afterCommit)($isBizProcEnabled, $isAutomationEnabled);
		}

		return $result;
	}

	/** Only preparation is extensible; authorization and photo finalization stay private. */
	public function preparePhotoCopy(Item $sourceOwner): Result
	{
		return $this->personPhotoService()->prepareCopy([
			'typeId' => $this->item->getEntityTypeId(), 'categoryId' => (int)$this->item->getCategoryId(),
		], $sourceOwner, $this->operation->getContext()->getUserId());
	}

	private function copyFingerprint(Item $owner, array $photo): array
	{
		return [
			$owner->getEntityTypeId(), $owner->getId(), (int)$owner->getCategoryId(),
			(int)$owner->get('PHOTO'), $photo['diskFileId'], $photo['attachedObjectId'],
			$photo['bFileId'], $photo['storageId'],
		];
	}

	private function withPhotoCopyTypeLocks(ItemIdentifier $source, callable $callback): Result
	{
		$types = array_unique([$source->getEntityTypeId(), $this->item->getEntityTypeId()]);
		sort($types, SORT_NUMERIC);
		$lock = function (int $offset) use (&$lock, $types, $callback): Result {
			if (!isset($types[$offset]))
			{
				return $callback();
			}

			return DynamicPersonIndexSynchronizer::withTypeReadLock($types[$offset],
				function (?\Bitrix\Crm\Model\Dynamic\Type $type) use (&$lock, $offset): Result {
					if (!$type || !$type->getIsInitialized()
						|| !$type->getIsPersonEnabled() || !SmartProcessPerson::isEnabled())
					{
						return $this->photoError('PHOTO_OWNER_CONFLICT');
					}

					return $lock($offset + 1);
				},
			);
		};

		return $lock(0);
	}

	private function lockAndVerifyPhotoCopy(): Result
	{
		$context = $this->photoCopyContext;
		if ($context === null || $context['consumed'])
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$service = $this->personPhotoService();
		$locked = $service->lockPhotoOwners([$context['source'], ItemIdentifier::createByItem($this->item)]);
		if (!$locked->isSuccess())
		{
			return $locked;
		}
		$target = $locked->getData()[$this->item->getEntityTypeId() . ':' . $this->item->getId()] ?? null;
		if (!$target || ($this->operation instanceof Operation\Add && ($target['PHOTO'] !== 0
			|| $target['CATEGORY_ID'] !== (int)$this->item->getCategoryId())))
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$preflight = $service->preflightCopyForOperation($context['source'], $this->item, $this->operation, false);
		if (!$preflight->isSuccess())
		{
			return $preflight;
		}
		if ($this->operation->isCheckAccessEnabled())
		{
			$access = $this->operation->checkAccess();
			if (!$access->isSuccess())
			{
				return $access;
			}
		}
		$source = $preflight->getData()['source'];
		if ($this->copyFingerprint($source, $preflight->getData()['proof']) !== $context['fingerprint'])
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}

		return new Result();
	}

	/** Runs within the actual Add save, before fields, actions or callbacks can observe an incomplete owner. */
	public function finalizePhotoAdd(Result $saved): Result
	{
		if (!$saved->isSuccess())
		{
			return $saved;
		}
		if ($this->photoRestoreContext !== null)
		{
			return $this->finalizePhotoRestore($saved);
		}
		if ($this->photoCopyContext === null)
		{
			return $saved;
		}
		if ($this->photoCopyContext['consumed'])
		{
			return $this->photoRootLaunching && Operation\TransactionWrapper::isPhotoRootActive()
				&& $this->isPhotoFinalizationTarget($this->photoCopyContext)
				? $saved : $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$verified = $this->lockAndVerifyPhotoCopy();
		if (!$verified->isSuccess() || $this->item->getId() <= 0 || (int)$this->item->get('PHOTO') !== 0)
		{
			return $verified->isSuccess() ? $this->photoError('PHOTO_OWNER_CONFLICT') : $verified;
		}
		$context = &$this->photoCopyContext;
		if ($context['consumed'])
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$context['consumed'] = true;
		$applied = $this->storePhoto->apply($this->item);
		if (!$applied->isSuccess())
		{
			return $applied;
		}
		$photoSave = $this->item->save(false);
		if (!$photoSave->isSuccess())
		{
			return $photoSave;
		}
		$bound = $this->storePhoto->process($this->item);
		if ($bound->isSuccess())
		{
			$context['target'] = $this->photoFinalizationTarget();
			$this->storePhoto = null;
		}

		return $bound->isSuccess() ? $saved : $bound;
	}

	private function photoFinalizationTarget(): array
	{
		return [
			'item' => $this->item, 'typeId' => $this->item->getEntityTypeId(), 'itemId' => $this->item->getId(),
			'categoryId' => (int)$this->item->getCategoryId(), 'attachedObjectId' => (int)$this->item->get('PHOTO'),
		];
	}

	private function isPhotoFinalizationTarget(array $context): bool
	{
		return isset($context['target']) && $context['target'] === $this->photoFinalizationTarget();
	}

	private function launchPhotoDelete(): Result
	{
		$service = $this->personPhotoService();
		$atomic = false;

		return PersonPhotoService::withMetadataScope(
			$this->item->getEntityTypeId(),
			function () use ($service, &$atomic): Result {
				$snapshot = ($this->prepareDeleteSnapshot)($service);
				if (!$snapshot->isSuccess())
				{
					return $snapshot;
				}
				$data = $snapshot->getData();
				$atomic = $data['attachedObjectId'] > 0;
				$this->photoBinLaunching = true;
				try
				{
					return ($this->launchCore)();
				}
				finally
				{
					$this->photoBinLaunching = false;
				}
			},
			static function () use (&$atomic): bool { return $atomic; },
		);
	}

	/** A bin ID is resolved against persisted CRM metadata; ordinary Restore input has no raw PHOTO. */
	public function launchWithPhotoRestoreFromBin(int $binId): Result
	{
		if (!$this->operation instanceof Operation\Restore || !$this->item->isNew() || $binId <= 0
			|| $this->photoRestoreContext !== null)
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}

		return PersonPhotoService::withMetadataScope($this->item->getEntityTypeId(), function () use ($binId): Result {
			$bin = \Bitrix\Crm\Recycling\DynamicController::loadPhotoBin(
				$this->item->getEntityTypeId(), $binId, true, false, true,
			);
			if (!$bin->isSuccess() || !is_array($bin->getData()['snapshot']))
			{
				return $this->photoError('PHOTO_OWNER_CONFLICT');
			}
			$receipt = $this->personPhotoService()->findPhotoRestoreReceipt($this->item->getEntityTypeId(), $binId);
			if (!$receipt->isSuccess() || $receipt->getData()['itemId'] !== 0)
			{
				return $this->photoError('PHOTO_OWNER_CONFLICT');
			}
			$this->photoRestoreContext = [
				'binId' => $binId, 'snapshot' => $bin->getData()['snapshot'], 'consumed' => false,
			];
			$this->item->set('PHOTO', 0);
			try
			{
				return ($this->launchCore)();
			}
			finally
			{
				$this->photoRestoreContext = null;
			}
		});
	}

	private function finalizePhotoRestore(Result $saved): Result
	{
		$context = $this->photoRestoreContext;
		if (!$this->operation instanceof Operation\Restore || $this->item->getId() <= 0)
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		if ($context['consumed'])
		{
			return $this->isPhotoFinalizationTarget($context) ? $saved : $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		if ((int)$this->item->get('PHOTO') !== 0)
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$bin = \Bitrix\Crm\Recycling\DynamicController::loadPhotoBin(
			$this->item->getEntityTypeId(), $context['binId'], true, false, true,
		);
		if (!$bin->isSuccess() || $bin->getData()['snapshot'] !== $context['snapshot'])
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$service = $this->personPhotoService();
		$locked = $service->lockPhotoOwners([
			new ItemIdentifier($this->item->getEntityTypeId(), $context['snapshot']['itemId']),
			ItemIdentifier::createByItem($this->item),
		], false);
		$rows = $locked->getData();
		$old = $rows[$this->item->getEntityTypeId() . ':' . $context['snapshot']['itemId']] ?? null;
		$target = $rows[$this->item->getEntityTypeId() . ':' . $this->item->getId()] ?? null;
		if (!$locked->isSuccess() || !$target || $target['PHOTO'] !== 0
			|| ($old && $old['PHOTO'] === $context['snapshot']['attachedObjectId']))
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$this->photoRestoreContext['consumed'] = true;
		$metadata = $service->restorePhotoMetadata($context['binId'], $this->item);
		if ($metadata->isSuccess())
		{
			$this->item->unset('PHOTO');
			$this->item->fill();
			$this->photoRestoreContext['target'] = $this->photoFinalizationTarget();
		}

		return $metadata->isSuccess() ? $saved : $metadata;
	}

	/** Separate wire intent. Omission leaves PHOTO untouched; this setter never creates a file. */
	public function setPhotoWriteInput(array|int|null $input): self
	{
		$this->photoUploadGrant = null;
		$this->photoWriteInputSet = true;
		$this->photoWriteInput = $input;

		return $this;
	}

	public function setPhotoUploadGrant(PhotoUploadGrant $grant): self
	{
		$this->photoUploadGrant = $grant;
		$this->photoWriteInputSet = false;
		$this->photoWriteInput = null;

		return $this;
	}

	/** Used by the wrapper before it opens a legacy transaction. */
	public function requiresPhotoRoot(): bool
	{
		if (!$this->hasManagedPhoto()
			|| !($this->operation instanceof Operation\Add || $this->operation instanceof Operation\Update))
		{
			return false;
		}
		if ($this->photoUploadGrant !== null)
		{
			return true;
		}
		$input = $this->requestedPhoto();
		$actual = $this->item->isNew() ? 0 : (int)$this->item->remindActual('PHOTO');

		return is_array($input) || (int)$input !== $actual;
	}

	public function getPhotoRootOutcome(): ?string
	{
		return $this->photoRootOutcome;
	}

	public function hasManagedPhoto(): bool
	{
		$field = $this->fieldsCollection?->getField('PHOTO');

		return $field instanceof Field\Photo && $field->isDiskManaged();
	}

	private function requestedPhoto(): array|int|null
	{
		return $this->photoWriteInputSet ? $this->photoWriteInput : $this->item->get('PHOTO');
	}

	/** The Update implementation first reloads the locked database value. */
	public function reloadPhotoForSave(): ?Result
	{
		if (!$this->operation instanceof Operation\Update)
		{
			return $this->checkRequestedPhoto();
		}
		if (!$this->hasManagedPhoto())
		{
			return null;
		}
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory)
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		$connection = \Bitrix\Main\Application::getConnection();
		$pool = \Bitrix\Main\Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$dataClass = $factory->getDataClass();
			$query = $dataClass::query()->setSelect(['ID', 'PHOTO', 'CATEGORY_ID'])->where('ID', $this->item->getId());
			$rows = $connection->query($query->getQuery(true) . ' FOR UPDATE');
			$rows->setReplacedAliases($query->getReplacedAliases());
			$row = $rows->fetch();
			if (!$row)
			{
				return $this->photoError('PHOTO_OWNER_CONFLICT');
			}
			$this->item->setActualFieldValue('PHOTO', (int)$row['PHOTO']);
			if (!$this->item->isChanged(Item::FIELD_NAME_CATEGORY_ID))
			{
				$this->item->setActualFieldValue(Item::FIELD_NAME_CATEGORY_ID, (int)$row['CATEGORY_ID']);
			}

			return $this->checkRequestedPhoto();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function checkRequestedPhoto(): ?Result
	{
		if ($this->storePhoto === null && $this->photoWriteInputSet
			&& (is_array($this->photoWriteInput) || (int)$this->photoWriteInput !== (int)$this->item->get('PHOTO')))
		{
			return $this->photoError('PHOTO_FILE_NOT_ALLOWED');
		}

		return null;
	}

	private function preparePhotoTarget(): Result
	{
		if (!\CCrmOwnerType::isPossibleDynamicTypeId($this->item->getEntityTypeId()))
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}

		return DynamicPersonIndexSynchronizer::withTypeReadLock(
			$this->item->getEntityTypeId(),
			function (?\Bitrix\Crm\Model\Dynamic\Type $type): Result {
				if (!$type || !$type->getIsInitialized())
				{
					return $this->photoError('PHOTO_OWNER_CONFLICT');
				}

				return $this->preparePhotoTargetCore();
			},
		);
	}

	private function preparePhotoTargetCore(): Result
	{
		$factory = Container::getInstance()->getFactory($this->item->getEntityTypeId());
		if (!$factory instanceof Factory\Dynamic || !$factory->isPersonEnabled())
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}
		if (!$this->item->isNew())
		{
			$this->item->fill();
		}
		if ($this->operation->isCheckAccessEnabled())
		{
			$access = $this->operation->checkAccess();
			if (!$access->isSuccess())
			{
				return $access;
			}
		}
		$category = $this->fieldsCollection->getField(Item::FIELD_NAME_CATEGORY_ID);
		if ($category !== null)
		{
			$result = $category->process($this->item, $this->operation->getContext());
			if (!$result->isSuccess())
			{
				return $result;
			}
			$this->photoCategoryProcessed = true;
		}
		if (!$factory->isCategoryAvailable((int)$this->item->getCategoryId()))
		{
			return $this->photoError('PHOTO_OWNER_CONFLICT');
		}

		return $this->operation->isCheckAccessEnabled() ? $this->operation->checkAccess() : new Result();
	}

	private function personPhotoService(): PersonPhotoService
	{
		$locator = \Bitrix\Main\DI\ServiceLocator::getInstance();

		return $locator->has(PersonPhotoService::class) ? $locator->get(PersonPhotoService::class)
			: new PersonPhotoService();
	}

	private function preparePhotoGrant(PersonPhotoService $service, PhotoUploadGrant $grant): Result
	{
		if (!Operation\TransactionWrapper::canRunPhotoRoot())
		{
			return $this->photoError('PHOTO_STORAGE_FAILED');
		}
		$verification = $grant->verifyFor($this->item, $this->operation->getContext()->getUserId());
		if (!$verification->isSuccess())
		{
			return $verification;
		}
		$fileId = $verification->getData()['fileId'];
		$uploader = Container::getInstance()->getFileUploader();
		$uploader->markFileAsTemporary($fileId);
		$field = $this->fieldsCollection->getField('PHOTO');
		$uploader->registerFileId($field, $fileId);
		try
		{
			$grant->consume();
			$prepared = $service->prepare([
				'typeId' => $this->item->getEntityTypeId(), 'categoryId' => (int)$this->item->getCategoryId(),
			], $fileId);
			if (!$prepared->isSuccess())
			{
				$grant->restore();
			}

			return $prepared;
		}
		catch (\Throwable)
		{
			$grant->restore();

			return $this->photoError('PHOTO_STORAGE_FAILED');
		}
		finally
		{
			$uploader->unregisterSystemFileId($field, $fileId);
			// This clears only CRM shutdown ownership, not native temporary-file persistence.
			$uploader->markFileAsPersistent($fileId);
		}
	}

	private function preparePhotoUpload(PersonPhotoService $service, array $input): Result
	{
		if (array_keys($input) !== [0, 1] || !is_string($input[0]) || !is_string($input[1])
			|| $input[0] === '' || $input[1] === '')
		{
			return $this->photoError('PHOTO_FILE_NOT_ALLOWED');
		}
		$bytes = base64_decode($input[1], true);
		if ($bytes === false || $bytes === '')
		{
			return $this->photoError('PHOTO_FILE_NOT_ALLOWED');
		}
		$temporaryId = null;
		$uploader = Container::getInstance()->getFileUploader();
		try
		{
			$path = \CTempFile::GetFileName(basename($input[0]));
			\Bitrix\Main\IO\File::putFileContents($path, $bytes);
			$file = \CFile::MakeFileArray($path);
			if (!is_array($file))
			{
				return $this->photoError('PHOTO_FILE_NOT_ALLOWED');
			}
			$file['name'] = $input[0];
			$field = $this->fieldsCollection->getField('PHOTO');
			$check = $uploader->checkFile($field, $file);
			if (!$check->isSuccess())
			{
				return $check;
			}
			$temporaryId = $uploader->saveFileTemporary($field, $file);
			if (!$temporaryId)
			{
				return $this->photoError('PHOTO_STORAGE_FAILED');
			}

			return $service->prepare([
				'typeId' => $this->item->getEntityTypeId(),
				'categoryId' => (int)$this->item->getCategoryId(),
			], $temporaryId);
		}
		catch (\Throwable)
		{
			return $this->photoError('PHOTO_STORAGE_FAILED');
		}
		finally
		{
			if ($temporaryId !== null)
			{
				// This new source is independent of Disk and must not enter a caller's deferred deletion frame.
				\CFile::Delete($temporaryId);
				$uploader->markFileAsPersistent($temporaryId);
			}
		}
	}

	public function photoError(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}

	public function prepareItemSave(): ?Result
	{
		return $this->hasManagedPhoto() && !$this->photoRootLaunching ? $this->reloadPhotoForSave() : null;
	}

	public function completeItemSave(): Result
	{
		return $this->storePhoto !== null ? $this->storePhoto->process($this->item) : new Result();
	}

	public function applyBeforeSave(): Result
	{
		return $this->storePhoto !== null
			&& !($this->photoCopyContext !== null && $this->operation instanceof Operation\Add)
			? $this->storePhoto->apply($this->item) : new Result();
	}

	public function hasPendingChanges(): bool
	{
		return $this->storePhoto !== null;
	}

	public function isCategoryProcessed(): bool
	{
		return $this->photoCategoryProcessed;
	}

	public function checkMutationTransaction(): ?Result
	{
		if ($this->photoRootLaunching || ($this->photoBinLaunching && $this->operation instanceof Operation\Delete))
		{
			return null;
		}
		$field = $this->fieldsCollection?->getField('PHOTO');
		if (!$field instanceof Field\Photo || !$field->isDiskManaged() || !$this->item->isChanged('PHOTO'))
		{
			return null;
		}
		$value = $this->item->get('PHOTO');
		$actualId = $this->item->isNew() ? 0 : (int)$this->item->remindActual('PHOTO');
		if (($value === null || is_scalar($value)) && (int)$value === $actualId)
		{
			return null;
		}
		// Root ownership alone never authorizes a nested operation to bind a new PHOTO.
		if (Operation\TransactionWrapper::canRunPhotoRoot())
		{
			return null;
		}

		return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
	}
}
