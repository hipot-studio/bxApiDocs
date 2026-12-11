<?php

use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\SystemField\NameDictionary;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Web\Uri;

class CCrmFileProxy
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';

	public static function PrepareOwnerToken(array $ownerParams)
	{
		return base64_encode(serialize($ownerParams));
	}
	public static function WriteFileToResponse($ownerTypeID, $ownerID, $fieldName, $fileID, &$errors, $options = array())
	{
		$ownerTypeID = intval($ownerTypeID);
		//$ownerTypeName = CCrmOwnerType::ResolveName($ownerTypeID);
		$ownerID = intval($ownerID);
		$fieldName = strval($fieldName);
		$fileID = intval($fileID);
		$options = is_array($options) ? $options : array();

		$authToken = isset($options['oauth_token']) ? strval($options['oauth_token']) : '';
		if($authToken !== '')
		{
			$authData = array();
			if(!(CModule::IncludeModule('rest')
				&& CRestUtil::checkAuth($authToken, CCrmRestService::SCOPE_NAME, $authData)
				&& CRestUtil::makeAuth($authData)))
			{
				static::addError($errors, $options, 'Access denied.', self::ERROR_ACCESS_DENIED);
				return false;
			}
		}

		//Override owner if owner_token is specified
		$ownerToken = isset($options['owner_token']) ? $options['owner_token'] : '';
		if($ownerToken !== '')
		{
			$ownerMap = unserialize(base64_decode($ownerToken), array('allowed_classes' => false));
			if(is_array($ownerMap) && isset($ownerMap[$fileID]) && $ownerMap[$fileID] > 0)
			{
				$ownerID = (int)$ownerMap[$fileID];
			}
		}

		if(!CCrmOwnerType::IsDefined($ownerTypeID) || $ownerID <= 0 || $fieldName === '' || $fileID <= 0)
		{
			$errors[] = 'File not found';
			return false;
		}

		if(!CCrmPerms::IsAdmin())
		{
			if(!\Bitrix\Crm\Security\EntityAuthorization::checkReadPermission($ownerTypeID, $ownerID))
			{
				static::addError($errors, $options, 'Access denied.', self::ERROR_ACCESS_DENIED);
				return false;
			}
		}

		$isDynamic = isset($options['is_dynamic']) ? (bool)$options['is_dynamic'] : true;
		if($isDynamic)
		{
			$userFields = $GLOBALS['USER_FIELD_MANAGER']->GetUserFields(
				CCrmOwnerType::ResolveUserFieldEntityID($ownerTypeID),
				$ownerID,
				LANGUAGE_ID
			);

			$field = is_array($userFields) && isset($userFields[$fieldName]) ? $userFields[$fieldName] : null;

			if(!(is_array($field) && $field['USER_TYPE_ID'] === 'file'))
			{
				$errors[] = 'File not found';
				return false;
			}

			$fileIDs = isset($field['VALUE'])
				? (is_array($field['VALUE'])
					? $field['VALUE']
					: array($field['VALUE']))
				: array();

			//The 'strict' flag must be 'false'. In MULTIPLE mode value is an array of integers. In SINGLE mode value is a string.
			if(!in_array($fileID, $fileIDs, false))
			{
				$errors[] = 'File not found';
				return false;
			}

			return static::InnerWriteFileToResponse($fileID, $errors, $options);
		}
		else
		{
			$fieldsInfo = isset($options['fields_info']) ? $options['fields_info'] : null;
			if(!is_array($fieldsInfo))
			{
				$fieldsInfo = CCrmOwnerType::GetFieldsInfo($ownerTypeID);
			}

			$fieldInfo = is_array($fieldsInfo) && isset($fieldsInfo[$fieldName]) ? $fieldsInfo[$fieldName] : array();
			$fieldInfoType = isset($fieldInfo['TYPE']) ? $fieldInfo['TYPE'] : '';

			if($fieldInfoType !== 'file')
			{
				$errors[] = 'File not found';
				return false;
			}

			// A file field closed to the reader gives no file: the answer is the one of a missing file, asked before
			// the value is read, so that it tells no identifier of a file either.
			if (self::isSystemFieldClosedToReader($ownerTypeID, $ownerID, $fieldName))
			{
				$errors[] = 'File not found';
				return false;
			}

			if($fileID !== CCrmOwnerType::GetFieldIntValue($ownerTypeID, $ownerID, $fieldName))
			{
				$errors[] = 'File not found';
				return false;
			}

			return static::InnerWriteFileToResponse($fileID, $errors, $options);
		}
	}

	public static function WriteEventFileToResponse($eventID, $fileID, &$errors, $options = array())
	{
		$eventID = intval($eventID);
		$fileID = intval($fileID);

		if($eventID <= 0 || $fileID <= 0)
		{
			$errors[] = 'File not found';
			return false;
		}

		//Get event file IDs and check permissions
		$dbResult = CCrmEvent::GetListEx(
			array(),
			array(
				'=ID' => $eventID
				//'CHECK_PERMISSIONS' => 'Y' //by default
			),
			false,
			false,
			array('ID', 'FILES', 'EVENT_TYPE', 'EVENT_REL_ID'),
			array()
		);

		$event = $dbResult ? $dbResult->Fetch() : null;

		if(!$event)
		{
			$errors[] = 'File not found';
			return false;
		}

		// The row about a letter closed to the reader gives no file, the way the tab of the history shows it.
		$event = (new LegacyHistoryGuard())->withoutClosedLetterEvents([$event], self::readerId())[0];

		if(is_array($event['FILES']))
		{
			$eventFiles = $event['FILES'];
		}
		elseif(is_string($event['FILES']) && $event['FILES'] !== '')
		{
			$eventFiles = unserialize($event['FILES'], ['allowed_classes' => false]);
		}
		else
		{
			$eventFiles = array();
		}

		if(
			empty($eventFiles)
			|| !is_array($eventFiles)
			|| !in_array($fileID, $eventFiles, true)
		)
		{
			$errors[] = 'File not found';
			return false;
		}

		return static::InnerWriteFileToResponse($fileID, $errors, $options);
	}

	private static function readerId(): int
	{
		return (int)Container::getInstance()->getContext()->getUserId();
	}

	/**
	 * The rule is asked over every pipeline first: a reader nothing is closed to - the administrator, a portal
	 * without settings, the switch off - costs no read of the record. The pipeline of the record decides only a
	 * field closed somewhere.
	 */
	private static function isSystemFieldClosedToReader(int $ownerTypeID, int $ownerID, string $fieldName): bool
	{
		if (!EntityType::isValid($ownerTypeID))
		{
			return false;
		}

		$entityType = EntityType::fromId($ownerTypeID);
		$guard = new LegacySurfaceGuard();
		$closedSomewhere = $guard->unavailableNames($entityType, null, self::readerId(), NameDictionary::Legacy);
		if (!in_array($fieldName, $closedSomewhere, true))
		{
			return false;
		}

		$categoryId = Container::getInstance()->getFactory($ownerTypeID)?->getItemCategoryId($ownerID);
		$closedNames = $guard->unavailableNames(
			$entityType,
			$categoryId === null ? null : [$categoryId],
			self::readerId(),
			NameDictionary::Legacy,
		);

		return in_array($fieldName, $closedNames, true);
	}

	protected static function InnerWriteFileToResponse($fileID, &$errors, $options = array())
	{
		$fileInfo = static::getFileInfo((int)$fileID);
		if(!is_array($fileInfo))
		{
			$errors[] = 'File not found';
			return false;
		}

		$options = is_array($options) ? $options : array();
		// Crutch for CFile::ViewByUser. Waiting for main 14.5.2
		$options['force_download'] = true;
		set_time_limit(0);
		$viewResult = static::viewFileByUser($fileInfo, $options);
		if (($options['strict_view_result'] ?? false) && $viewResult === false)
		{
			$errors[] = 'File not found';
			return false;
		}

		return true;
	}

	protected static function addError(array &$errors, array $options, string $message, ?string $code = null): void
	{
		$errors[] = $message;
		if ($code !== null && isset($options['error_codes']) && is_array($options['error_codes']))
		{
			$options['error_codes'][] = $code;
		}
	}

	protected static function getFileInfo(int $fileID): array|false
	{
		return CFile::GetFileArray($fileID);
	}

	protected static function viewFileByUser(array $fileInfo, array $options): bool
	{
		return CFile::ViewByUser($fileInfo, $options);
	}

	public static function TryResolveFile($var, &$file, $options = array())
	{
		if(!is_array($options))
		{
			$options = array();
		}

		$result = null;
		if(is_array($var))
		{
			$enableUpload = isset($options['ENABLE_UPLOAD']) && $options['ENABLE_UPLOAD'];
			if($enableUpload)
			{
				$enableUploadCheck = !isset($options['ENABLE_UPLOAD_CHECK']) || $options['ENABLE_UPLOAD_CHECK'];
				if(!$enableUploadCheck || self::IsUploadedFile($var))
				{
					$result = $var;
				}
			}
		}
		elseif(is_numeric($var))
		{
			if(isset($options['ENABLE_ID']) && $options['ENABLE_ID'])
			{
				$result = CFile::MakeFileArray($var);
				$result['ID'] = $var;
			}
		}
		elseif(is_string($var))
		{
			$path = CCrmUrlUtil::ToAbsoluteUrl($var);
			//Parent directories and not secure URLs are not allowed.
			if($path !== '' && !(new Uri($path))->isPathTraversal() && CCrmUrlUtil::IsSecureUrl($path))
			{
				$result = CFile::MakeFileArray($path);
			}
		}

		if(is_array($result))
		{
			$result['MODULE_ID'] = 'crm';
			$file = $result;
			return true;
		}

		return false;
	}

	public static function IsUploadedFile($var)
	{
		return is_array($var) && isset($var['tmp_name']) && is_uploaded_file($var['tmp_name']) && file_exists($var['tmp_name']);
	}

	public static function WriteDiskFileToResponse($ownerTypeID, $ownerID, $fileID, &$errors, $options = array())
	{
		$ownerTypeID = (int)$ownerTypeID;
		$ownerTypeName = CCrmOwnerType::ResolveName($ownerTypeID);
		$ownerID = (int)$ownerID;
		$fileID = (int)$fileID;
		$options = is_array($options) ? $options : array();

		if(!CCrmOwnerType::IsDefined($ownerTypeID) || $ownerID <= 0 || $fileID <= 0)
		{
			$errors[] = 'Invalid data ownerTypeID = '.$ownerTypeID.', ownerID = '.$ownerID.', fileID = '.$fileID;
			return false;
		}

		if($ownerTypeID !== CCrmOwnerType::Activity && $ownerTypeID !== CCrmOwnerType::Quote)
		{
			$errors[] = "The owner type '{$ownerTypeName}' is not supported in current context";
			return false;
		}

		$authToken = isset($options['oauth_token']) ? $options['oauth_token'] : '';
		if($authToken !== '')
		{
			$authData = array();
			if(!(CModule::IncludeModule('rest')
				&& CRestUtil::checkAuth($authToken, CCrmRestService::SCOPE_NAME, $authData)
				&& CRestUtil::makeAuth($authData)))
			{
				$errors[] = 'Access denied.';
				return false;
			}
		}

		// A file of a letter or a call closed to the reader is none he is given; the answer is the one of a missing
		// file, asked before the file is, so that it tells no identifier of a file either.
		if (
			$ownerTypeID === CCrmOwnerType::Activity
			&& FormActivityConcealment::forHitReader(self::readerId())->closedContentIdsOf([$ownerID]) !== []
		)
		{
			$errors[] = 'File not found';
			return false;
		}

		$isFileExists = false;
		switch ($ownerTypeID)
		{
			case CCrmOwnerType::Activity:
				$isFileExists = CCrmActivity::CheckStorageElementExists($ownerID, StorageType::Disk, $fileID);
				break;
			case CCrmOwnerType::Quote:
				$isFileExists = CCrmQuote::CheckStorageElementExists($ownerID, StorageType::Disk, $fileID);
				break;
		}
		if(!$isFileExists)
		{
			$errors[] = 'File not found';
			return false;
		}

		$isPermitted = false;
		if(CCrmPerms::IsAdmin())
		{
			$isPermitted = true;
		}
		else
		{
			$userPermissions = CCrmPerms::GetCurrentUserPermissions();

			switch ($ownerTypeID)
			{
				case CCrmOwnerType::Activity:
					$bindings = CCrmActivity::GetBindings($ownerID);
					break;
				case CCrmOwnerType::Quote:
					$bindings = array(array('OWNER_ID' => $ownerID, 'OWNER_TYPE_ID' => $ownerTypeID));
					break;
				default:
					$bindings = array();
			}

			foreach($bindings as $binding)
			{
				if(\Bitrix\Crm\Security\EntityAuthorization::checkReadPermission(
						$binding['OWNER_TYPE_ID'],
						$binding['OWNER_ID'],
						$userPermissions
					)
				)
				{
					$isPermitted = true;
					break;
				}
			}
		}

		if(!$isPermitted)
		{
			$errors[] = 'Access denied.';
			return false;
		}

		Bitrix\Crm\Integration\DiskManager::writeFileToResponse($fileID, $options);
		return true;
	}
}
?>
