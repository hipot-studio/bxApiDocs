<?php

namespace Bitrix\Crm\Service;

use Bitrix\Crm\Feature\SmartProcessPerson;
use Bitrix\Crm\Field;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Recycling\DynamicController;
use Bitrix\Crm\Integration\Disk\HiddenStorage;
use Bitrix\Crm\Integration\Disk\PersonPhotoConnector;
use Bitrix\Crm\Integration\Disk\ProxyType;
use Bitrix\Crm\Item;
use Bitrix\Crm\MultiValueStoreService;
use Bitrix\Crm\Service\Operation\TransactionWrapper;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;
use Bitrix\Main\Web\MimeType;

final class PersonPhotoService
{
	public const CLEANUP_KEY = 'crm.person.photo.cleanup';
	public const RESTORE_RECEIPT_KEY = 'crm.person.photo.receipt';
	public const FILE_RECEIPT_KEY = self::RESTORE_RECEIPT_KEY . '.file';
	private const READ_BATCH_SIZE = 300;

	/** @var array<string, array{stage:array,connection:?Connection,published:bool}> */
	private static array $preparations = [];
	private static bool $shutdownRegistered = false;
	private static ?\WeakMap $uncertainMetadataScopes = null;
	private const CLEANUP_REFERENCE_LIMIT = 1000;
	private const CLEANUP_CURSOR_KEY = self::CLEANUP_KEY . '.cursor';

	private readonly FileUploader $fileUploader;

	public function __construct(private ?HiddenStorage $storage = null)
	{
		$this->fileUploader = Container::getInstance()->getFileUploader();
	}

	/** Checks Disk availability independently of the UI flag, without changing persisted metadata. */
	public function requireDiskAvailable(int $entityTypeId): Result
	{
		return \CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId) && Loader::includeModule('disk')
			? new Result() : $this->error('DISK_UNAVAILABLE');
	}

	/**
	 * Prepares an ownerless resource before the root; the caller authorizes the server-resolved context.
	 * The preparation lease must remain held until the root outcome is known.
	 *
	 * @param array{typeId:int,categoryId:int} $context
	 * @return Result Success data: array{stageId:string,bFileId:int,diskFileId:int,resourceData:array}
	 */
	public function prepare(array $context, int $verifiedTemporaryBFileId): Result
	{
		$availability = $this->checkPreparationContext($context);
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		$field = $this->photoField();
		if (
			$verifiedTemporaryBFileId <= 0
			|| !$this->fileUploader->isTemporaryFile($verifiedTemporaryBFileId)
			|| !$this->fileUploader->isFileRegistered($field, $verifiedTemporaryBFileId)
			|| !$this->fileUploader->checkFileById($field, $verifiedTemporaryBFileId)->isSuccess()
		)
		{
			return $this->error('PHOTO_FILE_NOT_ALLOWED');
		}

		return $this->prepareFile($context, function () use ($verifiedTemporaryBFileId): ?File {
			$this->storage ??= new HiddenStorage();

			return $this->storage->addPersonPhoto($verifiedTemporaryBFileId);
		});
	}

	/**
	 * Prepares an independent Disk copy; the operation authorizes source and destination before calling.
	 *
	 * @param array{typeId:int,categoryId:int} $context
	 * @param Item $sourceOwner
	 * @param int $userId
	 * @return Result Success data has the same exact stage shape as prepare().
	 */
	public function prepareCopy(array $context, Item $sourceOwner, int $userId): Result
	{
		$availability = $this->checkPreparationContext($context);
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		try
		{
			$proof = $this->managedFieldPhoto($sourceOwner, (int)$sourceOwner->get('PHOTO'));
			if (!$proof->isSuccess())
			{
				return $proof;
			}
			$data = $proof->getData();
			$file = File::loadById($data['diskFileId']);
			if ($file === null || (int)$file->getFileId() !== $data['bFileId']
				|| (int)$file->getStorageId() !== $data['storageId'] || !HiddenStorage::isPersonPhotoFile($file))
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$folder = $file->getParent();

			return $this->prepareFile($context, static fn(): ?File => $file->copyTo($folder, $userId, true));
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
	}

	private function checkPreparationContext(array $context): Result
	{
		if (!TransactionWrapper::canRunPhotoRoot())
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
		if (!isset($context['typeId'], $context['categoryId'])
			|| !is_int($context['typeId']) || !is_int($context['categoryId'])
			|| !\CCrmOwnerType::isPossibleDynamicTypeId($context['typeId']) || $context['categoryId'] < 0)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}

		return $this->requireDiskAvailable($context['typeId']);
	}

	/** @param callable(): ?File $createFile Only a returned resource can become our stage. */
	private function prepareFile(array $context, callable $createFile): Result
	{
		$stageId = bin2hex(random_bytes(16));
		$lease = null;
		$stage = null;
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$lease = self::acquirePreparationLease($stageId);
			$file = $createFile();
			if (!$file instanceof File)
			{
				self::releaseLease($lease, $stageId);

				return $this->error('PHOTO_STORAGE_FAILED');
			}
			$stage = [
				'stageId' => $stageId,
				'bFileId' => (int)$file->getFileId(),
				'diskFileId' => (int)$file->getId(),
				'resourceData' => [
					'typeId' => $context['typeId'],
					'categoryId' => $context['categoryId'],
					'storageId' => (int)$file->getStorageId(),
					'createdBy' => (int)$file->getCreatedBy(),
				],
			];
			self::$preparations[$stageId] = ['stage' => $stage, 'connection' => $lease, 'published' => false];
			self::registerPreparationShutdown();
			$key = $this->cleanupIntentKey($stage);
			$value = $this->cleanupIntentValue($stage);
			$this->writeCleanupValue(Application::getConnection(), $key, $value);
			if (
				!TransactionWrapper::canRunPhotoRoot()
				|| !$this->matchesStageFile($file, $stage)
			)
			{
				throw new \RuntimeException('PHOTO_STORAGE_FAILED');
			}

			self::$preparations[$stageId]['published'] = true;

			return (new Result())->setData($stage);
		}
		catch (\Throwable)
		{
			if ($stage !== null)
			{
				// Keep the known resource snapshot if storage failure also prevents compensation.
				$this->compensatePreparation($stage);

				return $this->error('PHOTO_STORAGE_FAILED')->setData(['prepared' => $stage]);
			}
			if ($lease instanceof Connection)
			{
				self::releaseLease($lease, $stageId);
			}

			return $this->error('PHOTO_STORAGE_FAILED');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Binds an exact server preparation after the actual owner ID has been saved.
	 * The operation owns authorization and type/item locks; a failure must abort its owned root.
	 */
	public function bind(array $stage, Item $owner): Result
	{
		$availability = $this->requireDiskAvailable($owner->getEntityTypeId());
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		$preparation = $this->preparation($stage);
		if (!TransactionWrapper::isPhotoRootActive() || $preparation === null || $preparation['connection'] === null)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$file = File::loadById($stage['diskFileId']);
			$factory = Container::getInstance()->getFactory($owner->getEntityTypeId());
			$row = $this->readPhotoOwner($owner->getEntityTypeId(), $owner->getId(), true);
			$current = $factory instanceof Factory\Dynamic
				? $factory->getItem($owner->getId(), ['ID', 'PHOTO', 'CATEGORY_ID']) : null;
			$connection = Application::getConnection();
			$key = $this->cleanupIntentKey($stage);
			$value = $this->cleanupIntentValue($stage);
			if (
				$this->readCleanupValues($connection, $key, 2) !== [$value]
				|| !$file || !$this->matchesStageFile($file, $stage)
				|| $row === null || $row['PHOTO'] !== 0 || $current === null || (int)$current->get('PHOTO') !== 0
				|| $current->getEntityTypeId() !== $stage['resourceData']['typeId']
				|| (int)$current->getCategoryId() !== $stage['resourceData']['categoryId']
				|| (int)$owner->getCategoryId() !== (int)$current->getCategoryId()
				|| AttachedObject::getModelList(['filter' => ['=OBJECT_ID' => $file->getId()], 'limit' => 1]) !== []
			)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$bound = PersonPhotoConnector::connect($current, (int)$file->getId());
			if (!$bound->isSuccess())
			{
				return $bound;
			}
			$attachedObjectId = (int)$bound->getData()['attachedObjectId'];
			$owner->set('PHOTO', $attachedObjectId);
			$saved = Field\Photo::saveBoundPhoto($owner, $attachedObjectId);
			if (!$saved->isSuccess())
			{
				return $saved;
			}
			$proof = $this->managedFieldPhoto($owner, $attachedObjectId);
			if (!$proof->isSuccess() || $proof->getData()['diskFileId'] !== $stage['diskFileId']
				|| $proof->getData()['bFileId'] !== $stage['bFileId'])
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			MultiValueStoreService::getInstance()->delete($key, $value);
			if ($this->readCleanupValues($connection, $key, 2) !== [])
			{
				return $this->error('PHOTO_STORAGE_FAILED');
			}

			return $bound->setData(array_merge($bound->getData(), [
				'bFileId' => $stage['bFileId'],
				'diskFileId' => $stage['diskFileId'],
			]));
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** Releases our exact lease after a known outcome or abandoned preparation, never during its root. */
	public function releasePreparation(array $stage): Result
	{
		$preparation = $this->preparation($stage);
		if ($preparation === null || !$preparation['published'] || !TransactionWrapper::canRunPhotoRoot())
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		self::$preparations[$stage['stageId']]['connection'] = null;

		return $preparation['connection'] === null || self::releaseLease($preparation['connection'], $stage['stageId'])
			? new Result() : $this->error('PHOTO_STORAGE_FAILED');
	}

	/** Proves a current database owner; caller-provided PHOTO and uploader registration are not proof. */
	public function managedFieldPhoto(Item $item, int $attachedObjectId): Result
	{
		$availability = $this->requireDiskAvailable($item->getEntityTypeId());
		if (!$availability->isSuccess())
		{
			return $availability;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$current = $this->currentOwner($item, $attachedObjectId);
			if ($current === null)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$result = $this->proveCurrentPhotos([$current]);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$proof = $result->getData()[$current->getId()];

			return (new Result())->setData($proof);
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Resolves current owners, their read access and exact PHOTO storage proofs in one batch.
	 * Results belong to this invocation and must not be reused after a write or for another user/request.
	 *
	 * @param int $userId
	 * @param array<array{typeId:int,itemId:int,categoryId?:int}> $owners Category hints do not authorize access.
	 * @param bool $skipInaccessible Omit missing or unreadable owners, keeping all storage proofs mandatory.
	 * @return Result Data keyed by "typeId:itemId": owner {typeId,itemId,categoryId}, photoId and nullable proof.
	 */
	public function readablePhotos(int $userId, array $owners, bool $skipInaccessible = false): Result
	{
		if ($userId <= 0 || !SmartProcessPerson::isEnabled())
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}

		return $this->resolveCurrentPhotos($owners, $userId, $skipInaccessible);
	}

	private function resolveCurrentPhotos(array $owners, int $userId, bool $skipInaccessible = false): Result
	{
		if ($owners === [])
		{
			return new Result();
		}
		if (!Loader::includeModule('disk'))
		{
			return $this->error('DISK_UNAVAILABLE');
		}
		$groups = [];
		$ownerKeys = [];
		foreach ($owners as $owner)
		{
			if (!is_array($owner) || !isset($owner['typeId'], $owner['itemId'])
				|| !is_int($owner['typeId']) || !is_int($owner['itemId']) || $owner['itemId'] <= 0
				|| (array_key_exists('categoryId', $owner)
					&& (!is_int($owner['categoryId']) || $owner['categoryId'] < 0))
				|| !\CCrmOwnerType::isPossibleDynamicTypeId($owner['typeId']))
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$ownerKeys[$owner['typeId'] . ':' . $owner['itemId']] = true;
			$groups[$owner['typeId']][$owner['itemId']] = $owner['itemId'];
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$enabled = [];
			foreach (array_chunk(array_keys($groups), self::READ_BATCH_SIZE) as $typeIds)
			{
				$types = TypeTable::query()->setSelect(['ID', 'ENTITY_TYPE_ID', 'IS_PERSON_ENABLED'])
					->whereIn('ENTITY_TYPE_ID', $typeIds)->fetchCollection()
				;
				foreach ($types as $type)
				{
					$enabled[$type->getEntityTypeId()] = $type->getIsPersonEnabled();
				}
			}
			$data = [];
			foreach ($groups as $typeId => $ids)
			{
				$factory = Container::getInstance()->getFactory($typeId);
				if (!$factory instanceof Factory\Dynamic || !$factory->isPersonEnabled()
					|| !($enabled[$typeId] ?? false))
				{
					return $this->error('PHOTO_OWNER_CONFLICT');
				}
				foreach (array_chunk($ids, self::READ_BATCH_SIZE) as $chunk)
				{
					$parameters = [
						'select' => ['ID', 'PHOTO', 'CATEGORY_ID'], 'filter' => ['@ID' => $chunk],
					];
					$current = $factory->getItemsFilteredByPermissions($parameters, $userId);
					if (!$skipInaccessible && count($current) !== count($chunk))
					{
						return $this->error('PHOTO_OWNER_CONFLICT');
					}
					$proof = $this->proveCurrentPhotos($current);
					if (!$proof->isSuccess())
					{
						return $proof;
					}
					$proofs = $proof->getData();
					foreach ($current as $item)
					{
						$data[$typeId . ':' . $item->getId()] = [
							'owner' => [
								'typeId' => $typeId, 'itemId' => $item->getId(),
								'categoryId' => (int)$item->getCategoryId(),
							],
							'photoId' => (int)$item->get('PHOTO'), 'proof' => $proofs[$item->getId()],
						];
					}
				}
			}
			$ordered = [];
			foreach ($ownerKeys as $ownerKey => $_)
			{
				if ($skipInaccessible && !isset($data[$ownerKey]))
				{
					continue;
				}
				$ordered[$ownerKey] = $data[$ownerKey];
			}

			return (new Result())->setData($ordered);
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** @param Item[] $items Fresh database owners from the singular or grouped native loader. */
	private function proveCurrentPhotos(array $items): Result
	{
		$photoIds = [];
		$data = [];
		foreach ($items as $item)
		{
			if (!$this->isValidOwner($item))
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$data[$item->getId()] = null;
			if ((int)$item->get('PHOTO') > 0)
			{
				$photoIds[(int)$item->get('PHOTO')] = (int)$item->get('PHOTO');
			}
		}
		if ($photoIds === [])
		{
			return (new Result())->setData($data);
		}
		$attachedPhotos = AttachedObject::getModelList(['filter' => ['@ID' => array_values($photoIds)]]);
		$byPhoto = [];
		$diskIds = [];
		foreach ($attachedPhotos as $attached)
		{
			$byPhoto[(int)$attached->getId()] = $attached;
			$diskIds[(int)$attached->getObjectId()] = (int)$attached->getObjectId();
		}
		$files = $diskIds === [] ? [] : File::getModelList([
			'filter' => ['@ID' => array_values($diskIds)], 'with' => ['STORAGE'],
		]);
		$byObject = [];
		$parentIds = [];
		$bFileIds = [];
		foreach ($files as $file)
		{
			$byObject[(int)$file->getId()] = $file;
			$bFileIds[(int)$file->getFileId()] = (int)$file->getFileId();
			if ((int)$file->getParentId() > 0)
			{
				$parentIds[(int)$file->getParentId()] = (int)$file->getParentId();
			}
		}
		$parents = $parentIds === [] ? [] : Folder::getModelList(['filter' => ['@ID' => array_values($parentIds)]]);
		$parents = array_combine(array_map(static fn(Folder $folder): int => (int)$folder->getId(), $parents), $parents);
		$fileRows = $bFileIds === [] ? [] : FileTable::getList([
			'select' => ['ID', 'MODULE_ID'], 'filter' => ['@ID' => array_values($bFileIds)],
		])->fetchAll();
		$fileModules = array_column($fileRows, 'MODULE_ID', 'ID');
		$attachments = $diskIds === [] ? [] : AttachedObject::getModelList([
			'filter' => ['@OBJECT_ID' => array_values($diskIds)], 'limit' => 2 * count($diskIds),
		]);
		$byFile = [];
		foreach ($attachments as $attached)
		{
			$byFile[(int)$attached->getObjectId()][] = $attached;
		}
		foreach ($items as $item)
		{
			$photoId = (int)$item->get('PHOTO');
			if ($photoId <= 0)
			{
				continue;
			}
			$attached = $byPhoto[$photoId] ?? null;
			$file = $attached === null ? null : ($byObject[(int)$attached->getObjectId()] ?? null);
			if ($file === null || ($fileModules[(int)$file->getFileId()] ?? null) !== 'disk')
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$storage = $file->getStorage();
			$parent = $parents[(int)$file->getParentId()] ?? null;
			$links = $byFile[(int)$file->getId()] ?? [];
			if ($file->isLink() || $storage->getModuleId() !== 'crm'
				|| !$storage->getProxyType() instanceof ProxyType || !$parent instanceof Folder
				|| $parent->getCode() !== HiddenStorage::FOLDER_CODE_PERSON_PHOTO
				|| (int)$parent->getStorageId() !== (int)$storage->getId()
				|| (int)$parent->getParentId() !== (int)$storage->getRootObjectId() || count($links) !== 1
				|| (int)$links[0]->getId() !== $photoId)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$attached = $links[0];
			$parameters = $attached->getOwnerParameters();
			if ($attached->getEntityType() !== PersonPhotoConnector::class || $attached->getModuleId() !== 'crm'
				|| (int)$attached->getEntityId() !== $item->getId()
				|| ($parameters['entityTypeId'] ?? null) !== $item->getEntityTypeId()
				|| (bool)$attached->isEditable() || (bool)$attached->getAllowEdit()
				|| (bool)$attached->getAllowAutoComment() || (bool)$attached->getVersionId())
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$name = $file->getName();
			$data[$item->getId()] = [
				'owner' => [
					'typeId' => $item->getEntityTypeId(), 'itemId' => $item->getId(),
					'categoryId' => (int)$item->getCategoryId(),
				],
				'bFileId' => (int)$file->getFileId(), 'diskFileId' => (int)$file->getId(),
				'attachedObjectId' => (int)$attached->getId(), 'storageId' => (int)$storage->getId(),
				'name' => $name, 'type' => MimeType::getByFilename($name),
			];
		}

		return (new Result())->setData($data);
	}

	/** A read-only ingress preflight; it never grants preparation or nested Add authority. */
	public function preflightCopy(ItemIdentifier $source, Item $target, int $userId, bool $beforeRoot = true): Result
	{
		return $this->preflightCopyCore($source, $target, $userId, $beforeRoot, true);
	}

	/** Only an actual server operation can supply its native access-check setting. */
	public function preflightCopyForOperation(
		ItemIdentifier $source,
		Item $target,
		Operation $operation,
		bool $beforeRoot = true,
	): Result
	{
		$item = $operation->getItem();
		$isTarget = $item === $target
			&& ($operation instanceof Operation\Add || $operation instanceof Operation\Update)
			&& !$operation instanceof Operation\Restore;
		$isCopySource = $beforeRoot && $operation instanceof Operation\Copy
			&& $item->getEntityTypeId() === $source->getEntityTypeId() && $item->getId() === $source->getEntityId()
			&& $target->isNew() && $target->getEntityTypeId() === $item->getEntityTypeId();
		if (!$isTarget && !$isCopySource)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}

		return $this->preflightCopyCore($source, $target, $operation->getContext()->getUserId(), $beforeRoot,
			$operation->isCheckAccessEnabled());
	}

	private function preflightCopyCore(
		ItemIdentifier $source,
		Item $target,
		int $userId,
		bool $beforeRoot,
		bool $checkAccess,
	): Result
	{
		if (($beforeRoot && !TransactionWrapper::canRunPhotoRoot()) || !SmartProcessPerson::isEnabled()
			|| !Loader::includeModule('disk') || $source->getEntityId() <= 0
			|| ($source->getEntityTypeId() === $target->getEntityTypeId() && $source->getEntityId() === $target->getId()))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$sourceFactory = Container::getInstance()->getFactory($source->getEntityTypeId());
		$targetFactory = Container::getInstance()->getFactory($target->getEntityTypeId());
		if (!$sourceFactory instanceof Factory\Dynamic || !$targetFactory instanceof Factory\Dynamic
			|| !$sourceFactory->isPersonEnabled() || !$targetFactory->isPersonEnabled()
			|| !isset($sourceFactory->getFieldsSettings()['PHOTO'], $targetFactory->getFieldsSettings()['PHOTO'])
			|| !$targetFactory->isCategoryAvailable((int)$target->getCategoryId()))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		if (!$this->requireDiskAvailable($source->getEntityTypeId())->isSuccess()
			|| !$this->requireDiskAvailable($target->getEntityTypeId())->isSuccess())
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$current = $beforeRoot ? $sourceFactory->getItem($source->getEntityId())
				: $this->currentLockedItem($sourceFactory, $source->getEntityId());
			if (!$current || (int)$current->get('PHOTO') <= 0)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			if ($checkAccess)
			{
				$permissions = Container::getInstance()->getUserPermissions($userId)->item();
				if (!$permissions->canReadItem($current)
					|| ($beforeRoot && !($target->isNew()
						? $permissions->canAddItem($target) : $permissions->canUpdateItem($target))))
				{
					return $this->error('PHOTO_OWNER_CONFLICT');
				}
			}
			$proof = $this->proveCurrentPhotos([$current]);
			if (!$proof->isSuccess())
			{
				return $proof;
			}

			return (new Result())->setData(['source' => $current, 'proof' => $proof->getData()[$current->getId()]]);
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** A CRM lifecycle boundary: caller transactions keep their level and commit ownership. */
	public static function withMetadataScope(int $typeId, callable $callback, ?callable $isAtomic = null): Result
	{
		return self::withMetadataBoundary($typeId, $callback, $isAtomic);
	}

	/** Erase maintenance proves a persisted bin; it never admits Restore or an item write. */
	public static function withBinMetadataScope(int $typeId, int $binId, callable $callback): Result
	{
		if ($binId <= 0)
		{
			return (new Result())->addError(new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
		}

		return self::withMetadataBoundary($typeId, $callback, null, $binId);
	}

	private static function withMetadataBoundary(
		int $typeId,
		callable $callback,
		?callable $isAtomic,
		?int $maintenanceBinId = null,
		bool $requireInitializedType = true,
	): Result
	{
		$connection = Application::getConnection();
		$depth = self::metadataTransactionDepth();
		if ($depth === null || !\CCrmOwnerType::isPossibleDynamicTypeId($typeId))
		{
			return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
		$owned = $depth === 0;
		$savepoint = 'crm_photo_' . bin2hex(random_bytes(12));
		$exception = null;
		$finished = false;
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if ($owned)
			{
				$connection->startTransaction();
			}
			else
			{
				$connection->queryExecute('SAVEPOINT ' . $savepoint);
			}
			try
			{
				if (!$requireInitializedType)
				{
					$result = $callback();
				}
				else
				{
					$query = TypeTable::query()->setSelect(['ID', 'IS_INITIALIZED'])->where('ENTITY_TYPE_ID', $typeId);
					$lock = $connection->getType() === 'mysql' ? 'LOCK IN SHARE MODE' : 'FOR SHARE';
					$rows = $connection->query($query->getQuery(true) . ' ' . $lock);
					$rows->setReplacedAliases($query->getReplacedAliases());
					$type = $rows->fetch();
					if ($maintenanceBinId !== null)
					{
						$bin = DynamicController::loadPhotoBin($typeId, $maintenanceBinId, true, false, true);
						$result = $bin->isSuccess() ? $callback($bin->getData()) : $bin;
					}
					elseif (!$type || $type['IS_INITIALIZED'] !== 'Y')
					{
						$result = (new Result())->addError(new Error('PHOTO_OWNER_CONFLICT', 'PHOTO_OWNER_CONFLICT'));
					}
					else
					{
						$result = $callback();
					}
				}
			}
			catch (\Bitrix\Main\SystemException $error)
			{
				$exception = $error;
				$result = (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
			}
			catch (\Throwable)
			{
				$result = (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
			}
			if (PersonPhotoTransactionLevel::read($connection) !== $depth + ($owned ? 1 : 0))
			{
				self::$uncertainMetadataScopes ??= new \WeakMap();
				self::$uncertainMetadataScopes[$connection] = true;
				if ($exception !== null)
				{
					throw $exception;
				}

				return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
			}
			$atomic = $isAtomic === null || $isAtomic();
			$rollback = $exception !== null || (!$result->isSuccess() && $atomic);
			if ($owned)
			{
				$rollback ? $connection->rollbackTransaction() : $connection->commitTransaction();
			}
			else
			{
				if ($rollback)
				{
					$connection->queryExecute('ROLLBACK TO SAVEPOINT ' . $savepoint);
				}
				$connection->queryExecute('RELEASE SAVEPOINT ' . $savepoint);
			}
			$finished = true;
			if ($exception !== null)
			{
				throw $exception;
			}

			return $result;
		}
		catch (\Throwable $error)
		{
			if (!$finished && (self::$uncertainMetadataScopes[$connection] ?? null) !== true)
			{
				self::$uncertainMetadataScopes ??= new \WeakMap();
				self::$uncertainMetadataScopes[$connection] = $owned ? true : 'outer_transaction';
			}
			$exception ??= $error;
			if ($exception instanceof \Bitrix\Main\SystemException)
			{
				throw $exception;
			}

			return (new Result())->addError(new Error('PHOTO_STORAGE_FAILED', 'PHOTO_STORAGE_FAILED'));
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** Releases a lost nested scope after its owner confirms the root transaction rollback. */
	public static function confirmMetadataRollback(Connection $connection): void
	{
		if ((self::$uncertainMetadataScopes[$connection] ?? null) === 'outer_transaction'
			&& PersonPhotoTransactionLevel::read($connection) === 0)
		{
			unset(self::$uncertainMetadataScopes[$connection]);
		}
	}

	private static function metadataTransactionDepth(): ?int
	{
		try
		{
			$connection = Application::getConnection();
			$depth = PersonPhotoTransactionLevel::read($connection);
			if (isset(self::$uncertainMetadataScopes[$connection]))
			{
				if (self::$uncertainMetadataScopes[$connection] !== 'outer_transaction' || $depth !== 0)
				{
					return null;
				}
				// A lost savepoint belongs to the outer transaction; an uncertain root commit stays blocked.
				unset(self::$uncertainMetadataScopes[$connection]);
			}

			return $depth;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/** Current raw values remain available when person fields or Disk are hidden. */
	public function readPhotoOwner(int $typeId, int $itemId, bool $lock = false): ?array
	{
		$factory = Container::getInstance()->getFactory($typeId);
		if (!$factory instanceof Factory\Dynamic || $itemId <= 0)
		{
			return null;
		}
		$class = $factory->getDataClass();
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $class::getTableName();
		$columns = $connection->getTableFields($table);
		if (!isset($columns['ID'], $columns['CATEGORY_ID']))
		{
			return null;
		}
		$photo = isset($columns['PHOTO']) ? $helper->quote('PHOTO') : '0';
		$row = $connection->query(
			'SELECT ' . $helper->quote('ID') . ', ' . $photo . ' AS ' . $helper->quote('PHOTO')
			. ', ' . $helper->quote('CATEGORY_ID') . ' FROM ' . $helper->quote($table)
			. ' WHERE ' . $helper->quote('ID') . ' = ' . $itemId . ($lock ? ' FOR UPDATE' : ''),
		)->fetch();
		if (!$row)
		{
			return null;
		}

		return ['ID' => (int)$row['ID'], 'PHOTO' => (int)$row['PHOTO'], 'CATEGORY_ID' => (int)$row['CATEGORY_ID']];
	}

	/** @param ItemIdentifier[] $owners Type locks must already be held in ascending order. */
	public function lockPhotoOwners(array $owners, bool $requireExisting = true): Result
	{
		usort($owners, static fn(ItemIdentifier $a, ItemIdentifier $b): int => [$a->getEntityTypeId(), $a->getEntityId()] <=> [$b->getEntityTypeId(), $b->getEntityId()]);
		$rows = [];
		foreach ($owners as $owner)
		{
			$key = $owner->getEntityTypeId() . ':' . $owner->getEntityId();
			if (array_key_exists($key, $rows))
			{
				continue;
			}
			$row = $this->readPhotoOwner($owner->getEntityTypeId(), $owner->getEntityId(), true);
			if ($row === null && $requireExisting)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$rows[$key] = $row;
		}

		return (new Result())->setData($rows);
	}

	/** Captures metadata only, under the active item lock; no application read gate is used. */
	public function captureMetadataSnapshot(int $typeId, int $itemId, bool $requireDisk = false): Result
	{
		$row = $this->readPhotoOwner($typeId, $itemId, true);
		if ($row === null)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$snapshot = [
			'version' => 3, 'typeId' => $typeId, 'itemId' => $itemId, 'categoryId' => $row['CATEGORY_ID'],
			'bFileId' => 0, 'diskFileId' => 0,
			'attachedObjectId' => $row['PHOTO'], 'storageId' => 0,
		];
		if ($row['PHOTO'] > 0 && $requireDisk && !Loader::includeModule('disk'))
		{
			return $this->error('DISK_UNAVAILABLE');
		}
		if ($row['PHOTO'] > 0 && Loader::includeModule('disk'))
		{
			$file = $this->metadataFile($snapshot);
			if ($file === null)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$snapshot['bFileId'] = (int)$file->getFileId();
			$snapshot['diskFileId'] = (int)$file->getId();
			$snapshot['storageId'] = (int)$file->getStorageId();
			$links = AttachedObject::getModelList(['filter' => ['=OBJECT_ID' => $file->getId()], 'limit' => 2]);
			if (count($links) !== 1 || !$this->metadataAoMatches($links[0], $snapshot)
				|| (int)$links[0]->getId() !== $row['PHOTO'])
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			$snapshot['attachedObjectId'] = (int)$links[0]->getId();
		}

		return (new Result())->setData($snapshot);
	}

	/** Detaches only the proven old attachment after its owner has stopped using it. */
	public function detachDeletedPhoto(array $snapshot): Result
	{
		if ($snapshot['attachedObjectId'] === 0 || $snapshot['diskFileId'] === 0)
		{
			return new Result();
		}
		$row = $this->readPhotoOwner($snapshot['typeId'], $snapshot['itemId'], true);
		$replaced = in_array($snapshot['reason'] ?? '', ['clear', 'replace'], true);
		if (($replaced && ($row === null || $row['PHOTO'] === $snapshot['attachedObjectId']))
			|| (!$replaced && $row !== null) || $this->metadataFile($snapshot) === null)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$attached = AttachedObject::loadById($snapshot['attachedObjectId']);
		if ($attached === null || !$this->metadataAoMatches($attached, $snapshot) || !$attached->delete()
			|| AttachedObject::loadById($snapshot['attachedObjectId']) !== null)
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}

		return new Result();
	}

	/** A receipt records completion, independently of any later change to target.PHOTO. */
	public function findPhotoRestoreReceipt(int $typeId, int $binId): Result
	{
		$bin = DynamicController::loadPhotoBin($typeId, $binId, true, false, true);
		if (!$bin->isSuccess() || !is_array($bin->getData()['snapshot']))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		if (!Loader::includeModule('disk'))
		{
			return $this->error('DISK_UNAVAILABLE');
		}
		$snapshot = $bin->getData()['snapshot'];
		$values = MultiValueStoreService::getInstance()->get($this->receiptKey($typeId, $binId), 2);
		if ($values === [])
		{
			$file = $this->metadataFile($snapshot);
			if ($file === null || AttachedObject::getModelList([
				'filter' => ['=OBJECT_ID' => $snapshot['diskFileId']], 'limit' => 1,
			]) !== [])
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}

			return (new Result())->setData(['itemId' => 0]);
		}
		$receipt = count($values) === 1 ? $this->decodeReceipt($values[0]) : null;
		if ($receipt === null || $receipt[1] !== $typeId || $receipt[2] !== $binId
			|| $receipt[3] !== $snapshot['diskFileId']
			|| !in_array($values[0], MultiValueStoreService::getInstance()->get(
				self::FILE_RECEIPT_KEY . '.' . $receipt[3],
			), true))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$locked = $this->lockPhotoOwners([
			new ItemIdentifier($typeId, $snapshot['itemId']), new ItemIdentifier($typeId, $receipt[4]),
		], false);
		$row = $locked->getData()[$typeId . ':' . $receipt[4]] ?? null;
		if (!$locked->isSuccess() || $row === null)
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}

		return (new Result())->setData(['itemId' => $receipt[4]]);
	}

	public function restorePhotoMetadata(int $binId, Item $target): Result
	{
		$typeId = $target->getEntityTypeId();
		$bin = DynamicController::loadPhotoBin($typeId, $binId, true, false, true);
		if (!$bin->isSuccess() || !is_array($bin->getData()['snapshot']) || !Loader::includeModule('disk'))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$snapshot = $bin->getData()['snapshot'];
		$row = $this->readPhotoOwner($typeId, $target->getId(), true);
		$file = $this->metadataFile($snapshot);
		if ($row === null || $row['PHOTO'] !== 0 || $row['CATEGORY_ID'] !== (int)$target->getCategoryId()
			|| $file === null || AttachedObject::getModelList([
				'filter' => ['=OBJECT_ID' => $file->getId()], 'limit' => 1,
			]) !== [])
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$connection = Application::getConnection();
		$candidateKey = $this->cleanupIntentKey($snapshot);
		$candidateValues = $this->readCleanupValues($connection, $candidateKey, 2);
		if ($candidateValues !== [])
		{
			$candidate = count($candidateValues) === 1
				? $this->decodeCleanupCandidate(['TYPE_KEY' => $candidateKey, 'VALUE' => $candidateValues[0]]) : null;
			if ($candidate === null || $candidate['kind'] !== 'retired'
				|| $candidate['snapshot']['typeId'] !== $typeId
				|| $candidate['snapshot']['bFileId'] !== $snapshot['bFileId']
				|| $candidate['snapshot']['storageId'] !== $snapshot['storageId'])
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
		}
		$bound = PersonPhotoConnector::connect($target, (int)$file->getId());
		if (!$bound->isSuccess())
		{
			return $bound;
		}
		$target->set('PHOTO', (int)$bound->getData()['attachedObjectId']);
		$saved = Field\Photo::saveBoundPhoto($target, (int)$bound->getData()['attachedObjectId']);
		$proof = $saved->isSuccess() ? $this->captureMetadataSnapshot($typeId, $target->getId(), true) : $saved;
		if (!$proof->isSuccess() || $proof->getData()['diskFileId'] !== $snapshot['diskFileId'])
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
		$value = Json::encode([1, $typeId, $binId, $snapshot['diskFileId'], $target->getId(), $row['CATEGORY_ID']]);
		$store = MultiValueStoreService::getInstance();
		$key = $this->receiptKey($typeId, $binId);
		if ($store->get($key) !== [])
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		$store->add($key, $value);
		$store->add(self::FILE_RECEIPT_KEY . '.' . $snapshot['diskFileId'], $value);
		if ($store->get($key) !== [$value]
			|| !in_array($value, $store->get(self::FILE_RECEIPT_KEY . '.' . $snapshot['diskFileId']), true))
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
		if ($candidateValues !== [])
		{
			MultiValueStoreService::getInstance()->delete($candidateKey, $candidateValues[0]);
		}
		if ($this->readCleanupValues($connection, $candidateKey, 2) !== [])
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}

		return $bound;
	}

	private function receiptKey(int $typeId, int $binId): string
	{
		return self::RESTORE_RECEIPT_KEY . '.' . $typeId . '.' . $binId;
	}

	private function decodeReceipt(string $value): ?array
	{
		$data = json_decode($value, true);
		if (!is_array($data) || array_keys($data) !== range(0, 5) || $data[0] !== 1)
		{
			return null;
		}
		foreach ($data as $number)
		{
			if (!is_int($number) || $number < 0)
			{
				return null;
			}
		}

		return \CCrmOwnerType::isPossibleDynamicTypeId($data[1]) && min($data[2], $data[3], $data[4]) > 0
			? $data : null;
	}

	private function metadataFile(array $snapshot): ?File
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}
		$attached = AttachedObject::loadById($snapshot['attachedObjectId']);
		$diskFileId = $snapshot['diskFileId'];
		if ($diskFileId === 0)
		{
			if ($attached === null || !$this->metadataAoMatches($attached, $snapshot))
			{
				return null;
			}
			$diskFileId = (int)$attached->getObjectId();
		}
		$file = File::loadById($diskFileId);
		if ($attached !== null && ((int)$attached->getObjectId() !== $diskFileId
			|| !$this->metadataAoMatches($attached, $snapshot)))
		{
			return null;
		}
		if ($file === null || ($snapshot['bFileId'] > 0 && $snapshot['bFileId'] !== (int)$file->getFileId()))
		{
			return null;
		}
		$row = FileTable::getByPrimary((int)$file->getFileId())->fetch();

		return $row && $row['MODULE_ID'] === 'disk' && $file->getStorage()->getModuleId() === 'crm'
			&& HiddenStorage::isPersonPhotoFile($file)
			&& ($snapshot['diskFileId'] === 0 || $snapshot['diskFileId'] === (int)$file->getId())
			&& ($snapshot['storageId'] === 0 || $snapshot['storageId'] === (int)$file->getStorageId()) ? $file : null;
	}

	private function metadataAoMatches(AttachedObject $attached, array $snapshot): bool
	{
		$parameters = $attached->getOwnerParameters();

		return $attached->getEntityType() === PersonPhotoConnector::class && $attached->getModuleId() === 'crm'
			&& (int)$attached->getEntityId() === $snapshot['itemId']
			&& ($snapshot['diskFileId'] === 0 || (int)$attached->getObjectId() === $snapshot['diskFileId'])
			&& ($parameters['entityTypeId'] ?? null) === $snapshot['typeId']
			&& is_int($parameters['categoryId'] ?? null) && $parameters['categoryId'] >= 0
			&& !(bool)$attached->isEditable() && !(bool)$attached->getAllowEdit()
			&& !(bool)$attached->getAllowAutoComment() && !(bool)$attached->getVersionId();
	}

	private function currentLockedItem(Factory\Dynamic $factory, int $itemId): ?Item
	{
		$class = $factory->getDataClass();
		$query = $class::query()->setSelect([
			'ID', 'PHOTO', 'CATEGORY_ID', 'ASSIGNED_BY_ID', 'OPENED', 'CREATED_BY', 'UPDATED_BY',
		])->where('ID', $itemId);
		$rows = Application::getConnection()->query($query->getQuery(true) . ' FOR UPDATE');
		$rows->setReplacedAliases($query->getReplacedAliases());
		$object = (new \Bitrix\Main\ORM\Query\Result($query, $rows))->fetchObject();

		return $object ? $factory->getItemByEntityObject($object) : null;
	}

	/** Explicit depth-zero maintenance; a cursor is progress, never deletion authority. */
	public function cleanupCommittedPhotos(int $limit = 100): Result
	{
		if ($limit <= 0 || self::metadataTransactionDepth() !== 0 || !TransactionWrapper::canRunPhotoRoot())
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
		$counts = ['visited' => 0, 'removed' => 0, 'retained' => 0, 'hasMore' => false];
		if (!Loader::includeModule('disk'))
		{
			return (new Result())->setData($counts);
		}
		$limit = min($limit, 1000);
		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (self::metadataTransactionDepth() !== 0)
			{
				return $this->error('PHOTO_STORAGE_FAILED');
			}
			$helper = $connection->getSqlHelper();
			$cursor = MultiValueStoreService::getInstance()->get(self::CLEANUP_CURSOR_KEY);
			if (count($cursor) > 1)
			{
				return $this->error('PHOTO_STORAGE_FAILED');
			}
			$after = $cursor[0] ?? null;
			$rows = $connection->query('SELECT TYPE_KEY, VALUE FROM b_crm_multi_value_store WHERE ('
				. $this->cleanupQueueFilter() . ')'
				. ($after === null ? '' : ' AND VALUE > ' . $helper->convertToDbString($after))
				. ' ORDER BY VALUE, TYPE_KEY LIMIT ' . ($limit + 1))->fetchAll();
			$complete = count($rows) <= $limit;
			if (!$complete)
			{
				array_pop($rows);
			}
			foreach ($rows as $row)
			{
				$counts['visited']++;
				$candidate = $this->decodeCleanupCandidate($row);
				$result = $candidate === null
					? $this->cleanupStatus('Unknown') : $this->processCleanupCandidate($candidate);
				if (self::metadataTransactionDepth() !== 0)
				{
					return $this->error('PHOTO_STORAGE_FAILED')->setData($counts);
				}
				$counts[$result->getData()['status'] === 'Removed' ? 'removed' : 'retained']++;
				$after = $row['VALUE'];
			}
			$this->advanceCleanupCursor($cursor[0] ?? null, $complete ? null : $after);
			$counts['hasMore'] = !$complete;

			return (new Result())->setData($counts);
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_STORAGE_FAILED')->setData($counts);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Processes one exact persisted PHOTO intent after committing its metadata reference check.
	 *
	 * @param string $typeKey
	 * @param string $value
	 * @return Result Success data: array{status:'Removed'|'Referenced'|'Unknown'}
	 */
	public function cleanupCommittedPhotoIntent(string $typeKey, string $value): Result
	{
		try
		{
			if (self::metadataTransactionDepth() !== 0 || !TransactionWrapper::canRunPhotoRoot())
			{
				return $this->cleanupStatus('Unknown');
			}
			$candidate = $this->decodeCleanupCandidate(['TYPE_KEY' => $typeKey, 'VALUE' => $value]);

			return $candidate === null
				? $this->cleanupStatus('Unknown') : $this->processCleanupCandidate($candidate);
		}
		catch (\Throwable)
		{
			return $this->cleanupStatus('Unknown');
		}
	}

	private function cleanupStatus(string $status): Result
	{
		return (new Result())->setData(['status' => $status]);
	}

	private function cleanupQueueFilter(): string
	{
		$helper = Application::getConnection()->getSqlHelper();

		return 'TYPE_KEY LIKE ' . $helper->convertToDbString(self::CLEANUP_KEY . '.file.%')
			. ' OR TYPE_KEY LIKE ' . $helper->convertToDbString(self::CLEANUP_KEY . '.raw.%')
			. ' OR (TYPE_KEY LIKE ' . $helper->convertToDbString(self::RESTORE_RECEIPT_KEY . '.%')
			. ' AND TYPE_KEY NOT LIKE ' . $helper->convertToDbString(self::FILE_RECEIPT_KEY . '.%') . ')';
	}

	private function normalizeCleanupSnapshot(array $snapshot): ?array
	{
		$required = ['version', 'typeId', 'itemId', 'categoryId', 'bFileId', 'diskFileId', 'attachedObjectId', 'storageId'];
		if (array_diff($required, array_keys($snapshot)) !== []
			|| array_diff(array_keys($snapshot), [...$required, 'reason', 'binId']) !== [])
		{
			return null;
		}
		foreach ($required as $key)
		{
			if (!is_int($snapshot[$key]) || $snapshot[$key] < 0)
			{
				return null;
			}
		}

		return $snapshot['version'] === 3 && $snapshot['itemId'] > 0 && $snapshot['attachedObjectId'] > 0
			&& (($snapshot['bFileId'] > 0 && $snapshot['diskFileId'] > 0 && $snapshot['storageId'] > 0)
				|| ($snapshot['bFileId'] === 0 && $snapshot['diskFileId'] === 0 && $snapshot['storageId'] === 0))
			&& \CCrmOwnerType::isPossibleDynamicTypeId($snapshot['typeId']) ? $snapshot : null;
	}

	private function cleanupIntentKey(array $snapshot): string
	{
		return $snapshot['diskFileId'] > 0 ? self::CLEANUP_KEY . '.file.' . $snapshot['diskFileId']
			: self::CLEANUP_KEY . '.raw.' . $snapshot['typeId'] . '.' . $snapshot['attachedObjectId'];
	}

	private function cleanupIntentValue(array $snapshot): string
	{
		return isset($snapshot['stageId']) ? Json::encode([
			4, 'unbound', $snapshot['resourceData']['typeId'], $snapshot['resourceData']['categoryId'],
			$snapshot['bFileId'], $snapshot['diskFileId'], $snapshot['resourceData']['storageId'],
			$snapshot['stageId'], $snapshot['resourceData']['createdBy'],
		]) : Json::encode([
			4, 'retired', $snapshot['typeId'], $snapshot['itemId'], $snapshot['categoryId'],
			$snapshot['bFileId'], $snapshot['diskFileId'], $snapshot['storageId'], $snapshot['attachedObjectId'],
			$snapshot['reason'] ?? 'item_delete', $snapshot['binId'] ?? 0,
		]);
	}

	private function decodeCleanupCandidate(array $row): ?array
	{
		if (strlen($row['VALUE']) > 255)
		{
			return null;
		}
		$receipt = $this->decodeReceipt($row['VALUE']);
		if ($receipt !== null && $row['TYPE_KEY'] === $this->receiptKey($receipt[1], $receipt[2]))
		{
			return ['kind' => 'receipt', 'row' => $row, 'receipt' => $receipt, 'binId' => $receipt[2],
				'snapshot' => ['typeId' => $receipt[1], 'itemId' => $receipt[4], 'categoryId' => $receipt[5],
					'diskFileId' => $receipt[3], 'bFileId' => 0, 'storageId' => 0, 'attachedObjectId' => 0]];
		}
		$data = json_decode($row['VALUE'], true);
		if (!is_array($data) || ($data[0] ?? null) !== 4 || Json::encode($data) !== $row['VALUE'])
		{
			return null;
		}
		$unbound = ($data[1] ?? null) === 'unbound';
		if (array_keys($data) !== range(0, $unbound ? 8 : 10)
			|| (!$unbound && $data[1] !== 'retired'))
		{
			return null;
		}
		foreach ($unbound ? [2, 3, 4, 5, 6, 8] : [2, 3, 4, 5, 6, 7, 8, 10] as $index)
		{
			if (!is_int($data[$index]) || $data[$index] < 0)
			{
				return null;
			}
		}
		if ($unbound)
		{
			if (!is_string($data[7]) || !preg_match('/^[a-f0-9]{32}$/D', $data[7])
				|| min($data[4], $data[5], $data[6]) <= 0
				|| !\CCrmOwnerType::isPossibleDynamicTypeId($data[2]))
			{
				return null;
			}
			$stage = ['stageId' => $data[7], 'bFileId' => $data[4], 'diskFileId' => $data[5], 'resourceData' => [
				'typeId' => $data[2], 'categoryId' => $data[3], 'storageId' => $data[6], 'createdBy' => $data[8],
			]];
			$snapshot = ['typeId' => $data[2], 'itemId' => 0, 'categoryId' => $data[3],
				'bFileId' => $data[4], 'diskFileId' => $data[5], 'storageId' => $data[6], 'attachedObjectId' => 0];
			$candidate = ['kind' => 'unbound', 'snapshot' => $snapshot, 'row' => $row, 'stage' => $stage, 'binId' => 0];
		}
		else
		{
			if (!in_array($data[9], ['item_delete', 'type_delete', 'bin_erase', 'clear', 'replace'], true))
			{
				return null;
			}
			$snapshot = $this->normalizeCleanupSnapshot([
				'version' => 3, 'typeId' => $data[2], 'itemId' => $data[3], 'categoryId' => $data[4],
				'bFileId' => $data[5], 'diskFileId' => $data[6], 'storageId' => $data[7], 'attachedObjectId' => $data[8],
			]);
			if ($snapshot === null)
			{
				return null;
			}
			$candidate = ['kind' => 'retired', 'snapshot' => $snapshot, 'row' => $row,
				'reason' => $data[9], 'binId' => $data[10]];
		}

		return $row['TYPE_KEY'] === $this->cleanupIntentKey($snapshot) ? $candidate : null;
	}

	private function validCleanupTypeProof(array $data): bool
	{
		return array_keys($data) === range(0, 5) && $data[0] === 1 && $data[1] === 'type'
			&& is_int($data[2]) && \CCrmOwnerType::isPossibleDynamicTypeId($data[2])
			&& is_int($data[3]) && $data[3] > 0 && is_string($data[4])
			&& preg_match('/^b_crm_dynamic_items_[a-zA-Z0-9_]+$/D', $data[4]) && $data[5] === 1;
	}

	private function processCleanupCandidate(array $candidate): Result
	{
		if (!Loader::includeModule('disk'))
		{
			return $this->cleanupStatus('Unknown');
		}
		$raw = $candidate['kind'] === 'retired' && $candidate['snapshot']['diskFileId'] === 0;
		if ($raw)
		{
			$file = $this->metadataFile($candidate['snapshot']);
			if ($file === null)
			{
				return $this->cleanupStatus('Unknown');
			}
			$candidate['snapshot']['diskFileId'] = (int)$file->getId();
			$candidate['snapshot']['bFileId'] = (int)$file->getFileId();
			$candidate['snapshot']['storageId'] = (int)$file->getStorageId();
		}

		return $this->withCleanupCandidate($candidate, function (array $context) use ($candidate, $raw): Result {
			$locks = $context['connection'];
			if ($candidate['kind'] === 'receipt')
			{
				return $this->cleanupStatus(isset($context['binData'][$candidate['binId']]) ? 'Referenced' : 'Removed');
			}
			if ($raw)
			{
				if ($this->metadataFile($candidate['snapshot']) === null)
				{
					return $this->cleanupStatus('Unknown');
				}
				$snapshot = $candidate['snapshot'] + ['reason' => $candidate['reason'], 'binId' => $candidate['binId']];
				$key = $this->cleanupIntentKey($snapshot);
				$values = $this->readCleanupValues($locks, $key, 2);
				if ($values === [])
				{
					$this->writeCleanupValue($locks, $key, $this->cleanupIntentValue($snapshot));
				}
				else
				{
					$current = count($values) === 1
						? $this->decodeCleanupCandidate(['TYPE_KEY' => $key, 'VALUE' => $values[0]]) : null;
					if ($current === null || $current['kind'] !== 'retired'
						|| $current['snapshot']['typeId'] !== $snapshot['typeId'])
					{
						return $this->cleanupStatus('Unknown');
					}
				}
				MultiValueStoreService::getInstance()->delete(
					$candidate['row']['TYPE_KEY'],
					$candidate['row']['VALUE']
				);

				return $this->cleanupStatus('Unknown');
			}
			if ($context['referenced'])
			{
				return $this->cleanupStatus('Referenced');
			}
			if (self::metadataTransactionDepth() !== 0 || !TransactionWrapper::canRunPhotoRoot()
				|| !$this->deleteCleanupResource($candidate) || self::metadataTransactionDepth() !== 0)
			{
				return $this->cleanupStatus('Unknown');
			}
			MultiValueStoreService::getInstance()->delete(
				$candidate['row']['TYPE_KEY'],
				$candidate['row']['VALUE']
			);

			return $this->cleanupStatus('Removed');
		});
	}

	/** Commit the CRM reference check before Disk runs on the depth-zero default connection. */
	private function withCleanupCandidate(array $candidate, callable $callback): Result
	{
		if (self::metadataTransactionDepth() !== 0 || !TransactionWrapper::canRunPhotoRoot())
		{
			return $this->cleanupStatus('Unknown');
		}
		$pool = Application::getInstance()->getConnectionPool();
		$lease = null;
		$stage = $candidate['stage'] ?? null;
		$pool->useMasterOnly(true);
		try
		{
			if ($stage !== null)
			{
				if ((self::$preparations[$stage['stageId']]['connection'] ?? null) !== null)
				{
					return $this->cleanupStatus('Referenced');
				}
				$lease = self::acquirePreparationLease($stage['stageId'], 0);
			}
			$connection = Application::getConnection();
			$checked = self::withMetadataBoundary($candidate['snapshot']['typeId'], function () use (
				$candidate, $connection,
			): Result {
				$context = $this->lockCleanupReferences($candidate, $connection);

				return $context === null ? $this->error('PHOTO_STORAGE_FAILED') : (new Result())->setData($context);
			}, null, null, false);
			if (!$checked->isSuccess() || self::metadataTransactionDepth() !== 0
				|| !TransactionWrapper::canRunPhotoRoot())
			{
				return $this->cleanupStatus('Unknown');
			}

			return $callback($checked->getData());
		}
		catch (\Throwable)
		{
			return $this->cleanupStatus('Unknown');
		}
		finally
		{
			$pool->useMasterOnly(false);
			if ($lease !== null)
			{
				self::releaseLease($lease, $stage['stageId']);
			}
		}
	}

	private function lockCleanupReferences(array $candidate, Connection $locks): ?array
	{
		$helper = $locks->getSqlHelper();
		$snapshot = $candidate['snapshot'];
		$typeId = $snapshot['typeId'];
		$query = TypeTable::query()->setSelect(['ID', 'TABLE_NAME', 'IS_INITIALIZED'])->where('ENTITY_TYPE_ID', $typeId);
		$rows = $locks->query($query->getQuery(true) . ' FOR UPDATE');
		$rows->setReplacedAliases($query->getReplacedAliases());
		$type = $rows->fetch();
		$table = $type['TABLE_NAME'] ?? null;
		if ($table === null || !$locks->isTableExists($table))
		{
			$prefix = substr(Json::encode([1, 'type', $typeId]), 0, -1) . ',';
			$proofs = $locks->query('SELECT VALUE FROM b_crm_multi_value_store WHERE TYPE_KEY = '
				. $helper->convertToDbString(self::CLEANUP_KEY) . ' AND VALUE LIKE '
				. $helper->convertToDbString($prefix . '%') . ' LIMIT 2 FOR UPDATE')->fetchAll();
			$proof = count($proofs) === 1 ? json_decode($proofs[0]['VALUE'], true) : null;
			if (!is_array($proof) || !$this->validCleanupTypeProof($proof) || $proof[2] !== $typeId
				|| ($type && ($type['IS_INITIALIZED'] !== 'N' || (int)$type['ID'] !== $proof[3]))
				|| ($table !== null && $table !== $proof[4]))
			{
				return null;
			}
			$table = $proof[4];
		}
		if (!is_string($table) || !preg_match('/^b_crm_dynamic_items_[a-zA-Z0-9_]+$/D', $table))
		{
			return null;
		}
		$exists = $locks->isTableExists($table);
		$fields = $exists ? $locks->getTableFields($table) : [];
		if ($exists && !isset($fields['ID'], $fields['CATEGORY_ID'], $fields['PHOTO']))
		{
			return null;
		}
		$ownerIds = $snapshot['itemId'] > 0 ? [$snapshot['itemId'] => $snapshot['itemId']] : [];
		$attachedIds = $snapshot['attachedObjectId'] > 0 ? [$snapshot['attachedObjectId']] : [];
		$links = AttachedObject::getModelList([
			'filter' => ['=OBJECT_ID' => $snapshot['diskFileId']], 'limit' => 2,
		]);
		if (count($links) > 1 || ($candidate['kind'] === 'unbound' && $links !== []))
		{
			return null;
		}
		foreach ($links as $attached)
		{
			$current = $snapshot;
			$current['itemId'] = (int)$attached->getEntityId();
			if ($current['itemId'] <= 0 || !$this->metadataAoMatches($attached, $current))
			{
				return null;
			}
			$ownerIds[$current['itemId']] = $current['itemId'];
			$attachedIds[] = (int)$attached->getId();
		}
		$fileKey = self::FILE_RECEIPT_KEY . '.' . $snapshot['diskFileId'];
		$receipts = $this->readCleanupValues($locks, $fileKey, self::CLEANUP_REFERENCE_LIMIT + 1);
		if (count($receipts) > self::CLEANUP_REFERENCE_LIMIT
			|| ($candidate['kind'] === 'receipt' && !in_array($candidate['row']['VALUE'], $receipts, true)))
		{
			return null;
		}
		$binIds = $candidate['binId'] > 0 ? [$candidate['binId'] => $candidate['binId']] : [];
		foreach ($receipts as $value)
		{
			$receipt = $this->decodeReceipt($value);
			if ($receipt === null || $receipt[1] !== $typeId || $receipt[3] !== $snapshot['diskFileId']
				|| $this->readCleanupValues($locks, $this->receiptKey($typeId, $receipt[2]), 2) !== [$value])
			{
				return null;
			}
			$binIds[$receipt[2]] = $receipt[2];
			$ownerIds[$receipt[4]] = $receipt[4];
		}
		$knownBinIds = $binIds;
		$binData = [];
		if (Loader::includeModule('recyclebin'))
		{
			foreach (\Bitrix\Recyclebin\Recyclebin::findIds('crm',
				\Bitrix\Crm\Integration\Recyclebin\Dynamic::getEntityName($typeId), array_values($ownerIds),
			) as $id => $ownerId)
			{
				$binIds[(int)$id] = (int)$id;
			}
			if (count($binIds) > self::CLEANUP_REFERENCE_LIMIT)
			{
				return null;
			}
			ksort($binIds, SORT_NUMERIC);
			foreach ($binIds as $binId)
			{
				$bin = DynamicController::loadPhotoBin($typeId, $binId, true, true, true, $locks);
				if (!$bin->isSuccess())
				{
					return null;
				}
				if ($bin->getData()['exists'])
				{
					$binSnapshot = $bin->getData()['snapshot'];
					if (!is_array($binSnapshot) || $binSnapshot['diskFileId'] !== $snapshot['diskFileId'])
					{
						if (isset($knownBinIds[$binId]))
						{
							return null;
						}
						continue;
					}
					$binData[$binId] = $bin->getData();
					$ownerIds[$bin->getData()['itemId']] = $bin->getData()['itemId'];
				}
			}
		}
		elseif ($locks->isTableExists('b_recyclebin'))
		{
			$filters = [];
			if ($ownerIds !== [])
			{
				$filters[] = 'ENTITY_ID IN (' . implode(', ', $ownerIds) . ')';
			}
			if ($binIds !== [])
			{
				$filters[] = 'ID IN (' . implode(', ', $binIds) . ')';
			}
			if ($filters !== [] && $locks->query('SELECT ID FROM b_recyclebin WHERE MODULE_ID = '
				. $helper->convertToDbString('crm') . ' AND ENTITY_TYPE = '
				. $helper->convertToDbString('crm_dynamic_' . $typeId) . ' AND ('
				. implode(' OR ', $filters) . ') LIMIT 1 FOR UPDATE')->fetch())
			{
				return null;
			}
		}
		elseif ($binIds !== [])
		{
			return null;
		}
		ksort($ownerIds, SORT_NUMERIC);
		$referenced = $binData !== [];
		foreach ($ownerIds as $itemId)
		{
			$owner = $exists ? $locks->query('SELECT ID, CATEGORY_ID, PHOTO FROM ' . $helper->quote($table)
				. ' WHERE ID = ' . $itemId . ' FOR UPDATE')->fetch() : false;
			$referenced = $referenced || ($owner && in_array((int)$owner['PHOTO'], $attachedIds, true));
		}
		$values = $this->readCleanupValues($locks, $candidate['row']['TYPE_KEY']);
		if ($values !== [$candidate['row']['VALUE']])
		{
			return null;
		}
		foreach ($receipts as $value)
		{
			$receipt = $this->decodeReceipt($value);
			if (!isset($binData[$receipt[2]]))
			{
				MultiValueStoreService::getInstance()->delete($fileKey, $value);
				MultiValueStoreService::getInstance()->delete($this->receiptKey($typeId, $receipt[2]), $value);
			}
		}

		return ['connection' => $locks, 'referenced' => $referenced, 'binData' => $binData];
	}

	/** Intent/receipt writes use the connection owning their row locks. */
	private function readCleanupValues(Connection $connection, string $key, ?int $limit = null): array
	{
		return array_column($connection->query('SELECT VALUE FROM b_crm_multi_value_store WHERE TYPE_KEY = '
			. $connection->getSqlHelper()->convertToDbString($key)
			. ($limit === null ? '' : ' LIMIT ' . $limit) . ' FOR UPDATE')->fetchAll(), 'VALUE');
	}

	private function writeCleanupValue(Connection $connection, string $key, string $value): void
	{
		if ($this->decodeCleanupCandidate(['TYPE_KEY' => $key, 'VALUE' => $value]) === null)
		{
			throw new \RuntimeException('PHOTO_STORAGE_FAILED');
		}
		$helper = $connection->getSqlHelper();
		$connection->queryExecute('INSERT INTO b_crm_multi_value_store (TYPE_KEY, VALUE) VALUES ('
			. $helper->convertToDbString($key) . ', ' . $helper->convertToDbString($value) . ')');
		if ($this->readCleanupValues($connection, $key) !== [$value])
		{
			throw new \RuntimeException('PHOTO_STORAGE_FAILED');
		}
	}

	/** Fresh public Disk identities, including the dedicated parent, precede any AO deletion. */
	private function readCleanupResource(array $candidate): ?array
	{
		$snapshot = $candidate['snapshot'];
		if ($snapshot['bFileId'] <= 0 || $snapshot['diskFileId'] <= 0)
		{
			return null;
		}
		$files = File::getModelList(['filter' => ['=FILE_ID' => $snapshot['bFileId']], 'limit' => 2]);
		if ($files === [])
		{
			return $this->cleanupResourceAbsent($snapshot) ? ['file' => null, 'attached' => null] : null;
		}
		if (count($files) !== 1)
		{
			return null;
		}
		$file = $candidate['kind'] === 'unbound'
			? File::loadById($snapshot['diskFileId']) : $this->metadataFile($snapshot);
		if ($file === null || (int)$file->getId() !== (int)$files[0]->getId()
			|| ($candidate['kind'] === 'unbound' && !$this->matchesStageFile($file, $candidate['stage'])))
		{
			return null;
		}
		$links = AttachedObject::getModelList(['filter' => ['=OBJECT_ID' => $file->getId()], 'limit' => 2]);
		if (count($links) > 1 || ($candidate['kind'] === 'unbound' && $links !== []))
		{
			return null;
		}
		if ($snapshot['attachedObjectId'] > 0)
		{
			$recorded = AttachedObject::loadById($snapshot['attachedObjectId']);
			if ($recorded !== null && (int)$recorded->getObjectId() !== (int)$file->getId())
			{
				return null;
			}
		}
		$attached = $links[0] ?? null;
		if ($attached !== null && (!$this->metadataAoMatches($attached, $snapshot)
			|| ($snapshot['attachedObjectId'] > 0 && (int)$attached->getId() !== $snapshot['attachedObjectId'])))
		{
			return null;
		}

		return ['file' => $file, 'attached' => $attached];
	}

	private function cleanupResourceAbsent(array $snapshot): bool
	{
		if ($snapshot['bFileId'] <= 0 || $snapshot['diskFileId'] <= 0)
		{
			return false;
		}

		if (FileTable::getByPrimary($snapshot['bFileId'])->fetch()
			|| File::getModelList(['filter' => ['=FILE_ID' => $snapshot['bFileId']], 'limit' => 1]) !== [])
		{
			return false;
		}
		if ($snapshot['attachedObjectId'] > 0 && AttachedObject::loadById($snapshot['attachedObjectId']) !== null)
		{
			return false;
		}

		return $snapshot['diskFileId'] === 0 || (File::loadById($snapshot['diskFileId']) === null
			&& AttachedObject::getModelList(['filter' => ['=OBJECT_ID' => $snapshot['diskFileId']], 'limit' => 1]) === []);
	}

	private function deleteCleanupResource(array $candidate): bool
	{
		$resource = $this->readCleanupResource($candidate);
		if ($resource === null)
		{
			return false;
		}
		if ($resource['file'] === null)
		{
			return true;
		}
		$fileId = (int)$resource['file']->getId();
		$snapshot = $candidate['snapshot'];
		$snapshot['diskFileId'] = $fileId;
		$snapshot['storageId'] = (int)$resource['file']->getStorageId();
		if ($resource['attached'] !== null && !$resource['attached']->delete())
		{
			return false;
		}
		$candidate['snapshot'] = $snapshot;
		$current = $this->readCleanupResource($candidate);
		if ($current === null || $current['attached'] !== null)
		{
			return false;
		}
		if (self::metadataTransactionDepth() !== 0 || !TransactionWrapper::canRunPhotoRoot())
		{
			return false;
		}
		if ($current['file'] !== null)
		{
			\Bitrix\Crm\Integration\StorageManager::deleteFile($fileId, \Bitrix\Crm\Integration\StorageType::Disk);
		}

		return self::metadataTransactionDepth() === 0 && $this->cleanupResourceAbsent($snapshot);
	}

	private function advanceCleanupCursor(?string $expected, ?string $next): void
	{
		if (self::metadataTransactionDepth() !== 0)
		{
			throw new \RuntimeException('PHOTO_STORAGE_FAILED');
		}
		$connection = Application::getConnection();
		$lease = $connection;
		if ($connection->getType() === 'mysql')
		{
			// MySQL 5.6 retains only one named lock per session; preserve the caller's lock.
			$lease = (new ConnectionPool())->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME,
				'crm_photo_cursor_' . bin2hex(random_bytes(8)), ['options' => Connection::DEFERRED]);
		}
		$locked = false;
		$started = false;
		$committing = false;
		try
		{
			$locked = $lease->lock('crm_person_photo_cleanup_cursor', 0);
			if (!$locked)
			{
				return;
			}
			$connection->startTransaction();
			$started = true;
			$helper = $connection->getSqlHelper();
			$rows = $connection->query('SELECT VALUE FROM b_crm_multi_value_store WHERE TYPE_KEY = '
				. $helper->convertToDbString(self::CLEANUP_CURSOR_KEY) . ' FOR UPDATE')->fetchAll();
			if (array_column($rows, 'VALUE') === ($expected === null ? [] : [$expected]))
			{
				$store = MultiValueStoreService::getInstance();
				if ($expected !== null)
				{
					$store->delete(self::CLEANUP_CURSOR_KEY, $expected);
				}
				if ($next !== null)
				{
					$store->add(self::CLEANUP_CURSOR_KEY, $next);
				}
			}
			$committing = true;
			$connection->commitTransaction();
			$started = false;
		}
		catch (\Throwable $error)
		{
			if ($started && !$committing && self::metadataTransactionDepth() === 1)
			{
				$connection->rollbackTransaction();
			}
			elseif ($started)
			{
				self::$uncertainMetadataScopes ??= new \WeakMap();
				self::$uncertainMetadataScopes[$connection] = true;
			}

			throw $error;
		}
		finally
		{
			try
			{
				if ($locked)
				{
					$lease->unlock('crm_person_photo_cleanup_cursor');
				}
			}
			finally
			{
				if ($lease !== $connection)
				{
					$lease->disconnect();
				}
			}
		}
	}

	/** Replaces the one current File proof under the caller's type barrier and metadata root. */
	public function enqueueCleanupSnapshot(array $snapshot): Result
	{
		if (($snapshot['attachedObjectId'] ?? null) === 0)
		{
			return new Result();
		}
		$snapshot = $this->normalizeCleanupSnapshot($snapshot);
		if ($snapshot === null || !is_int($snapshot['binId'] ?? 0) || ($snapshot['binId'] ?? 0) < 0
			|| !in_array($snapshot['reason'] ?? 'item_delete',
				['item_delete', 'type_delete', 'bin_erase', 'clear', 'replace'], true))
		{
			return $this->error('PHOTO_OWNER_CONFLICT');
		}
		try
		{
			$connection = Application::getConnection();
			$key = $this->cleanupIntentKey($snapshot);
			$existing = $this->readCleanupValues($connection, $key, 2);
			if (count($existing) > 1)
			{
				return $this->error('PHOTO_OWNER_CONFLICT');
			}
			if ($existing !== [])
			{
				$current = $this->decodeCleanupCandidate(['TYPE_KEY' => $key, 'VALUE' => $existing[0]]);
				if ($current === null || $current['kind'] !== 'retired'
					|| $current['snapshot']['typeId'] !== $snapshot['typeId'])
				{
					return $this->error('PHOTO_OWNER_CONFLICT');
				}
				if (($snapshot['reason'] ?? '') === 'bin_erase' && $current['binId'] !== ($snapshot['binId'] ?? 0))
				{
					return new Result();
				}
				if (($snapshot['binId'] ?? 0) === 0 && $current['snapshot']['itemId'] === $snapshot['itemId'])
				{
					$snapshot['binId'] = $current['binId'];
				}
			}
			$store = MultiValueStoreService::getInstance();
			$store->deleteAll($key);
			$this->writeCleanupValue($connection, $key, $this->cleanupIntentValue($snapshot));

			return new Result();
		}
		catch (\Throwable)
		{
			return $this->error('PHOTO_STORAGE_FAILED');
		}
	}

	private function preparation(array $stage): ?array
	{
		$id = $stage['stageId'] ?? null;
		$preparation = is_string($id) ? (self::$preparations[$id] ?? null) : null;

		return $preparation !== null && $preparation['stage'] === $stage ? $preparation : null;
	}

	private function matchesStageFile(File $file, array $stage): bool
	{
		$row = FileTable::getByPrimary($stage['bFileId'])->fetch();

		return (int)$file->getId() === $stage['diskFileId']
			&& (int)$file->getFileId() === $stage['bFileId']
			&& (int)$file->getStorageId() === $stage['resourceData']['storageId']
			&& (int)$file->getCreatedBy() === $stage['resourceData']['createdBy']
			&& is_array($row) && $row['MODULE_ID'] === 'disk'
			&& $file->getStorage()->getModuleId() === 'crm'
			&& HiddenStorage::isPersonPhotoFile($file)
			&& count(File::getModelList(['filter' => ['=FILE_ID' => $stage['bFileId']], 'limit' => 2])) === 1;
	}

	private function currentOwner(Item $item, int $photoReferenceId): ?Item
	{
		if (!$this->isValidOwner($item) || $photoReferenceId <= 0)
		{
			return null;
		}
		$factory = Container::getInstance()->getFactory($item->getEntityTypeId());
		if ($factory === null || !$factory->isPersonEnabled())
		{
			return null;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$current = $factory->getItem($item->getId(), ['ID', 'PHOTO', 'CATEGORY_ID']);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}

		return $current !== null && $this->isValidOwner($current)
			&& $current->getId() === $item->getId() && $current->getEntityTypeId() === $item->getEntityTypeId()
			&& (int)$current->get('PHOTO') === $photoReferenceId ? $current : null;
	}

	private function compensatePreparation(array $stage): void
	{
		if (!TransactionWrapper::canRunPhotoRoot())
		{
			return;
		}
		try
		{
			$connection = Application::getConnection();
			$key = $this->cleanupIntentKey($stage);
			$value = $this->cleanupIntentValue($stage);
			if ($this->readCleanupValues($connection, $key, 2) === [])
			{
				$this->writeCleanupValue($connection, $key, $value);
			}
			if ($this->readCleanupValues($connection, $key, 2) === [$value]
				&& TransactionWrapper::canRunPhotoRoot())
			{
				self::$preparations[$stage['stageId']]['published'] = true;
				$this->releasePreparation($stage);
			}
		}
		catch (\Throwable)
		{
			// Unknown publication outcomes retain the lease until shutdown.
		}
	}

	private static function acquirePreparationLease(string $stageId, int $timeout = 5): Connection
	{
		$connection = Application::getConnection();
		if ($connection->getType() === 'mysql')
		{
			// MySQL 5.6 retains only one named lock per session; isolate every live preparation.
			$connection = (new ConnectionPool())->cloneConnection(
				ConnectionPool::DEFAULT_CONNECTION_NAME,
				'crm_person_photo_' . $stageId,
				['options' => Connection::DEFERRED],
			);
			$connection->getResource();
		}
		try
		{
			if (!$connection->lock(self::preparationLockName($stageId), $timeout))
			{
				throw new \RuntimeException('PHOTO_STORAGE_FAILED');
			}
		}
		catch (\Throwable $error)
		{
			if ($connection !== Application::getConnection())
			{
				$connection->disconnect();
			}

			throw $error;
		}

		return $connection;
	}

	private static function preparationLockName(string $stageId): string
	{
		return 'crm_person_photo_stage_' . $stageId;
	}

	private static function releaseLease(Connection $connection, string $stageId): bool
	{
		try
		{
			return $connection->unlock(self::preparationLockName($stageId));
		}
		catch (\Throwable)
		{
			return false;
		}
		finally
		{
			if ($connection !== Application::getConnection())
			{
				try
				{
					$connection->disconnect();
				}
				catch (\Throwable)
				{
					// The owned lock connection is never reused after a release attempt.
				}
			}
		}
	}

	private static function registerPreparationShutdown(): void
	{
		if (self::$shutdownRegistered)
		{
			return;
		}
		self::$shutdownRegistered = true;
		register_shutdown_function(static function (): void {
			foreach (self::$preparations as $stageId => $preparation)
			{
				if ($preparation['connection'] !== null)
				{
					self::releaseLease($preparation['connection'], $stageId);
				}
			}
			self::$preparations = [];
		});
	}

	private function isValidOwner(Item $owner): bool
	{
		return $owner->getId() > 0
			&& \CCrmOwnerType::isPossibleDynamicTypeId($owner->getEntityTypeId())
			&& (int)$owner->getCategoryId() >= 0;
	}

	private function photoField(): Field\Photo
	{
		return new Field\Photo('PHOTO', [
			'TYPE' => Field::TYPE_FILE,
			'VALUE_TYPE' => Field::VALUE_TYPE_IMAGE,
			'SETTINGS' => ['DYNAMIC_PERSON_PHOTO' => true],
		]);
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
