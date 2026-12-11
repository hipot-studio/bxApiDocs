<?php
/**
 * Created by PhpStorm.
 * User: zg
 * Date: 22.11.2014
 * Time: 18:13
 */

namespace Bitrix\Crm\Integration;

use Bitrix\Crm\Integration\Disk\MailTemplateConnector;
use Bitrix\Crm\Integration\Disk\QuickAccessFileParam;
use Bitrix\Crm\Integration\UI\RichTextFile;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\SystemUser;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Ui\Text;
use Bitrix\Disk\ZipNginx\ArchiveEntry;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\Response\Zip;
use Bitrix\Main\Loader;
use Bitrix\Main\EventResult;
use Bitrix\Main\Web\Uri;

class DiskManager
{
	private static ?QuickAccessFileParam $quickAccessFileParam = null;

	private static function getDefaultSiteID()
	{
		return \Bitrix\Crm\Integration\Main\Site::getPortalSiteId();
	}

	public static function checkFileReadPermission($fileID, $userID = 0)
	{
		$access = self::resolveFileAccess($fileID, $userID);
		if (!$access)
		{
			return false;
		}

		[$file, $securityContext] = $access;

		return $file->canRead($securityContext);
	}

	public static function checkFileDownloadPermission($fileID, $userID = 0)
	{
		try
		{
			$access = self::resolveFileAccess($fileID, $userID);
			if (!$access)
			{
				return false;
			}

			[$file, $securityContext] = $access;

			return self::checkResolvedFileDownloadPermission($file, $securityContext);
		}
		catch (\Throwable $throwable)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($throwable);

			return false;
		}
	}

	private static function checkResolvedFileDownloadPermission(object $file, object $securityContext): bool
	{
		$fileCanDownload = method_exists($file, 'canDownload');
		$securityContextCanDownload = method_exists($securityContext, 'canDownload');

		if ($fileCanDownload !== $securityContextCanDownload)
		{
			return false;
		}

		return $fileCanDownload
			? $file->canDownload($securityContext)
			: $file->canRead($securityContext);
	}

	private static function resolveFileAccess($fileID, $userID): ?array
	{
		if (!static::includeDiskModule())
		{
			return null;
		}

		$file = File::loadById($fileID);
		if (!$file)
		{
			return null;
		}

		$storage = $file->getStorage();
		if (!$storage)
		{
			return null;
		}

		$userID = (int)$userID;
		if ($userID <= 0)
		{
			$userID = \CCrmSecurityHelper::getCurrentUserID();
		}

		return [$file, $storage->getSecurityContext($userID)];
	}

	protected static function includeDiskModule(): bool
	{
		return Loader::includeModule('disk');
	}

	/**
	 * @param int $fileID
	 * @return string
	 */
	public static function getFileName($fileID): string
	{
		if (!Loader::includeModule('disk'))
		{
			return "[{$fileID}]";
		}

		$fileID = (int)$fileID;
		if ($fileID <= 0)
		{
			return "[{$fileID}]";
		}

		$file = File::loadById($fileID);

		return $file ? $file->getName() : "[{$fileID}]";
	}

	public static function getFileInfo($fileID, $checkPermissions = true, $options = null): ?array
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		$fileID = (int)$fileID;
		if ($fileID <= 0)
		{
			return null;
		}

		$file = File::loadById($fileID);
		if (!$file)
		{
			return null;
		}

		if (!is_array($options))
		{
			$options = array();
		}

		$ownerID = $options['OWNER_ID'] ?? 0;
		$ownerTypeID = $options['OWNER_TYPE_ID'] ?? \CCrmOwnerType::Undefined;

		$canRead = true;
		$viewUri = null;
		if ($ownerID > 0 && \CCrmOwnerType::isDefined($ownerTypeID))
		{
			$viewUrlParams = array('fileId' => $fileID, 'ownerTypeId' => $ownerTypeID, 'ownerId' => $ownerID);
			if (isset($options['VIEW_PARAMS']) && is_array($options['VIEW_PARAMS']))
			{
				$viewUrlParams = array_merge($viewUrlParams, $options['VIEW_PARAMS']);
			}
			$viewUri = new Uri('/bitrix/tools/crm_show_file.php');
			$viewUri->addParams($viewUrlParams);

			if (isset($options['USE_ABSOLUTE_PATH']) && $options['USE_ABSOLUTE_PATH'])
			{
				$viewUri->toAbsolute();
			}
		}
		elseif ($checkPermissions)
		{
			$securityContext = $file->getStorage()?->getSecurityContext(\CCrmSecurityHelper::getCurrentUserID());
			$canRead =
				$securityContext !== null
				&& $file->canRead($securityContext)
			;
			if ($canRead)
			{
				$viewUrl = Driver::getInstance()->getUrlManager()->getUrlForDownloadFile($file);
				$viewUri = new Uri($viewUrl);
			}
		}

		$isSupportedFile = TypeFile::isImage($file) || TypeFile::isVideo($file);
		if (
			isset($viewUri)
			&& $isSupportedFile
		)
		{
			self::getQuickAccessFileParam()->add($viewUri, $file);

			$previewUrl = clone $viewUri;
			$previewUrl->addParams(['preview' => 'Y']);
		}

		return [
			'ID' => $fileID,
			'FILE_ID' => $file->getFileId(),
			'NAME' => $file->getName(),
			'SIZE' => \CFile::FormatSize($file->getSize()),
			'BYTES' => $file->getSize(),
			'CAN_READ' => $canRead,
			'VIEW_URL' => isset($viewUri) ? $viewUri->getUri() : '',
			'PREVIEW_URL' => isset($previewUrl) ? $previewUrl->getUri() : '',
		];
	}

	public static function makeFileArray($fileID)
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		/** @var File $file */
		$file = File::loadById($fileID);
		if (!$file)
		{
			return null;
		}

		$originalFileID = $file->getFileId();
		if ($originalFileID <= 0)
		{
			return null;
		}

		$fileData = \CFile::MakeFileArray($originalFileID);
		$fileData['ORIGINAL_NAME'] = $file->getName();

		return $fileData;
	}

	/**
	 * @param string $siteId
	 * @return \Bitrix\Disk\Storage|null
	 */
	public static function getStorage($siteID = '')
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		if ($siteID === '')
		{
			$siteID = self::getDefaultSiteID();
		}

		return Driver::getInstance()->getStorageByCommonId('shared_files_' . $siteID);
	}

	/**
	 * @param int $typeID
	 * @param string $siteID
	 * @param bool $useMonthFolders
	 * @return \Bitrix\Disk\Folder|null
	 */
	public static function ensureFolderCreated($typeID, $siteID = '', $useMonthFolders = false)
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		if (!StorageFileType::isDefined($typeID))
		{
			return null;
		}

		if ($siteID === '')
		{
			$siteID = self::getDefaultSiteID();
		}

		$xmlID = StorageFileType::getFolderXmlID($typeID);
		$name = StorageFileType::getFolderName($typeID);

		$storage = self::getStorage($siteID);
		if (!$storage)
		{
			return null;
		}

		$folderModel = static::loadFolderModel($storage, $storage, $typeID, $xmlID, $name);
		if ($folderModel && $useMonthFolders)
		{
			$subFolderName = date('Y-m');
			$subFolderXmlID = $xmlID . '_' . $subFolderName;

			return static::loadFolderModel($storage, $folderModel, $typeID, $subFolderXmlID, $subFolderName);
		}

		return $folderModel;
	}

	/**
	 * @param \Bitrix\Disk\Storage $storage
	 * @param \Bitrix\Disk\Storage|\Bitrix\Disk\Folder $parent
	 * @param int $typeID
	 * @param string $xmlID
	 * @param string $name
	 * @return Folder|null
	 */
	protected static function loadFolderModel($storage, $parent, $typeID, $xmlID, $name)
	{
		$parentIsStorage = ($parent === $storage);
		$folderModel = Folder::load(
			array(
				'STORAGE_ID' => $storage->getId(),
				'PARENT_ID' => $parentIsStorage ? $parent->getRootObjectId() : $parent->getId(),
				'DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
				'=XML_ID' => $xmlID,
			)
		);

		if (!$folderModel)
		{
			$rights = array();
			if ($typeID === StorageFileType::EmailAttachment)
			{
				$specificRights =
					Driver::getInstance()->getRightsManager()->getSpecificRights($storage->getRootObject());
				foreach ($specificRights as $right)
				{
					unset($right['ID'], $right['DOMAIN'], $right['OBJECT_ID']);
					$right['NEGATIVE'] = true;
					$rights[] = $right;
				}
			}

			$data = array(
				'NAME' => $name,
				'XML_ID' => $xmlID,
				'CREATED_BY' => SystemUser::SYSTEM_USER_ID,
			);
			if ($parentIsStorage)
			{
				$folderModel = $parent->addFolder($data, $rights, true);
			}
			else
			{
				$folderModel = $parent->addSubFolder($data, $rights, true);
			}
		}

		return $folderModel;
	}

	/**
	 * @param array $fileData
	 * @param string $siteID
	 * @return int|false
	 */
	public static function saveEmailAttachment(array $fileData, $siteID = '', $params = array())
	{
		$params['TYPE_ID'] = StorageFileType::EmailAttachment;

		return self::saveFile($fileData, $siteID, $params);
	}

	/**
	 * @param array $fileData
	 * @param string $siteID
	 * @param array $params
	 * @return int|false
	 */
	public static function saveFile(array $fileData, $siteID = '', $params = array())
	{
		if (!(IsModuleInstalled('disk')
			&& Loader::includeModule('disk')))
		{
			return false;
		}

		if ($siteID === '')
		{
			$siteID = self::getDefaultSiteID();
		}

		if (!is_array($params))
		{
			$params = array();
		}

		$typeID = isset($params['TYPE_ID']) ? (int)$params['TYPE_ID'] : StorageFileType::Undefined;
		if (!StorageFileType::IsDefined($typeID))
		{
			$typeID = StorageFileType::EmailAttachment;
		}

		$useMonthFolders = isset($params['USE_MONTH_FOLDERS']) && (bool)$params['USE_MONTH_FOLDERS'];
		$folder = self::ensureFolderCreated($typeID, $siteID, $useMonthFolders);
		if (!$folder)
		{
			return false;
		}

		$userID = isset($params['USER_ID']) ? (int)$params['USER_ID'] : 0;
		if ($userID <= 0)
		{
			$userID = \CCrmSecurityHelper::GetCurrentUserID();
		}
		if ($userID <= 0)
		{
			$userID = SystemUser::SYSTEM_USER_ID;
		}

		$file = $folder->addFile(
			array(
				'NAME' => Text::correctFilename($fileData['ORIGINAL_NAME']),
				'FILE_ID' => (int)$fileData['ID'],
				'SIZE' => (int)$fileData['FILE_SIZE'],
				'CREATED_BY' => $userID,
			),
			[],
			true);

		return $file ? $file->getId() : false;
	}

	public static function OnDiskFileDelete($objectID, $deletedByUserID)
	{
		$objectID = (int)$objectID;
		if ($objectID <= 0)
		{
			return;
		}

		\CCrmActivity::HandleStorageElementDeletion(StorageType::Disk, $objectID);
		\CCrmQuote::HandleStorageElementDeletion(StorageType::Disk, $objectID);
	}

	public static function onAfterDeleteAttachedObject(\Bitrix\Main\Event $event): void
	{
		$attached = $event->getParameter('attachedObject');
		if (is_array($attached))
		{
			if (!(new RichTextFile\Disk\DiskAttachmentCleaner())->removeDeletedAttachment($attached))
			{
				RichTextFile\Disk\DiskAttachmentCleaner::scheduleDeletedAttachmentRetry($attached);
			}
		}
	}

	/**
	 * @param string $name
	 * @param array $fileIds
	 * @return Zip\Archive|null
	 * @throws \Bitrix\Main\LoaderException
	 * @throws \Bitrix\Main\NotImplementedException
	 */
	public static function buildArchive(string $name, array $fileIds)
	{
		if (!Loader::includeModule('disk'))
		{
			return null;
		}

		$archive = new Zip\Archive($name);
		foreach ($fileIds as $fileId)
		{
			$file = File::loadById($fileId);
			if (!$file)
			{
				continue;
			}

			$archive->addEntry(ArchiveEntry::createFromFileModel($file));
		}

		return $archive;
	}

	public static function isModZipEnabled(): bool
	{
		if (!Loader::includeModule('disk'))
		{
			return false;
		}

		return \Bitrix\Disk\ZipNginx\Configuration::isEnabled();
	}

	public static function writeFileToResponse($fileID, $options = array())
	{
		if (!Loader::includeModule('disk'))
		{
			return;
		}

		$file = File::loadById($fileID);
		if (!$file)
		{
			return;
		}
		$fileData = $file->getFile();
		if (!$fileData)
		{
			return;
		}

		if (!empty($options['preview']))
		{
			$tmpFile = \CFile::resizeImageGet(
				$fileData,
				['width' => 100, 'height' => 100],
				BX_RESIZE_IMAGE_EXACT,
				true,
				false,
				true
			);

			if ($tmpFile['src'] && $tmpFile['width'] > 0 && $tmpFile['height'] > 0)
			{
				$fileData['FILE_SIZE'] = $tmpFile['size'];
				$fileData['SRC'] = $tmpFile['src'];
			}
		}

		\CFile::viewByUser($fileData,
			['force_download' => false, 'cache_time' => 0, 'attachment_name' => $file->getName()]);
	}

	/**
	 * Returns available entities for tasks module
	 * @return EventResult
	 */
	public static function onBuildConnectorList()
	{
		return new EventResult(EventResult::SUCCESS, [
			'CRM_RICH_TEXT_DISK_SNAPSHOT' => [
				'ENTITY_TYPE' => 'crm_rich_text_disk_snapshot',
				'MODULE_ID' => 'crm',
				'CLASS' => RichTextFile\Disk\SnapshotConnector::className(),
			],
			'CRM_RICH_TEXT_DISK' => [
				'ENTITY_TYPE' => 'crm_rich_text_disk',
				'MODULE_ID' => 'crm',
				'CLASS' => RichTextFile\Disk\Connector::className(),
			],
			'TASK' => [
				'ENTITY_TYPE' => 'crm_timeline', // should match entity type from user fields: CRM_TIMELINE
				'MODULE_ID' => 'crm',
				'CLASS' => Disk\CommentConnector::className(),
			],
			'CRM_MAIL_TEMPLATE' => [
				'ENTITY_TYPE' => 'crm_mail_template', // should match entity type from user fields: CRM_TIMELINE
				'MODULE_ID' => 'crm',
				'CLASS' => MailTemplateConnector::className(),
			],
			'CRM_QUOTE' => [
				'ENTITY_TYPE' => 'crm_quote',
				'MODULE_ID' => 'crm',
				'CLASS' => Disk\QuoteConnector::className(),
			],
		]);
	}

	private static function getQuickAccessFileParam(): QuickAccessFileParam
	{
		if (self::$quickAccessFileParam === null)
		{
			self::$quickAccessFileParam = new QuickAccessFileParam();
		}

		return self::$quickAccessFileParam;
	}
}
