<?php

namespace Bitrix\Disk\Controller;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Internal\Service\Audit\AuditBulkOperation;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Disk;
use Bitrix\Disk\UrlManager;
use Bitrix\Disk\ZipNginx;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ErrorCollection;

class CommonActions extends BaseObject
{
	public function configureActions()
	{
		$configureActions = parent::configureActions();
		$configureActions['moveCollection'] = [
			'-prefilters' => [ActionFilter\HttpMethod::class],
			'+prefilters' => [new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])],
		];

		$configureActions['search'] = [
			'class' => Disk\Controller\Action\SearchAction::class,
			'+prefilters' => [
				new ActionFilter\CloseSession(),
			],
		];

		$configureActions['getArchiveLink'] = [
			'-prefilters' => [
				ActionFilter\HttpMethod::class,
			],
			'+prefilters' => [
				new ActionFilter\HttpMethod(
					[ActionFilter\HttpMethod::METHOD_POST],
				),
				new Disk\Internals\Engine\ActionFilter\HumanReadableError(),
			],
		];

		$configureActions['downloadArchive'] = [
			'-prefilters' => [
				ActionFilter\Csrf::class,
				ActionFilter\Authentication::class,
			],
			'+prefilters' => [
				new ActionFilter\Authentication(true),
				new Disk\Internals\Engine\ActionFilter\HumanReadableError(),
				new Disk\Internals\Engine\ActionFilter\CheckArchiveSignature(),
				new ActionFilter\CloseSession(),
			],
		];

		return $configureActions;
	}

	public function searchItemsAction(string $search, CurrentUser $currentUser): array
	{
		$storageFileFinder = new Disk\Search\StorageFileFinder($currentUser->getId());
		$objects = $storageFileFinder->findModelsByText($search);

		return [
			'items' => $objects,
		];
	}

	public function resolveFolderPathAction(
		string $entityType,
		string $entityId,
		string $path,
		CurrentUser $currentUser,
	): ?array
	{
		$result = (new UrlManager())->resolveFolderPath($entityType, $entityId, $path, $currentUser);
		if (!$result->isSuccess())
		{
			$this->addError($result->getError());

			return null;
		}

		return $result->getData();
	}

	public function getRightsAction(Disk\BaseObject $object, CurrentUser $currentUser): ?array
	{
		$rightsManager = Driver::getInstance()->getRightsManager();
		$storage = $object->getStorage();

		if (!$storage)
		{
			$this->addError(new Error('Could not find storage for object.'));

			return null;
		}

		$securityContext = $storage->getSecurityContext($currentUser->getId());
		$rights = $rightsManager->getAvailableActions($object, $securityContext);

		return [
			'rights' => $rights,
		];
	}

	public function getAction(Disk\BaseObject $object)
	{
		return $this->get($object);
	}

	public function getByIdsAction(
		Disk\Type\ObjectCollection $objectCollection,
	): array
	{
		$items = [];

		foreach ($objectCollection as $object)
		{
			$items[] = $this->get($object);
		}

		return [
			'items' => $items,
		];
	}

	public function renameAction(
		Disk\BaseObject $object,
		string $newName,
		bool $autoCorrect = false,
		bool $generateUniqueName = false,
	) {
		return $this->rename($object, $newName, $autoCorrect, $generateUniqueName);
	}

	public function moveAction(Disk\BaseObject $object, Disk\Folder $toFolder)
	{
		return $this->move($object, $toFolder);
	}

	public function moveCollectionAction(array $objectIds, Disk\Folder $toFolder): ?array
	{
		$ids = [];
		foreach ($objectIds as $value)
		{
			$id = is_int($value) || is_string($value) ? (int)$value : 0;
			if ($id <= 0 || (string)$id !== (string)$value)
			{
				$this->addDeniedError();

				return null;
			}

			$ids[$id] = $id;
		}

		if ($ids === [] || !array_is_list($objectIds))
		{
			$this->addDeniedError();

			return null;
		}

		$targetFolderId = (int)$toFolder->getRealObjectId();

		return AuditBulkOperation::run(
			AuditEventCode::BulkMoved,
			(int)$this->getCurrentUser()->getId(),
			function (AuditBulkOperation $audit) use ($ids, $toFolder, $targetFolderId): array {
				$items = [];
				foreach ($ids as $id)
				{
					$object = Disk\BaseObject::loadById($id);
					$oldParentId = (int)$object?->getParentId();
					$errors = new ErrorCollection();
					try
					{
						$movedObject = $this->moveObject($object, $toFolder, $errors);
					}
					catch (\Throwable $exception)
					{
						Application::getInstance()->getExceptionHandler()->writeToLog($exception);

						// An after-move handler can throw after the object has changed folders.
						$movedObject = Disk\BaseObject::loadById($id);
						if ($oldParentId === $targetFolderId || (int)$movedObject?->getParentId() !== $targetFolderId)
						{
							$movedObject = null;
						}
					}
					if ($movedObject === null && count($errors) === 0)
					{
						$errors[] = new Error('', 'move_failed');
					}
					elseif ($movedObject !== null && $oldParentId !== (int)$movedObject->getParentId())
					{
						$audit->addCompletedObjects();
					}

					$items[] = [
						'objectId' => $id,
						'errors' => array_map(
							static fn(\Bitrix\Main\Error $error): array => [
								'code' => (string)$error->getCode(),
								'message' => $error->getMessage(),
							],
							$errors->toArray(),
						),
					];
				}

				return ['items' => $items];
			},
			$targetFolderId,
		);
	}

	public function copyToAction(Disk\BaseObject $object, Disk\Folder $toFolder)
	{
		return $this->copyTo($object, $toFolder);
	}

	public function markDeletedAction(Disk\BaseObject $object)
	{
		$this->markDeleted($object);
	}

	public function deleteAction(Disk\BaseObject $object)
	{
		if ($object instanceof Disk\File)
		{
			$this->deleteFile($object);
		}
		else
		{
			$this->deleteFolder($object);
		}
	}

	public function restoreAction(Disk\BaseObject $object)
	{
		return $this->restore($object);
	}

	public function restoreCollectionAction(Disk\Type\ObjectCollection $objectCollection)
	{
		$currentUserId = (int)$this->getCurrentUser()->getId();

		return AuditBulkOperation::run(
			AuditEventCode::BulkRestored,
			$currentUserId,
			function (AuditBulkOperation $audit) use ($objectCollection, $currentUserId): array {
				$restoredIds = [];
				foreach ($objectCollection as $object)
				{
					/** @var Disk\BaseObject $object */
					$storage = $object->getStorage();
					$securityContext = $storage->getSecurityContext($currentUserId);
					if (!$object->canRestore($securityContext))
					{
						continue;
					}

					$original = $object->getRealObject();
					$wasDeleted = $original?->isDeleted();
					if (!$object->restore($currentUserId))
					{
						$this->errorCollection->add($object->getErrors());

						continue;
					}
					$this->addErrorsOfRestoredObject($object);
					$restoredIds[] = $object->getRealObjectId();

					if ($wasDeleted && !$original->isDeleted())
					{
						$audit->addCompletedObjects(storage: $storage);
					}
				}

				return ['restoredObjectIds' => $restoredIds];
			},
		);
	}

	public function generateExternalLinkAction(Disk\BaseObject $object)
	{
		return $this->generateExternalLink($object);
	}

	public function disableExternalLinkAction(Disk\BaseObject $object)
	{
		return $this->disableExternalLink($object);
	}

	public function getExternalLinkAction(Disk\BaseObject $object)
	{
		return $this->getExternalLink($object);
	}

	public function getAllowedOperationsRightsAction(Disk\BaseObject $object)
	{
		return $this->getAllowedOperationsRights($object);
	}

	public function getArchiveLinkAction(Disk\Type\ObjectCollection $objectCollection): ?array
	{
		$verdict = $this->canDownloadArchiveObjects($objectCollection);
		if (!$verdict?->allowed)
		{
			$this->addError($verdict?->getError() ?? new Error('Could not download archive.'));

			return null;
		}

		$uri = $this->getActionUri(
			'downloadArchive',
			[
				'objectCollection' => $objectCollection->getIds(),
				'signature' => Disk\Security\ParameterSigner::getArchiveSignature($objectCollection->getIds()),
			],
		);

		return [
			'downloadArchiveUri' => $uri,
			'skippedCount' => $verdict->skippedFileCount,
		];
	}

	public function checkFileLimitAction(Disk\Type\ObjectCollection $objectCollection)
	{
		$isFileLimitExceeded = false;

		$userId = $this->getCurrentUser()?->getId();
		if (ZipNginx\Archive::isFileLimitExceededByObjects($objectCollection, $userId))
		{
			$isFileLimitExceeded = true;
		}

		return [
			'isFileLimitExceeded' => $isFileLimitExceeded,
		];
	}

	public function downloadArchiveAction(Disk\Type\ObjectCollection $objectCollection): ?ZipNginx\Archive
	{
		$archiveName = 'archive' . date('y-m-d');
		$userId = $this->getCurrentUser()?->getId();

		$verdict = $this->canDownloadArchiveObjects($objectCollection);
		if (!$verdict?->allowed)
		{
			$this->addError($verdict?->getError() ?? new Error('Could not download archive.'));

			return null;
		}

		return ZipNginx\Archive::createByObjects($archiveName, $objectCollection, $userId);
	}

	protected function canDownloadArchiveObjects(
		Disk\Type\ObjectCollection $objectCollection,
		bool $shouldCheckDescendants = true,
	): ?Disk\Internal\Service\Archive\ArchiveDownloadVerdict
	{
		$userId = $this->getCurrentUser()?->getId();

		if (!$userId)
		{
			return null;
		}

		return $this->getArchiveDownloadAccessChecker()->inspectObjects(
			objects: $objectCollection->toArray(),
			securityContextResolver: static fn(Disk\BaseObject $object) => $object->getStorage()?->getSecurityContext($userId),
			shouldCheckDescendants: $shouldCheckDescendants,
			shouldFollowFolderLinks: true,
		);
	}

	protected function getArchiveDownloadAccessChecker(): Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker
	{
		return new Disk\Internal\Service\Archive\ArchiveDownloadAccessChecker();
	}

	public function listRecentlyUsedAction()
	{
		$recentlyUsedManager = Driver::getInstance()->getRecentlyUsedManager();

		return [
			'files' => $recentlyUsedManager->getFileModelListByUser($this->getCurrentUser()),
		];
	}
}
