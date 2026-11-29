<?php

namespace Bitrix\Sign\Repository;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Entity\UpdateResult;
use Bitrix\Main\Error;
use Bitrix\Main\IO;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Access\Model\UserModel;
use Bitrix\Sign\Access\Permission\SignPermissionDictionary;
use Bitrix\Sign\Access\Service\RolePermissionService;
use Bitrix\Sign\File;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Blank;
use Bitrix\Sign\Model\ItemBinder\BlankBinder;
use Bitrix\Sign\Type\BlankScenario;

class BlankRepository
{
	private const IMAGE_CONTENT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

	/**
	 * @param Item\Blank $item
	 *
	 * @return AddResult
	 */
	public function add(Item\Blank $item): \Bitrix\Main\Entity\AddResult
	{
		$blank = new Internal\Blank();

		if ($item->fileCollection)
		{
			$files = $item->fileCollection->toArray();
			$fileIds = [];
			foreach ($files as $file)
			{
				$fileIds[] = $file->id;
			}

			$blank->setFileId($fileIds);
		}
		$result = $blank
			->setCreatedById(CurrentUser::get()->getId() ?? 0)
			->setModifiedById(CurrentUser::get()->getId() ?? 0)
			->setTitle($item->title)
			->setScenario(BlankScenario::getMap()[$item->scenario] ?? BlankScenario::B2B)
			->setDateCreate(new DateTime())
			->setDateModify(new DateTime())
			->setForTemplate($item->forTemplate)
			->setHasPlaceholders($item->hasPlaceholders)
			->save()
		;
		if ($result->isSuccess())
		{
			$item->id = $result->getId();
			$item->initOriginal();
		}

		return $result->setData(['blank' => $item]);
	}

	/**
	 * @param Blank $item
	 *
	 * @return UpdateResult
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function update(Item\Blank $item): UpdateResult
	{
		if (!$item->id)
		{
			return (new UpdateResult())->addError(new Error('Blank not found'));
		}
		$blank = Internal\BlankTable::getById($item->id)
			->fetchObject()
		;

		if (!$blank)
		{
			return (new UpdateResult())->addError(new Error('Blank not found'));
		}

		$binder = new BlankBinder($item, $blank);
		$binder->setChangedItemPropertiesToModel();

		$result = $blank
			->setModifiedById(CurrentUser::get()->getId() ?? 0)
			->setDateModify(new DateTime())
			->save();

		if ($result->isSuccess())
		{
			$item->initOriginal();
		}

		return $result;
	}

	public function updateHasPlaceholders(int $blankId, bool $hasPlaceholders): UpdateResult
	{
		return Internal\BlankTable::update($blankId, ['HAS_PLACEHOLDERS' => $hasPlaceholders]);
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getById(int $blankId): ?Item\Blank
	{
		$model = Internal\BlankTable::getById($blankId)
			->fetchObject()
		;

		return $model === null ? null : $this->extractItemFromModel($model);
	}

	/**
	 * Files are hydrated from their b_file rows and the storage is not touched at all: neither the
	 * content nor a copy of the file is read here, and a consumer that needs the bytes reads them
	 * itself by id.
	 *
	 * @param list<int> $ids
	 * @return Item\BlankCollection
	 */
	public function getByIds(array $ids): Item\BlankCollection
	{
		if (empty($ids))
		{
			return new Item\BlankCollection();
		}

		$models = Internal\BlankTable::query()
			->setSelect(['*'])
			->whereIn('ID', $ids)
			->fetchCollection()
		;
		$fileIds = [];
		foreach ($models->getAll() as $model)
		{
			foreach ($model->getFileId() ?? [] as $fileId)
			{
				$fileIds[] = (int)$fileId;
			}
		}

		return $this->extractItemCollectionFromModelCollection(
			modelCollection: $models,
			withFileContent: false,
			fileMetadata: $this->loadFileMetadata($fileIds),
		);
	}

	/**
	 * Light-weight placeholder flag lookup: reads only the HAS_PLACEHOLDERS column instead of
	 * hydrating the whole blank (files and their content) through getById()/extractItemFromModel().
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function hasPlaceholdersById(int $blankId): bool
	{
		if ($blankId < 1)
		{
			return false;
		}

		$blank = Internal\BlankTable::query()
			->setSelect(['HAS_PLACEHOLDERS'])
			->where('ID', $blankId)
			->setLimit(1)
			->fetchObject()
		;

		return $blank?->getHasPlaceholders() ?? false;
	}

	public function getByIdAndValidatePermissions(int $blankId): ?Item\Blank
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}
		$scenario = $this->getBlankScenarioById($blankId);

		$permissionId = $scenario
			? BlankScenario::getSignTemplatesPermissionByScenario($scenario)
			: SignPermissionDictionary::SIGN_TEMPLATES
		;
		$permissionFilter = $this->getFilterForBlankByPermissions(CurrentUser::get()->getId(), $permissionId);
		$model = Internal\BlankTable::query()
			->setSelect(['*'])
			->setFilter($permissionFilter)
			->addFilter('ID', $blankId)
			->setLimit(1)
			->fetchObject()
		;

		return $model === null ? null : $this->extractItemFromModel($model);
	}

	/**
	 * @param array<int, array<string, mixed>>|null $fileMetadata
	 */
	private function extractItemFromModel(
		Internal\Blank $model,
		bool $withFileContent = true,
		?array $fileMetadata = null,
	): Item\Blank
	{
		$fileIds = $model->getFileId() ?? [];
		$files = $withFileContent
			? $this->hydrateFilesWithContent($fileIds)
			: $this->hydrateFilesFromMetadata($fileIds, $fileMetadata ?? $this->loadFileMetadata($fileIds))
		;

		return new Item\Blank(
			title: $model->getTitle(),
			fileCollection: $files,
			status: $model->getStatus(),
			id: $model->getId(),
			dateCreate: $model->getDateCreate(),
			scenario: BlankScenario::getScenarioById($model->getScenario()),
			createdById: $model->getCreatedById(),
			forTemplate:  $model->getForTemplate() ?? false,
			hasPlaceholders: $model->getHasPlaceholders() ?? false,
		);
	}

	/**
	 * @param list<int> $fileIds
	 */
	private function hydrateFilesWithContent(array $fileIds): Item\Fs\FileCollection
	{
		$files = new Item\Fs\FileCollection();
		foreach ($fileIds as $fileId)
		{
			$file = new File($fileId);
			if ($file->isExist())
			{
				$files->addItem(new Item\Fs\File(
					$file->getName(),
					$file->getPath(),
					$file->getType(),
					$file->getId(),
					new Item\Fs\FileContent($file->getContent()),
					$file->isImage()
				));
			}
		}

		return $files;
	}

	/**
	 * Builds the files of a blank out of the b_file row alone. Hydration through
	 * \Bitrix\Sign\File calls CFile::MakeFileArray(), which on a portal with cloud storage
	 * downloads the whole file from the bucket, while a batch consumer needs the id and the name
	 * only and reads the bytes itself when it really has to.
	 *
	 * A blank whose file is gone from the storage comes back with no files at all, even when its
	 * other files are in place: a template served without one of its pages is worse than a template
	 * the caller skips and reports as skipped. All or nothing here also keeps the choice between a
	 * single file and an archive honest - a two-file blank must not turn into a one-file download
	 * because one of the two went missing.
	 *
	 * @param list<int> $fileIds
	 * @param array<int, array<string, mixed>> $fileMetadata
	 */
	private function hydrateFilesFromMetadata(array $fileIds, array $fileMetadata): Item\Fs\FileCollection
	{
		$files = new Item\Fs\FileCollection();
		foreach ($fileIds as $fileId)
		{
			$fileArray = $fileMetadata[$fileId] ?? null;
			if (!is_array($fileArray))
			{
				return new Item\Fs\FileCollection();
			}

			$path = $this->getStoredFilePath($fileArray);
			if ($path !== null && !IO\File::isFileExists($path))
			{
				return new Item\Fs\FileCollection();
			}

			$name = (string)($fileArray['ORIGINAL_NAME'] ?? '');
			if ($name === '')
			{
				$name = (string)($fileArray['FILE_NAME'] ?? '');
			}

			$type = (string)($fileArray['CONTENT_TYPE'] ?? '');
			$file = new Item\Fs\File(
				$name,
				$path === null ? '' : IO\Path::getDirectory($path),
				$type,
				(int)($fileArray['ID'] ?? 0),
				new Item\Fs\FileContent(),
				in_array($type, self::IMAGE_CONTENT_TYPES, true),
			);
			// The size is taken from the row instead of the unread content: a caller weighing the
			// operation before it starts has no other way of knowing it without reading the bytes.
			$file->size = (int)($fileArray['FILE_SIZE'] ?? 0);
			$files->addItem($file);
		}

		return $files;
	}

	/**
	 * @param list<int> $fileIds
	 * @return array<int, array<string, mixed>>
	 */
	protected function loadFileMetadata(array $fileIds): array
	{
		$fileIds = array_values(array_unique(array_filter(
			$fileIds,
			static fn(int $fileId): bool => $fileId > 0,
		)));
		if ($fileIds === [])
		{
			return [];
		}

		$metadata = [];
		$rows = \CFile::GetList([], ['@ID' => $fileIds]);
		while ($row = $rows->Fetch())
		{
			$fileId = (int)($row['ID'] ?? 0);
			if ($fileId > 0)
			{
				$metadata[$fileId] = $row;
			}
		}

		return $metadata;
	}

	/**
	 * Absolute path of the file in the local storage, or null for a file kept in a cloud bucket:
	 * such a file has no local copy to look at, so its row is the only evidence available without
	 * downloading it.
	 *
	 * @param array<string, mixed> $fileArray
	 */
	private function getStoredFilePath(array $fileArray): ?string
	{
		if ((int)($fileArray['HANDLER_ID'] ?? 0) > 0)
		{
			return null;
		}

		$uploadDir = Option::get('main', 'upload_dir', 'upload');

		return IO\Path::combine(
			Application::getDocumentRoot(),
			$uploadDir,
			(string)($fileArray['SUBDIR'] ?? ''),
			(string)($fileArray['FILE_NAME'] ?? ''),
		);
	}

	public function getPublicList(int $limit = 10, int $offset = 0, string $scenario = BlankScenario::B2B): Item\BlankCollection
	{
		if (!Loader::includeModule('crm'))
		{
			return new Item\BlankCollection();
		}

		$filter = $this->getFilterForBlankByPermissions(
			(int)CurrentUser::get()->getId(),
			BlankScenario::getSignTemplatesPermissionByScenario($scenario)
		);

		$filter['=SCENARIO'] = BlankScenario::getMap()[$scenario];
		$filter['=FOR_TEMPLATE'] = 0;

		$collection = Internal\BlankTable::query()
			->setSelect(['TITLE', 'STATUS', 'DATE_CREATE', 'SCENARIO', 'CREATED_BY_ID'])
			->setLimit($limit)
			->setOffset($offset)
			->setFilter($filter)
			->addOrder('ID', 'desc')
			->fetchCollection()
		;

		return $this->extractItemCollectionFromModelCollection($collection);
	}

	public function clone(Item\Blank $blankItem): AddResult
	{
		$result = new AddResult();
		$blankModel = Internal\BlankTable::getById($blankItem->id)
			->fetchObject()
		;

		if (!$blankModel)
		{
			return $result->addError(new Error("Blank with id $blankItem->id dont exist"));
		}
		$now = new DateTime();

		$newBlankModel = new Internal\Blank();
		$result = $newBlankModel
			->setTitle($blankItem->title ?? $blankModel->getTitle())
			->setCreatedById(CurrentUser::get()->getId() ?? 0)
			->setModifiedById(CurrentUser::get()->getId() ?? 0)
			->setDateCreate($now)
			->setDateModify($now)
			->setFileId($blankModel->getFileId())
			->setScenario($blankModel->getScenario())
			->setForTemplate($blankItem->forTemplate)
			->setHasPlaceholders($blankItem->hasPlaceholders)
			->save()
		;

		return $result;
	}

	public function delete(int $blankId): DeleteResult
	{
		return Internal\BlankTable::delete($blankId);
	}

	/**
	 * @param array<int, array<string, mixed>>|null $fileMetadata
	 */
	private function extractItemCollectionFromModelCollection(
		Internal\BlankCollection $modelCollection,
		bool $withFileContent = true,
		?array $fileMetadata = null,
	): Item\BlankCollection
	{
		$models = $modelCollection->getAll();
		$items = array_map(
			fn(Internal\Blank $model): Item\Blank => $this->extractItemFromModel(
				$model,
				$withFileContent,
				$fileMetadata,
			),
			$models
		);

		return new Item\BlankCollection(...$items);
	}

	private function getFilterForBlankByPermissions(int $userId, int $permissionId = SignPermissionDictionary::SIGN_TEMPLATES): array
	{
		$user = UserModel::createFromId($userId);
		$permission = (new RolePermissionService)->getValueForPermission(
			$user->getRoles(),
			$permissionId
		);
		$filter = [];
		$filter['=CREATED_BY_ID'] = null;

		if($permission === \Bitrix\Crm\Service\UserPermissions::PERMISSION_ALL || $user->isAdmin())
		{
			unset($filter['=CREATED_BY_ID']);
		}
		elseif ($permission === \Bitrix\Crm\Service\UserPermissions::PERMISSION_SUBDEPARTMENT)
		{
			unset($filter['=CREATED_BY_ID']);
			$filter['@CREATED_BY_ID'] = $user->getUserDepartmentMembers(true);
		}
		elseif ($permission === \Bitrix\Crm\Service\UserPermissions::PERMISSION_DEPARTMENT)
		{
			unset($filter['=CREATED_BY_ID']);
			$filter['@CREATED_BY_ID'] = $user->getUserDepartmentMembers();
		}
		elseif ($permission === \Bitrix\Crm\Service\UserPermissions::PERMISSION_SELF)
		{
			$filter['=CREATED_BY_ID'] = $user->getUserId();
		}

		return $filter;
	}

	private function getBlankScenarioById(int $blankId): ?string
	{
		$blank = Internal\BlankTable::getById($blankId)
			->fetchObject()
		;

		return $blank ? BlankScenario::getScenarioById($blank->getScenario()) : null;
	}
}
