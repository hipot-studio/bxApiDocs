<?php

namespace Bitrix\Disk\Uf;

use Bitrix\Disk\Analytics\DiskAnalytics;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Integration\Collab\FileTransferToCollab;
use Bitrix\Disk\Internal\Service\UnifiedLink\AttachedFileEditRestriction;
use Bitrix\Disk\Search\ContentManager;
use Bitrix\Disk\SystemUser;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\User;
use Bitrix\Main\Analytics\AnalyticsEvent;
use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Disk\Internals\AttachedViewTypeTable;

Loc::loadMessages(__FILE__);

final class FileUserType
{
	const ERROR_COULD_NOT_FIND_ATTACHED_OBJECT = 'DISK_FUT_22002';

	const USER_TYPE_ID = 'disk_file';
	const TYPE_NEW_OBJECT = 2;
	const TYPE_ALREADY_ATTACHED = 3;
	const NEW_FILE_PREFIX = 'n';

	private static $templateTypeCache = [];

	/** @var File[]  */
	protected static $loadedFiles = [];
	/** @var array */
	private static $valuesAllowEditByEntityType = [];

	public static function getUserTypeDescription()
	{
		return [
			"USER_TYPE_ID" => static::USER_TYPE_ID,
			"CLASS_NAME" => __CLASS__,
			"DESCRIPTION" => Loc::getMessage('DISK_FILE_USER_TYPE_NAME'),
			"BASE_TYPE" => "int",
			"TAG" => [
				"DISK FILE ID",
				"DOCUMENT ID"
			]
		];
	}

	public static function getDBColumnType($userField)
	{
		$connection = \Bitrix\Main\Application::getConnection();
		$helper = $connection->getSqlHelper();
		return $helper->getColumnTypeByField(new \Bitrix\Main\ORM\Fields\IntegerField('x'));
	}

	public static function prepareSettings($userField)
	{
		if (!is_array($userField))
		{
			$userField = [];
		}

		$iblockId = null;
		$sectionId = null;
		if (isset($userField["SETTINGS"]["IBLOCK_ID"]))
		{
			$iblockId = (int)$userField["SETTINGS"]["IBLOCK_ID"];
		}
		if (isset($userField["SETTINGS"]["SECTION_ID"]))
		{
			$sectionId = (int)$userField["SETTINGS"]["SECTION_ID"];
		}

		return [
			"IBLOCK_ID" => $iblockId,
			"SECTION_ID" => $sectionId,
			"UF_TO_SAVE_ALLOW_EDIT" => $userField["SETTINGS"]["UF_TO_SAVE_ALLOW_EDIT"] ?? false,
		];
	}

	public static function getSettingsHTML($userField, $htmlControl, $varsFromForm)
	{
		return "&nbsp;";
	}

	public static function getEditFormHTML($userField, $htmlControl)
	{
		return self::renderAttachedFilesForEditForm($userField['VALUE'], (string)($htmlControl['NAME'] ?? ''));
	}

	/**
	 * Uploading a file is not supported in the admin form, so the field shows the attached files only.
	 * Their ids are kept in hidden inputs so that saving the form does not detach them.
	 */
	public static function getEditFormHTMLMulty($userField, $htmlControl)
	{
		return self::renderAttachedFilesForEditForm($userField['VALUE'], (string)($htmlControl['NAME'] ?? ''));
	}

	private static function renderAttachedFilesForEditForm($values, string $inputName): string
	{
		$html = '';
		if (!is_array($values))
		{
			$values = [$values];
		}

		$urlManager = Driver::getInstance()->getUrlManager();
		foreach ($values as $value)
		{
			if (!$value)
			{
				continue;
			}

			[$type, $realValue] = self::detectType($value);
			if ($type === self::TYPE_ALREADY_ATTACHED)
			{
				$attachedObject = AttachedObject::loadById($realValue, ['OBJECT']);
				$file = $attachedObject?->getObject();
				if (!$file)
				{
					continue;
				}

				$name = htmlspecialcharsbx($file->getName());
				$size = \CFile::formatSize($file->getSize());

				$html .= '<br/><a href="' .
					$urlManager->getUrlUfController('download', ['attachedId' => $realValue])
				. '">' . $name . ' (' . $size .  ')</a>';

				if ($inputName !== '')
				{
					$html .= '<input type="hidden" name="' . htmlspecialcharsbx($inputName) . '" value="'
						. $realValue . '">';
				}
			}
		}

		return $html;
	}

	public static function getFilterHTML($userField, $htmlControl)
	{
		return '&nbsp;';
	}

	public static function getAdminListViewHTML($userField, $htmlControl)
	{
		$values = $htmlControl['VALUE'] ?? $userField['VALUE'] ?? null;
		if (!is_array($values))
		{
			$values = [$values];
		}

		$links = [];
		$urlManager = Driver::getInstance()->getUrlManager();
		foreach ($values as $value)
		{
			if (!$value)
			{
				continue;
			}

			[$type, $realValue] = self::detectType($value);
			if ($type !== self::TYPE_ALREADY_ATTACHED || $realValue <= 0)
			{
				continue;
			}

			$file = AttachedObject::loadById($realValue, ['OBJECT'])?->getObject();
			if (!$file)
			{
				continue;
			}

			$links[] = '<a href="' . $urlManager->getUrlUfController('download', ['attachedId' => $realValue]) . '">'
				. htmlspecialcharsbx($file->getName()) . '</a>';
		}

		return $links ? implode('<br/>', $links) : '&nbsp;';
	}

	public static function getAdminListEditHTML($userField, $htmlControl)
	{
		return "&nbsp;";
	}

	public static function getAdminListEditHTMLMulty($userField, $htmlControl)
	{
		return "&nbsp;";
	}

	public static function getCustomData(array $userField, int $entityValueId): array
	{
		if ($entityValueId > 0)
		{
			return [
				"PHOTO_TEMPLATE" => self::getTemplateType(['arUserField' => [
					'ENTITY_ID' => $userField['ENTITY_ID'],
					'ENTITY_VALUE_ID' => $entityValueId,
				]]),
			];
		}

		return [];
	}

	public static function onSearchIndex($userField)
	{
		$values = $userField['VALUE'];
		if (!is_array($values))
		{
			$values = [$userField['VALUE']];
		}

		$objects = [];
		$fileIdsForLoad = [];
		$attachedIdsForLoad = [];

		foreach ($values as $value)
		{
			[$type, $realValue] = self::detectType($value);
			if ($type === self::TYPE_NEW_OBJECT)
			{
				if (self::isLoadedFile($realValue))
				{
					$objects[] = self::getFileById($realValue);
				}
				else
				{
					$fileIdsForLoad[] = $realValue;
				}
			}
			else
			{
				$attachedIdsForLoad[] = $realValue;
			}
		}

		if ($attachedIdsForLoad)
		{
			$attachedObjects = AttachedObject::getModelList([
				'with' => ['OBJECT'],
				'filter' => [
					'ID' => $attachedIdsForLoad
				],
			]);
			foreach ($attachedObjects as $attachedObject)
			{
				$objects[] = $attachedObject->getObject();
			}
		}

		if ($fileIdsForLoad)
		{
			$files = File::getModelList([
				'filter' => [
					'ID' => $fileIdsForLoad
				],
			]);
			foreach ($files as $file)
			{
				$objects[] = $file;
			}
		}

		$contentManager = new ContentManager();
		$storedContents = $contentManager->getFilesContentFromIndex(
			array_filter($objects, static fn($object) => $object instanceof File)
		);

		$searchData = [];
		foreach ($objects as $object)
		{
			$searchData[] =
				($object instanceof File ? ($storedContents[$object->getId()] ?? null) : null)
				?: $contentManager->getObjectContent($object)
			;
		}

		return implode("\r\n", $searchData);
	}

	public static function onBeforeSaveAll($userField, $values, $userId = false)
	{
		if (!is_array($values))
		{
			$values = [];
		}

		if ($values)
		{
			static $alreadyRunDetach = [];
			if (!isset($alreadyRunDetach[$userField['FIELD_NAME'] . '|' . $userField['ENTITY_VALUE_ID']]))
			{
				$alreadyRunDetach[$userField['FIELD_NAME'] . '|' . $userField['ENTITY_VALUE_ID']] = true;
				if ($userField['VALUE'])
				{
					$alreadyExistsValues = $userField['VALUE'];
					if (!is_array($alreadyExistsValues))
					{
						$alreadyExistsValues = [$userField['VALUE']];
					}

					$needToDetach = array_diff($alreadyExistsValues, $values);
					Driver::getInstance()->getUserFieldManager()->detachOwnAttachedObjects(
						$needToDetach,
						$userField['ENTITY_ID'],
						(int)($userField['ENTITY_VALUE_ID'] ?? 0),
					);
				}
			}
		}

		$valuesToInsert = [];
		foreach($values as $value)
		{
			if (!empty($value))
			{
				$valuesToInsert[] = (int)self::onBeforeSave($userField, $value, $userId);
			}
		}

		$userFieldManager = Driver::getInstance()->getUserFieldManager();


		$entityType = $userField['ENTITY_ID'];
		$templateType = Application::getInstance()->getContext()->getRequest()->getPost(
			$userFieldManager->getInputNameForTemplateView($entityType)
		);

		// Live Feed disguises forums comments as social network comments.
		// When you add a new comment for a task/event,
		// Live Feed creates a forum message and then creates a log entry.
		// see CSocNetLogComments::Add,
		// see CSocNetLogTools::AddComment_Tasks, CSocNetLogTools::AddComment_Forum
		if ($templateType === null && ($entityType === 'FORUM_MESSAGE' || $entityType === 'SONET_COMMENT'))
		{
			$entityType = $entityType === 'FORUM_MESSAGE' ? 'SONET_COMMENT' : 'FORUM_MESSAGE';
			$templateType = Application::getInstance()->getContext()->getRequest()->getPost(
				$userFieldManager->getInputNameForTemplateView($entityType)
			);
		}

		if ($templateType)
		{
			self::setTemplateType([
				'ENTITY_ID' => $userField['ENTITY_ID'],
				'ENTITY_VALUE_ID' => $userField['ENTITY_VALUE_ID'],
				'VALUE' =>  ($templateType === 'grid' ? 'grid' : 'gallery')
			]);
		}

		return $valuesToInsert;
	}

	private static function isNewUploadedFile(File $file): bool
	{
		$storage = $file->getStorage();
		if (!$storage)
		{
			return false;
		}

		if (!($storage->getProxyType() instanceof ProxyType\User))
		{
			return false;
		}

		if (!$file->isFirstVersion())
		{
			return false;
		}

		return $file->getParent()?->getCode() === Folder::CODE_FOR_UPLOADED_FILES;
	}

	private static function isCreatedFile(File $file): bool
	{
		$storage = $file->getStorage();
		if (!$storage)
		{
			return false;
		}

		if (!($storage->getProxyType() instanceof ProxyType\User))
		{
			return false;
		}

		return $file->getParent()?->getCode() === Folder::CODE_FOR_CREATED_FILES;
	}

	public static function onBeforeSave($userField, $value, $userId = false)
	{
		[$type, $realValue] = self::detectType($value);

		if (empty($value))
		{
			$alreadyExistsValues = $userField['VALUE'];
			if (!is_array($alreadyExistsValues))
			{
				$alreadyExistsValues = array($userField['VALUE']);
			}
			Driver::getInstance()->getUserFieldManager()->detachOwnAttachedObjects(
				$alreadyExistsValues,
				$userField['ENTITY_ID'],
				(int)($userField['ENTITY_VALUE_ID'] ?? 0),
			);

			return $value;
		}

		if ($type === self::TYPE_NEW_OBJECT)
		{
			$fileModel = self::getFileById($realValue);

			if (!$fileModel || !$fileModel->getStorage())
			{
				return '';
			}

			$actorId = $userId === false ? self::getActivityUserId() : (int)$userId;
			$fileTransferToCollab = new FileTransferToCollab($userField['VALUE_ID'], $userField['ENTITY_ID'], $fileModel, $actorId);
			if ($fileTransferToCollab->isNeedTransfer())
			{
				if (self::isNewUploadedFile($fileModel))
				{
					$fileTransferToCollab->transferToFolderForUploadedFilesInCollab();
				}
				else if (self::isCreatedFile($fileModel))
				{
					$fileTransferToCollab->transferToFolderForCreatedFilesInCollab();
				}
				else
				{
					$fileModel = $fileTransferToCollab->copyToFolderForUploadedFilesInCollab();

					if (!$fileModel)
					{
						return '';
					}
				}
			}

			if ($userId === false)
			{
				$securityContext = $fileModel->getStorage()->getCurrentUserSecurityContext();
			}
			else
			{
				$securityContext = $fileModel->getStorage()->getSecurityContext($userId);
			}

			$canUpdate = $fileModel->canUpdate($securityContext);
			$requestedAllowEdit = self::getValueForAllowEdit($userField, $value);
			$attachedModel = $fileModel->attachToEntity(
				[
					'id' => $userField['VALUE_ID'],
					'type' => $userField['ENTITY_ID'],
				],
				[
					'isEditable' => $canUpdate,
					'allowEdit' => ($canUpdate && (int)$requestedAllowEdit),
					'createdBy' => $actorId,
				]
			);

			if (!$attachedModel)
			{
				return '';
			}

			if ($requestedAllowEdit === false)
			{
				(new AttachedFileEditRestriction())->applyTo($attachedModel);
			}

			if (self::isNewUploadedFile($fileModel))
			{
				Application::getInstance()->addBackgroundJob(function () use ($fileModel, $attachedModel) {
					DiskAnalytics::sendUploadFileToAttachEvent($fileModel, $attachedModel);
				});
			}

			return $attachedModel->getId();
		}

		if ($type === self::TYPE_ALREADY_ATTACHED)
		{
			$allowEdit = self::getValueForAllowEdit($userField, $value);
			if ($allowEdit !== null)
			{
				self::changeAllowEdit($realValue, $allowEdit);
			}
		}

		return $realValue;
	}

	/**
	 * Prepares values before copying.
	 *
	 * @param $userField
	 * @param int $newEntityId List old attached id.
	 * @param array $attachedIds List new attached id.
	 * @param object $entityObject Entity object for update entity.
	 * @param bool $userId
	 * @return array List new attached id to add.
	 */
	public static function onBeforeCopy(array $userField, int $newEntityId, $attachedIds, $entityObject, $userId = false)
	{
		$attachedIds = $attachedIds ?: [];
		if (!$attachedIds)
		{
			return [];
		}

		$userId = (($userId === false) ? self::getActivityUserId() : $userId);
		$userFieldManager = Driver::getInstance()->getUserFieldManager();

		return $userFieldManager->cloneUfValuesFromAttachedObject($attachedIds, $userId);
	}

	/**
	 * Performs the necessary actions after copying. For example: updates attached id to text.
	 *
	 * @param $userField
	 * @param int $entityId Id copied entity.
	 * @param array $attachedIds List new attached id.
	 * @param object $entityObject Entity object for update entity.
	 * @param bool $userId
	 */
	public static function onAfterCopy(array $userField, int $entityId, $attachedIds, $entityObject, $userId = false)
	{
		$attachedIds = $attachedIds ?: [];
		if (is_callable([$entityObject, "updateAttachedIdsInText"]))
		{
			$entityObject->updateAttachedIdsInText($entityId, $attachedIds, [FileUserType::class, "updateText"]);
		}
	}

	public static function onDelete($userField, $value)
	{
		[$type, $realValue] = self::detectType($value);
		if ($type !== self::TYPE_ALREADY_ATTACHED)
		{
			return;
		}

		if (!$realValue)
		{
			return;
		}

		$attachedModel = AttachedObject::loadById($realValue, array('OBJECT'));
		if (!$attachedModel)
		{
			return;
		}

		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		if (!$userFieldManager->belongsToEntity($attachedModel, $userField['ENTITY_ID'], $userField['ENTITY_VALUE_ID']))
		{
			return;
		}

		$attachedModel->delete();
	}

	public static function getPublicViewHTML($userField, $id, $params = "", $settings = array(), $matches = null)
	{
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		$res = (is_array($matches) && is_string($matches[0]) ? $matches[0] : '');
		[$type, $realValue] = self::detectType($id);

		if ($type == self::TYPE_NEW_OBJECT || (is_array($matches) && $matches[1] == "DOCUMENT ID"))
		{
			$userFieldManager->loadBatchAttachedObject($userField["VALUE"]);

			$originalId = $id;
			$id = false;
			foreach ($userField["VALUE"] as $attachedObjectId)
			{
				if (!$userFieldManager->isLoadedAttachedObject($attachedObjectId))
				{
					continue;
				}

				$fileObject = $userFieldManager->getAttachedObjectById($attachedObjectId)->getFile();
				if (!$fileObject)
				{
					continue;
				}
				if ($type === self::TYPE_NEW_OBJECT && $fileObject->getId() == $realValue)
				{
					$id = $attachedObjectId;
					break;
				}
				elseif ($matches[1] === "DOCUMENT ID" && $fileObject->getXmlId() == $originalId)
				{
					$id = $attachedObjectId;
					break;
				}
			}
		}

		if ($id > 0)
		{
			$userField["VALUE"] = array_intersect($userField["VALUE"], array($id));
			$maxSize = array();
			if (is_array($settings) && !empty($settings) && array_key_exists("imageWidth", $settings) && array_key_exists("imageHeight", $settings))
				$maxSize = array("width" => $settings["imageWidth"], "height" => $settings["imageHeight"]);
			$size = array();
			if ($params != '' && is_string($params) && preg_match_all("/(width|height)=(\d+)/is", $params, $matches))
				$size = array_combine($matches[1], $matches[2]);
			ob_start();

			$newParams = $settings + array(
				"arUserField" => $userField,
				"INLINE" => "Y",
				"LAZYLOAD" => (isset($settings["LAZYLOAD"]) && $settings["LAZYLOAD"] == "Y" ? "Y" : "N"),
				"MAX_SIZE" => $maxSize,
				"SIZE" => array($id => $size),
				"TEMPLATE" => $settings["TEMPLATE"]
			);

			$newResult = array("VALUE" => array($id));
			if ($newParams['INLINE'] === 'Y')
			{
				if (
					isset($newParams['TEMPLATE'])
					&& $newParams['TEMPLATE'] === 'mobile'
				)
				{
					$newParams['MOBILE'] = 'Y';
				}

				$userFieldManager->showInlineView(
					$newParams,
					$newResult,
					null
				);
			}
			else
			{
				$userFieldManager->showView(
					$newParams,
					$newResult,
					null
				);
			}
			$res = ob_get_clean();
		}
		elseif ($id === false && $type === self::TYPE_NEW_OBJECT)
		{
			$unavailableFileUserField = $userField;
			$unavailableFileUserField['VALUE'] = [];

			$newParams = $settings;
			$newParams['arUserField'] = $unavailableFileUserField;
			$newParams['INLINE'] = 'Y';
			$newParams['IS_FILE_UNAVAILABLE'] = 'Y';

			if (($newParams['TEMPLATE'] ?? null) === 'mobile')
			{
				$newParams['MOBILE'] = 'Y';
			}

			$newEmptyResult = ["VALUE" => []];
			ob_start();

			$userFieldManager->showInlineView(
				$newParams,
				$newEmptyResult,
				null
			);

			$res = ob_get_clean();
		}
		return $res;
	}


	/**
	 * Detect: this is already exists attachedObject or new object
	 * @param $value
	 * @return array
	 */
	public static function detectType($value)
	{
		if (is_string($value) && mb_substr($value, 0, 1) == self::NEW_FILE_PREFIX)
		{
			return [self::TYPE_NEW_OBJECT, mb_substr($value, 1)];
		}

		return [self::TYPE_ALREADY_ATTACHED, (int)$value];
	}

	/**
	 * @param      $userField
	 * @param      $value
	 * @param bool $userId False means current user id.
	 * @return array
	 */
	public static function checkFields($userField, $value, $userId = false)
	{
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		$errors = [];

		// 0 and '0' are not empty for the mandatory check of main, so they still go through the checks below
		if ($value === '' || $value === null || $value === false)
		{
			return [];
		}

		[$type, $realValue] = self::detectType($value);

		if ($type === self::TYPE_ALREADY_ATTACHED)
		{
			$attachedModel = $userFieldManager->getAttachedObjectById($realValue);
			if (!$attachedModel)
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_COULD_NOT_FIND_FILE'),
				];

				return $errors;
			}
			[$connectorClass, $moduleId] = $userFieldManager->getConnectorDataByEntityType($userField['ENTITY_ID']);
			$entityValueId = (int)($userField['ENTITY_VALUE_ID'] ?? 0);
			$belongsToEntity = $userFieldManager->belongsToEntity(
				$attachedModel,
				$userField['ENTITY_ID'],
				$entityValueId,
			);

			if(
				!$belongsToEntity &&
				!(
					is_subclass_of($connectorClass, 'Bitrix\Disk\Uf\ISupportForeignConnector') ||
					in_array('Bitrix\Disk\Uf\ISupportForeignConnector', class_implements($connectorClass)) //5.3.9
				)
			)
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_COULD_NOT_FIND_FILE'),
				];

				return $errors;
			}

			// An attachment of another entity is accepted only if the entity already holds it or the user can read it.
			if (
				!$belongsToEntity
				&& !UserFieldManager::hasAttachedObjectIdInValue($userField['VALUE'] ?? null, $realValue)
				&& !$userFieldManager->canUseAttachedObject(
					$attachedModel,
					$userField['ENTITY_ID'],
					$entityValueId,
					UserFieldManager::resolveCheckingUserId($userId),
				)
			)
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_BAD_RIGHTS'),
				];

				return $errors;
			}
		}
		else
		{
			if ($realValue <= 0)
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_INVALID_VALUE'),
				];

				return $errors;
			}

			$fileModel = self::getFileById($realValue);
			if (!$fileModel || !$fileModel->getStorage())
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_COULD_NOT_FIND_FILE'),
				];

				return $errors;
			}

			if ($userId === false)
			{
				$securityContext = $fileModel->getStorage()->getCurrentUserSecurityContext();
			}
			else
			{
				$securityContext = $fileModel->getStorage()->getSecurityContext($userId);
			}

			if (
				!$fileModel->canRead($securityContext)
				|| (
					!$fileModel->canDownload($securityContext)
					&& (new FileTransferToCollab(
						(int)($userField['VALUE_ID'] ?? 0),
						(string)$userField['ENTITY_ID'],
						$fileModel,
						$userId === false ? self::getActivityUserId() : (int)$userId,
					))->isCopyForbiddenForActor()
				)
			)
			{
				$errors[] = [
					"id" => $userField["FIELD_NAME"],
					"text" => Loc::getMessage('DISK_FILE_USER_TYPE_ERROR_BAD_RIGHTS'),
				];

				return $errors;
			}
		}

		return $errors;
	}

	/**
	 * @param $id
	 * @return File|null
	 */
	protected static function getFileById($id)
	{
		if (!isset(self::$loadedFiles[$id]))
		{
			self::$loadedFiles[$id] = File::loadById($id, ['STORAGE']);
		}

		return self::$loadedFiles[$id];
	}

	protected static function isLoadedFile($id)
	{
		return isset(self::$loadedFiles[$id]);
	}

	private static function getActivityUserId()
	{
		global $USER;
		if ($USER && $USER instanceof \CUser)
		{
			$userId = User::resolveUserId($USER);
			if ($userId !== null)
			{
				return $userId;
			}
		}

		return SystemUser::SYSTEM_USER_ID;
	}

	/**
	 * Sets value which allow/disallow editing file by another user.
	 * In general UI disk.uf.file renders checkbox (@see \Bitrix\Disk\Uf\UserFieldManager::getInputNameForAllowEditByEntityType),
	 * but here you can set value directly.
	 *
	 * @param string $entity Entity name.
	 * @param bool  $value Value.
	 * @internal
	 * @return void
	 */
	public static function setValueForAllowEdit($entity, $value)
	{
		self::$valuesAllowEditByEntityType[$entity] = (bool)$value;
	}

	private static function getValueForAllowEdit(array $userField, $id): ?bool
	{
		if (isset(self::$valuesAllowEditByEntityType[$userField['ENTITY_ID']]))
		{
			return self::$valuesAllowEditByEntityType[$userField['ENTITY_ID']];
		}

		$userFieldManager = Driver::getInstance()->getUserFieldManager();

		$entityType = $userField['ENTITY_ID'];
		$postValue = Application::getInstance()->getContext()->getRequest()->getPost(
			$userFieldManager->getInputNameForAllowEditByEntityType($entityType)
		);

		// Live Feed disguises forums comments as social network comments.
		// When you add a new comment for a task/event,
		// Live Feed creates a forum message and then creates a log entry.
		// see CSocNetLogComments::Add,
		// see CSocNetLogTools::AddComment_Tasks, CSocNetLogTools::AddComment_Forum
		if ($postValue === null && ($entityType === 'FORUM_MESSAGE' || $entityType === 'SONET_COMMENT'))
		{
			$entityType = $entityType === 'FORUM_MESSAGE' ? 'SONET_COMMENT' : 'FORUM_MESSAGE';
			$postValue = Application::getInstance()->getContext()->getRequest()->getPost(
				$userFieldManager->getInputNameForAllowEditByEntityType($entityType)
			);
		}

		if ($postValue === null)
		{
			return null;
		}
		else if (is_array($postValue))
		{
			if (isset($postValue[$id]) && is_string($postValue[$id]))
			{
				return (bool)$postValue[$id];
			}
			else
			{
				return null;
			}
		}
		else
		{
			return (bool)$postValue;
		}
	}

	private static function changeAllowEdit(int $attachedObjectId, bool $allowEdit): void
	{
		$attachedObject = AttachedObject::getById($attachedObjectId);
		if (!$attachedObject || (bool)$attachedObject->getAllowEdit() === $allowEdit)
		{
			return;
		}

		$currentUser = \Bitrix\Main\Engine\CurrentUser::get();
		if ((int)$attachedObject->getCreatedBy() !== (int)$currentUser->getId())
		{
			return;
		}

		if (!$attachedObject->isEditable())
		{
			return;
		}

		if (!$attachedObject->canRead($currentUser->getId()))
		{
			return;
		}

		$attachedObject->changeAllowEdit($allowEdit);
		if (!$allowEdit)
		{
			(new AttachedFileEditRestriction())->applyTo($attachedObject);
		}
	}

	public static function getItemsInfo($itemsList)
	{
		$objects = [];
		$itemsIds = [
			'objects'  => [],
			'attached' => [],
		];

		foreach ($itemsList as $k => $item)
		{
			if (is_scalar($item))
			{
				$itemsList[$k] = $item = trim($item);

				if (preg_match(sprintf('/^(%s)?(\d+)$/', preg_quote(self::NEW_FILE_PREFIX, '/')), $item, $matches))
				{
					$itemType = $matches[1] ? 'objects' : 'attached';
					$itemsIds[$itemType][$matches[2]] = $matches[0];
				}
			}
			else if ($item instanceof BaseObject)
			{
				$objects[$k] = $item;
			}
			else if ($item instanceof AttachedObject)
			{
				$objects[$k] = $item->getObject();
			}
		}

		if (!empty($itemsIds['objects']))
		{
			$filter = array('@ID' => array_keys($itemsIds['objects']));
			foreach (BaseObject::getModelList(array('filter' => $filter)) as $object)
				$objects[$itemsIds['objects'][$object->getId()]] = $object;
		}

		if (!empty($itemsIds['attached']))
		{
			$diskUfManager = Driver::getInstance()->getUserFieldManager();
			$diskUfManager->loadBatchAttachedObject($itemsIds['attached']);
			foreach ($itemsIds['attached'] as $attachedId)
			{
				if ($attachedObject = $diskUfManager->getAttachedObjectById($attachedId))
					$objects[$attachedId] = $attachedObject->getObject();
			}
		}

		$urlManager = Driver::getInstance()->getUrlManager();
		foreach ($itemsList as $k => $item)
		{
			$key = $k;

			if (is_scalar($item))
			{
				$itemId = $item;
				$key    = $item;
			}
			else if ($item instanceof BaseObject)
			{
				$itemId = sprintf('%s%u', self::NEW_FILE_PREFIX, $item->getId());
			}
			else if ($item instanceof AttachedObject)
			{
				$itemId = $item->getId();
			}

			if (!array_key_exists($key, $objects))
			{
				unset($itemsList[$k]);
				continue;
			}

			$item = $objects[$key];
			$itemsList[$k] = array(
				'id'            => $itemId,
				'attachId'      => $itemId,
				'fileId'        => $item->getId(),
				'originalId'    => $item->getId(),
				'name'          => $item->getName(),
				'type'          => $item instanceof File ? 'file' : 'folder',
				'size'          => '',
				'sizeInt'       => '',
				'modifyBy'      => $item->getUpdateUser()->getFormattedName(),
				'modifyDate'    => $item->getUpdateTime()->format('d.m.Y'),
				'modifyDateInt' => $item->getUpdateTime()->getTimestamp(),
			);

			if ($item instanceof File)
			{
				$itemsList[$k] = array_merge(
					$itemsList[$k],
					array(
						'ext'      => $item->getExtension(),
						'size'     => \CFile::formatSize($item->getSize()),
						'sizeInt'  => $item->getSize(),
						'storage'  => sprintf(
							'%s / %s',
							$item->getStorage()->getProxyType()->getTitleForCurrentUser(),
							$item->getParent()->getName()
						),
					)
				);

				if (\Bitrix\Disk\TypeFile::isImage($item))
					$itemsList[$k]['previewUrl'] = $urlManager->getUrlForShowFile($item);

				if ($fileType = $item->getView()->getEditorTypeFile())
					$itemsList[$k]['fileType'] = $fileType;
			}
		}

		return $itemsList;
	}

	/**
	 * Update entity text.
	 *
	 * @param $text
	 * @param string $entity String entity id.
	 * @param string|int $entityId Entity id.
	 * @param string $fieldName UF Field name of entity.
	 * @param array $filesIdToUpdate List files ids.
	 * @return string
	 */
	public static function updateText($text, $entity, $entityId, $fieldName, array $filesIdToUpdate)
	{
		$currentRelations = self::getCurrentRelationAttachedFiles($entity, $entityId, $fieldName);
		$relationsToReplace = self::getRelationToReplaceDescription($currentRelations, $filesIdToUpdate);

		$text = preg_replace_callback(
			"/\[DISK FILE ID\s*=\s*([^\]]*)\]/is",
			function ($matches) use ($relationsToReplace)
			{
				if ($matches[1])
				{
					if (array_key_exists($matches[1], $relationsToReplace))
					{
						return "[DISK FILE ID=".$relationsToReplace[$matches[1]]."]";
					}
					else
					{
						return "";
					}
				}

				return "";
			},
			$text
		);

		return $text;
	}

	private static function getCurrentRelationAttachedFiles($entity, $entityId, $fieldName)
	{
		$currentRelations = [];
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		$attachedObjects = $userFieldManager->getAttachedObjectByEntity($entity, $entityId, $fieldName);
		foreach ($attachedObjects as $attachedObject)
		{
			$currentRelations[$attachedObject->getObjectId()] = $attachedObject->getId();
		}

		return $currentRelations;
	}

	private static function getRelationToReplaceDescription(array $currentRelations, array $filesIdToUpdate)
	{
		$relationsToReplace = [];

		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		foreach ($filesIdToUpdate as $attachedId => $newFileId)
		{
			[$type, $newFileId] = FileUserType::detectType($newFileId);
			if (array_key_exists($newFileId, $currentRelations))
			{
				$relationsToReplace[$attachedId] = $currentRelations[$newFileId];
				$attachedObject = $userFieldManager->getAttachedObjectById($attachedId);
				if ($attachedObject)
				{
					$relationsToReplace[FileUserType::NEW_FILE_PREFIX.$attachedObject->getObjectId()] = $currentRelations[$newFileId];
				}
			}
		}

		return $relationsToReplace;
	}

	/**
	 * @param array $params
	 */
	public static function setTemplateType(array $params = [])
	{
		if (
			!empty($params['ENTITY_ID'])
			&& !empty($params['ENTITY_VALUE_ID'])
			&& isset($params['VALUE'])
		)
		{
			AttachedViewTypeTable::set([
				'ENTITY_TYPE' => $params['ENTITY_ID'],
				'ENTITY_ID' => $params['ENTITY_VALUE_ID'],
				'VALUE' => $params['VALUE'],
			]);

			$cacheId = "{$params['ENTITY_ID']}.{$params['ENTITY_VALUE_ID']}";
			self::$templateTypeCache[$cacheId] = $params['VALUE'];
		}
	}

	/**
	 * @param array $params
	 * @return string
	 */
	public static function getTemplateType($params)
	{
		$params = array_change_key_case($params, CASE_UPPER);
		$result = '';
		if (isset($params['GRID']) && $params['GRID'] == 'Y')
		{
			$result = 'grid';
		}

		if (
			!empty($params['ARUSERFIELD'])
			&& !empty($params['ARUSERFIELD']['ENTITY_ID'])
			&& !empty($params['ARUSERFIELD']['ENTITY_VALUE_ID'])
		)
		{
			$cacheId = "{$params['ARUSERFIELD']['ENTITY_ID']}.{$params['ARUSERFIELD']['ENTITY_VALUE_ID']}";
			if (array_key_exists($cacheId, self::$templateTypeCache))
			{
				$result = self::$templateTypeCache[$cacheId];
			}
			else
			{
				$res = AttachedViewTypeTable::getList([
					'filter' => [
						'=ENTITY_TYPE' => $params['ARUSERFIELD']['ENTITY_ID'],
						'ENTITY_ID' => $params['ARUSERFIELD']['ENTITY_VALUE_ID']
					],
					'select' => [ 'VALUE' ]
				]);

				if ($paramFields = $res->fetch())
				{
					$result = $paramFields['VALUE'];
				}

				self::$templateTypeCache[$cacheId] = $result;
			}

		}

		return $result;
	}
}
