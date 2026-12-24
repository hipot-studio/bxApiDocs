<?php

declare(strict_types=1);

namespace Bitrix\Disk\Controller;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Destination\DestinationStorageProvider;
use Bitrix\Disk\Destination\FolderListProvider;
use Bitrix\Disk\Destination\StorageTariffRestriction;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Ui\FilesTerminology;
use Bitrix\Disk\Internals\Engine\Controller;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Disk\Storage;
use Bitrix\Main\Data\ManagedCache;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectException;

// The phrases are those of the destination surface: the same codes, the same texts.
Loc::loadMessages(__DIR__ . '/Destination.php');

/**
 * Read-only surface of the destination picker for choosing a folder with nothing to carry there.
 * A row is weighed by reading alone (@see FolderListProvider::getPickFolders).
 */
class DestinationPick extends Controller
{
	private const STATUS_FORBIDDEN = '403 Forbidden';
	private const STATUS_NOT_FOUND = '404 Not Found';

	private const ERROR_MESSAGES = [
		Destination::ERROR_FEATURE_DISABLED => 'DISK_DESTINATION_ERROR_FEATURE_DISABLED',
		Destination::ERROR_ACCESS_DENIED => 'DISK_DESTINATION_ERROR_ACCESS_DENIED',
		Destination::ERROR_FOLDER_GONE => 'DISK_DESTINATION_ERROR_FOLDER_GONE',
		Destination::ERROR_STORAGE_GONE => 'DISK_DESTINATION_ERROR_STORAGE_GONE',
		Destination::ERROR_STORAGE_RESTRICTED => 'DISK_DESTINATION_ERROR_STORAGE_RESTRICTED',
	];

	private const GROUP_TITLES = [
		DestinationStorageProvider::SECTION_USER => 'DISK_DESTINATION_GROUP_USER',
		DestinationStorageProvider::SECTION_COMMON => 'DISK_DESTINATION_GROUP_COMMON',
		DestinationStorageProvider::SECTION_GROUP => 'DISK_DESTINATION_GROUP_GROUP',
		DestinationStorageProvider::SECTION_COLLAB => 'DISK_DESTINATION_GROUP_COLLAB',
	];

	public function configureActions(): array
	{
		return [
			'getStorages' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
			'listFolders' => [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\CloseSession(),
				],
			],
		];
	}

	/**
	 * Returns the storages of the user grouped by section.
	 *
	 * @param CurrentUser $currentUser
	 * @return array|HttpResponse
	 */
	public function getStoragesAction(CurrentUser $currentUser): array|HttpResponse
	{
		if (!Configuration::isDestinationPickerEnabled())
		{
			return $this->createErrorResponse(Destination::ERROR_FEATURE_DISABLED, self::STATUS_FORBIDDEN);
		}

		$groups = $this->createStorageProvider()->getGroupedStorages((int)$currentUser->getId());

		return [
			'groups' => $this->localizeGroups($groups),
		];
	}

	/**
	 * Returns the sub-folders of a folder, each with the verdict of a pick.
	 *
	 * @param CurrentUser $currentUser
	 * @param ManagedCache $managedCache
	 * @param int $folderId
	 * @return array|HttpResponse
	 */
	public function listFoldersAction(
		CurrentUser $currentUser,
		ManagedCache $managedCache,
		int $folderId,
	): array|HttpResponse
	{
		if (!Configuration::isDestinationPickerEnabled())
		{
			return $this->createErrorResponse(Destination::ERROR_FEATURE_DISABLED, self::STATUS_FORBIDDEN);
		}

		$folder = $this->resolveRealFolder($this->loadFolder($folderId));
		if ($folder === null)
		{
			return $this->createErrorResponse(Destination::ERROR_FOLDER_GONE, self::STATUS_NOT_FOUND);
		}

		$storage = $folder->getStorage();
		if (!$storage instanceof Storage)
		{
			return $this->createErrorResponse(Destination::ERROR_STORAGE_GONE, self::STATUS_NOT_FOUND);
		}

		if ($this->createTariffRestriction()->isRestricted($storage))
		{
			return $this->createErrorResponse(Destination::ERROR_STORAGE_RESTRICTED, self::STATUS_FORBIDDEN);
		}

		$userId = (int)$currentUser->getId();
		if (!$folder->canRead($this->getSecurityContext($storage, $userId)))
		{
			return $this->createErrorResponse(Destination::ERROR_ACCESS_DENIED, self::STATUS_FORBIDDEN);
		}

		return [
			'items' => $this->createFolderListProvider($userId, $managedCache)->getPickFolders($folder),
		];
	}

	protected function loadFolder(int $folderId): ?Folder
	{
		return Folder::loadById($folderId, ['STORAGE']);
	}

	protected function loadRealFolder(Folder $folder): ?Folder
	{
		try
		{
			$realFolder = $folder->getRealObject();
		}
		catch (ObjectException)
		{
			return null;
		}

		return $realFolder instanceof Folder ? $realFolder : null;
	}

	protected function getSecurityContext(Storage $storage, int $userId): SecurityContext
	{
		return $storage->getSecurityContext($userId);
	}

	protected function createStorageProvider(): DestinationStorageProvider
	{
		return new DestinationStorageProvider();
	}

	protected function createFolderListProvider(int $userId, ManagedCache $managedCache): FolderListProvider
	{
		return new FolderListProvider($userId, $managedCache);
	}

	protected function createTariffRestriction(): StorageTariffRestriction
	{
		return new StorageTariffRestriction();
	}

	/**
	 * A link answers for the folder it points at; a link to nothing is no folder at all.
	 */
	private function resolveRealFolder(?Folder $folder): ?Folder
	{
		if ($folder === null || $folder->isDeleted())
		{
			return null;
		}

		$realFolder = $this->loadRealFolder($folder);

		return $realFolder === null || $realFolder->isDeleted() ? null : $realFolder;
	}

	private function localizeGroups(array $groups): array
	{
		$localizedGroups = [];
		foreach ($groups as $group)
		{
			$titleCode = self::GROUP_TITLES[$group['type']] ?? '';
			$localizedGroups[] = [
				'type' => $group['type'],
				'title' => $titleCode === '' ? '' : (string)FilesTerminology::getMessage($titleCode),
				'storages' => $group['storages'],
			];
		}

		return $localizedGroups;
	}

	private function createErrorResponse(string $code, string $status): HttpResponse
	{
		$message = (string)Loc::getMessage(self::ERROR_MESSAGES[$code]);

		return AjaxJson::createError(new ErrorCollection([new Error($message, $code)]))->setStatus($status);
	}
}
