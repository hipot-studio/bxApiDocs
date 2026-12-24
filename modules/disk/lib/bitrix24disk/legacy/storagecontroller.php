<?php

namespace Bitrix\Disk\Bitrix24Disk\Legacy;

use Bitrix\Disk\Bitrix24Disk;
use Bitrix\Disk\Bitrix24Disk\Legacy\Exceptions\OldDiskVersionException;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Desktop;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Disk\Public\Service\Restrictions\WriteErrorTransportMap;
use Bitrix\Disk\Internal\Service\Audit\AuditActionContextResolver;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContext;
use Bitrix\Disk\Internal\Service\Audit\AuditOperationContextStack;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\SyncConflict\SyncConflictMark;
use Bitrix\Disk\Internals\ObjectNameKey;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\Controller;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Storage;
use Bitrix\Disk\User;
use Bitrix\Disk\Bitrix24Disk\Legacy\Exceptions\AccessDeniedException;
use Bitrix\Disk\Bitrix24Disk\Legacy\Exceptions\BadStorageAfterMigrateException;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\SystemException;
use CAdminException;
use CExtranet;
use COption;
use CSite;
use CTimeZone;
use CUtil;

Loc::loadMessages(__FILE__);

class StorageController extends Controller
{
	public const VERSION = 920;
	public const MIN_API_DISK_VERSION = 29;
	public const MIN_API_DISK_VERSION_FOR_JSON_LIST_IN_SNAPSHOT = 74;
	public const MIN_API_DISK_VERSION_FOR_NEW_SNAPSHOT = 37;
	public const MIN_API_DISK_VERSION_FOR_LOCKED_STATUS = 100;
	public const MIN_API_DISK_VERSION_FOR_CONFLICT_VERSION = 101;
	private const MAX_DEVICE_NAME_LENGTH = 255;

	const STATUS_TOO_BIG         = 'too_big';
	const STATUS_NOT_FOUND       = 'not_found';
	const STATUS_OLD_VERSION     = 'old_version';
	const STATUS_NON_UNIQUE_NAME = 'non_unique_name';
	const STATUS_NO_SPACE        = WriteErrorTransportMap::DESKTOP_STATUS_NO_SPACE;
	const STATUS_UNLIMITED       = 'unlimited';
	const STATUS_LIMITED         = 'limited';
	const STATUS_CHUNK_ERROR     = 'chunk_error';
	const STATUS_ACCESS_DENIED   = 'access_denied';
	const STATUS_TRY_LATER       = 'try_later';
	const STATUS_LOCKED          = 'locked';
	const STATUS_ERROR_TOKEN_SID = 'error_token_sid';
	const STATUS_FORMAT_RESTRICTED = WriteErrorTransportMap::DESKTOP_STATUS_FORMAT_RESTRICTED;


	const EVENT_ON_AFTER_DISK_FIRST_USAGE_BY_DAY = 'OnAfterDiskFirstUsageByDay';
	const EVENT_ON_AFTER_DISK_FILE_UPDATE        = 'OnAfterDiskFileUpdate';
	const EVENT_ON_AFTER_DISK_FILE_ADD           = 'OnAfterDiskFileAdd';
	const EVENT_ON_AFTER_DISK_FILE_DELETE        = 'OnAfterDiskFileDelete';
	const EVENT_ON_AFTER_DISK_FOLDER_UPDATE      = 'OnAfterDiskFolderUpdate';
	const EVENT_ON_AFTER_DISK_FOLDER_ADD         = 'OnAfterDiskFolderAdd';
	const EVENT_ON_AFTER_DISK_FOLDER_DELETE      = 'OnAfterDiskFolderDelete';

	const COOKIE_DISK_USAGE = 'DISK_BDISK_USAGE';
	private const SESSION_DISK_USAGE_DATE = 'DISK_BDISK_USAGE_DATE';

	const ERROR_CREATE_FORK_FILE = 'SC_FF_22001';

	private const MESSAGE_ELEMENT_ID_MISMATCH = 'Element id mismatch';
	private const HTTP_STATUS_LINES = [
		404 => '404 Not Found',
		409 => '409 Conflict',
		507 => '507 Insufficient Storage',
	];

	private $ignoreQuotaError = false;
	/** @var NewDiskStorage|DiskStorage */
	private $storage;

	protected function listActions()
	{
		return array(
			'initialize' => array(
				'method' => array('POST'),
				'check_csrf_token' => false,
			),
			'disconnect' => array(
				'method' => array('POST', 'GET'),
				'check_csrf_token' => false,
			),
			'updateDiskUsage' => array(
				'method' => array('POST'),
			),
			'snapshot' => array(
				'method' => array('POST', 'GET'),
				'check_csrf_token' => true,
			),
			'download' => array(
				'method' => array('POST'),
			),
			'delete' => array(
				'method' => array('POST'),
			),
			'upload' => array(
				'method' => array('POST'),
			),
			'rollbackUpload' => array(
				'method' => array('POST'),
			),
			'update' => array(
				'method' => array('POST'),
			),
			'lock' => array(
				'method' => array('POST'),
			),
			'unlock' => array(
				'method' => array('POST'),
			),
			'directory' => array(
				'method' => array('POST'),
			),
			'getDiskSpace' => array(
				'method' => array('POST'),
				'check_csrf_token' => false,
			),
			'getDiskQuota' => array(
				'method' => array('POST'),
			),
			'getMaxPostSize' => array(
				'method' => array('POST'),
			),
			'getChunkSize' => array(
				'method' => array('POST'),
			),
			'getPublicLink' => array(
				'method' => array('POST'),
			),
		);
	}

	protected function runProcessingException(\Exception $e)
	{
		if($e instanceof AccessDeniedException)
		{
			$this->sendJsonResponse(array(
				'status' => self::STATUS_ACCESS_DENIED,
				'message' => $e->getMessage(),
			));
		}
		elseif($e instanceof BadStorageAfterMigrateException)
		{
			$this->sendJsonResponse(array(
				'status' => self::STATUS_ERROR,
				'message'=> 'Could not get Disk\\Storage. Perhaps, it is old client, which does not reconnect. ',
			), array('http_status' => 510));
		}
		elseif($e instanceof OldDiskVersionException)
		{
			$this->sendJsonResponse(array(
				'status' => self::STATUS_ERROR,
				'message'=> 'Old version of client. Need to upgrade you Bitrix24.Disk.',
			), array('http_status' => 510));
		}
		else
		{
			$this->errorCollection->addOne(new Error($e->getMessage()));
			$this->sendJsonErrorResponse();
		}
	}

	protected function runProcessingIfUserNotAuthorized()
	{
		if ($this->getAction() === 'download')
		{
			// A successful download answers with the bytes of the file, so a refusal with 200 is taken
			// for its content: the client glues it to the resumed rest of the file and uploads it back.
			$this->sendJsonResponse([
				'status' => self::STATUS_DENIED,
				'message' => 'Need to authorize',
			], ['http_status' => 403]);

			return;
		}

		$this->sendJsonAccessDeniedResponse('Need to authorize');
	}

	protected function isActualApiDiskVersion()
	{
		$apiDiskVersion = Desktop::getApiDiskVersion();
		if($apiDiskVersion === 0)
		{
			//this is browser.
			return true;
		}

		return $apiDiskVersion >= self::MIN_API_DISK_VERSION;
	}

	private function isDesktopReadyForNewSnapshot()
	{
		$apiDiskVersion = Desktop::getApiDiskVersion();
		if($apiDiskVersion === 0)
		{
			//this is browser.
			return true;
		}

		return $apiDiskVersion >= self::MIN_API_DISK_VERSION_FOR_NEW_SNAPSHOT;
	}

	protected function runProcessingIfInvalidCsrfToken()
	{
		$this->sendJsonResponse(array(
			'status' => self::STATUS_ERROR_TOKEN_SID,
			'token_sid' => bitrix_sessid(),
		), array('http_status' => 403));
	}

	private function getStorage()
	{
		return $this->isDesktopReadyForNewSnapshot()? new NewDiskStorage : new DiskStorage;
	}

	protected function processBeforeAction($actionName)
	{
		if(!$this->isActualApiDiskVersion())
		{
			throw new OldDiskVersionException;
		}

		if (Bitrix24Manager::isUserRestricted($this->getUser()->GetID()))
		{
			$this->sendJsonAccessDeniedResponse('restricted_access');
		}

		$this->storage = $this->getStorage();
		$this->storeUsagePerDay();

		CTimeZone::disable();

		return true;
	}

	protected function runAction()
	{
		if (in_array($this->getAction(), ['upload', 'update', 'directory', 'delete', 'rollbackUpload'], true))
		{
			return AuditOperationContextStack::runWithoutAudit(fn() => parent::runAction());
		}

		$user = $this->getUser();
		$userId = $user instanceof \CUser ? (int)$user->getId() : 0;
		$actionContext = (new AuditActionContextResolver())->resolveForDesktop($userId);

		return AuditOperationContextStack::runWithContextIfEmpty(
			AuditOperationContext::create(actionContext: $actionContext),
			fn() => parent::runAction(),
		);
	}

	protected function sendJsonResponse($response, $params = null)
	{
		if(!$this->ignoreQuotaError() && $this->isQuotaError())
		{
			$quotaResponse = array(
				'status' => static::STATUS_NO_SPACE,
			);
			$this->emitJsonResponse($quotaResponse, $this->addDownloadHttpStatus($quotaResponse, null));
		}

		$detail = array();
		$errors = $this->getErrors();
		if($this->storage)
		{
			$errors = array_merge($errors, $this->storage->getErrors());
		}
		$this->appendLastErrorToErrorCollection();
		//may be duplicate rows
		foreach($errors as $error)
		{
			/** @var Error $error */
			$detail[] = array(
				'message' => str_replace('\\', '/', $error->getMessage()),
				'code' => $error->getCode(),
			);
		}

		$response = $this->applyTransportStatus($response, $errors);

		if($detail)
		{
			$response['detail'] = $detail;
		}

		header("X-Bitrix-Disk-API: " . self::VERSION);

		$this->emitJsonResponse($response, $this->addDownloadHttpStatus($response, $params));
	}

	/**
	 * A successful download answers with the bytes of the file, so a client that does not look at the status
	 * takes any answer with 200 for the content. A refusal of a download is told by its HTTP status as well.
	 * The body of the answer stays as it was.
	 *
	 * @param array $response The answer.
	 * @param array|null $params Parameters of the answer.
	 * @return array|null
	 */
	private function addDownloadHttpStatus(array $response, ?array $params): ?array
	{
		if(!empty($params['http_status']) || $this->getAction() !== 'download')
		{
			return $params;
		}

		$httpStatus = $this->resolveDownloadHttpStatus($response);
		if($httpStatus === null)
		{
			return $params;
		}

		$params = $params ?? array();
		$params['http_status'] = $httpStatus;

		return $params;
	}

	private function resolveDownloadHttpStatus(array $response): ?int
	{
		$status = $response['status'] ?? null;
		if($status === static::STATUS_SUCCESS)
		{
			return null;
		}

		if($status === static::STATUS_NOT_FOUND)
		{
			// The object is alive when the client knows another version of it or names it by another id:
			// a client taking 404 for a deletion must not remove its copy.
			if(isset($response['file']) || ($response['message'] ?? null) === self::MESSAGE_ELEMENT_ID_MISMATCH)
			{
				return 409;
			}

			// The object is there, its bytes are not: the client may try again later.
			return isset($response['message']) ? 500 : 404;
		}

		return match ($status)
		{
			static::STATUS_ACCESS_DENIED, static::STATUS_DENIED => 403,
			static::STATUS_NO_SPACE => 507,
			default => 500,
		};
	}

	/**
	 * Sends the answer as it is built and ends the request.
	 *
	 * @param array $response The answer.
	 * @param array|null $params Parameters of the answer: http_status.
	 * @return void
	 */
	protected function emitJsonResponse(array $response, ?array $params): void
	{
		$httpStatus = (int)($params['http_status'] ?? 0);
		// The parent sends only 403, 500 and 510.
		if(isset(self::HTTP_STATUS_LINES[$httpStatus]))
		{
			header('HTTP/1.1 ' . self::HTTP_STATUS_LINES[$httpStatus], true, $httpStatus);
		}

		parent::sendJsonResponse($response, $params);
	}

	protected function triggerOnBeforeAction($action)
	{
		$result = parent::triggerOnBeforeAction($action);
		if($result !== true && $action === 'download')
		{
			// An empty answer with 200 would be taken for an empty file.
			$this->sendJsonResponse(array(
				'status' => static::STATUS_DENIED,
				'message' => 'The download is refused',
			));
		}

		return $result;
	}

	private function storeUsagePerDay()
	{
		$today = date('Y-m-d');
		//BDisk does not keep cookies and sends only the session id, so the day is marked in the session too.
		$session = Application::getInstance()->getKernelSession();
		if(
			$this->request->getCookie(self::COOKIE_DISK_USAGE)
			|| ($session[self::SESSION_DISK_USAGE_DATE] ?? null) === $today
		)
		{
			return false;
		}

		$session[self::SESSION_DISK_USAGE_DATE] = $today;

		[$y, $m, $d] = explode('-', $today);

		//end of current day;
		$this->getApplication()->set_cookie(self::COOKIE_DISK_USAGE, 'Y', mktime(0, 0, 0, $m, $d + 1, $y));

		$event = new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_ON_AFTER_DISK_FIRST_USAGE_BY_DAY);
		$event->send();

		return true;
	}

	protected function processActionUpload()
	{
		$this->checkRequiredFilesParams(array('file'));
		$this->checkRequiredPostParams(array('name'));

		if(
			$this->compareStringVersion(
				$_SERVER['CONTENT_LENGTH'],
				(string)min(CUtil::unformat(ini_get('upload_max_filesize')), CUtil::unformat(ini_get('post_max_size')))) > 0
		)
		{
			$this->sendJsonResponse(array('status' => self::STATUS_TOO_BIG));
		}

		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}
		[$startRange, $endRange, $fileSize] = $this->getContentRange();

		$tmpFileManager = new Bitrix24Disk\UploadFileManager();
		$tmpFileManager
			->setToken($this->request->getPost('token'))
			->setUser($this->getUser())
			->setFileSize($fileSize)
			->setContentRange(array($startRange, $endRange))
		;
		if(!$tmpFileManager->upload($this->request->getPost('name'), $this->request->getFile('file')))
		{
			$this->errorCollection->add($tmpFileManager->getErrors());

			if($this->errorCollection->getErrorByCode(Bitrix24Disk\TmpFile::ERROR_CLOUD_APPEND_INVALID_CHUNK_SIZE))
			{
				$this->sendJsonResponse(array(
					'status' => self::STATUS_CHUNK_ERROR,
					'chunkSize' => $tmpFileManager->getChunkSize($this->request->getPost('name'), $fileSize),
				));
			}

			$this->sendJsonErrorResponse();
		}

		$this->sendJsonSuccessResponse(array(
			'token' => $tmpFileManager->getToken(),
		));
	}

	protected function processActionSnapshot()
	{
		//disables CBitrix24Cdn::bx24ReplaceStaticDomain(). Safe memory!
		$_REQUEST['disable_cdn'] = true;

		$this->enableIgnoreQuotaError();

		$pageState = $this->getPageStateFromRequest();

		$userStorageId = $this->getUserStorageId();
		$storage = $this->getStorageObject();
		$items = $storage
			->setStorageId($userStorageId)
			->getSnapshot($this->getVersionFromRequest(), $pageState, $nextPageState)
		;

		$paidLicense = $this->isLicensePaid();
		$this->sendJsonResponse(array(
			'settings' => array(
				'lockEnabled' => Configuration::isEnabledObjectLock(),
				'lockAllowed' => $paidLicense,

				'externalLinkEnabled' => Configuration::isEnabledExternalLink(),
				'externalLinkAllowed' => true,
			),
			'quota' => $this->getDiskQuotaData(),
			'snapshot' => $this->adjustSnapshotFormat($items),
			'nextPageState' => $nextPageState? (string)$nextPageState : null,
			'nextPageUrl' => $this->generateNextPageUrl($nextPageState),
		));
	}

	protected function adjustSnapshotFormat($items)
	{
		$apiDiskVersion = Desktop::getApiDiskVersion();
		if ($apiDiskVersion === 0)
		{
			//this is browser.
			return $items;
		}
		if (!($items instanceof \SplFixedArray))
		{
			return $items;
		}

		$minVersion = self::MIN_API_DISK_VERSION_FOR_JSON_LIST_IN_SNAPSHOT;
		if ($apiDiskVersion >= $minVersion)
		{
			//ready to work with json list
			if (PHP_VERSION_ID >= 81000)
			{
				return $items;
			}

			return $items->toArray();
		}

		if (PHP_VERSION_ID < 80100)
		{
			return $items;
		}

		//old bdisk version and php 8.1. Need to convert to object instead array.
		$itemsAsArray = $items->toArray();

		return (object)$itemsAsArray;
	}

	protected function generateNextPageUrl(Bitrix24Disk\PageState $pageState = null)
	{
		$urlManager = Driver::getInstance()->getUrlManager();
		return
			$urlManager->getHostUrl() .
			'/desktop_app/storage.php?' .
			http_build_query(array(
				'action' => 'snapshot',
				'version' => $this->getVersionFromRequest(),
				'pageState' => $pageState? (string)$pageState : '',
			))
		;
	}

	protected function isLicensePaid()
	{
		if(!Loader::includeModule('bitrix24'))
		{
			return true;
		}

		return \CBitrix24::isLicensePaid();
	}

	protected function processActionDownload()
	{
		$this->checkRequiredPostParams(array('id', 'version', 'extra', 'storageExtra', 'storageId'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$id = $this->request->getPost('id');
		$version = $this->request->getPost('version');

		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$extra = $storage->parseElementExtra($this->request->getPost('extra'));
		$this->refuseIfIdIsNotOfElement($storage, $id, $extra, false);

		$file = $storage->getFile($id, $extra);
		//not found or we have new version
		if (!$file || !isset($file['version']))
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_NOT_FOUND,
			));
		}
		elseif ($storage->compareVersion($file['version'], $version) != 0)
		{
			$this->sendJsonResponse([
				'status' => static::STATUS_NOT_FOUND,
				'file' => $file,
			]);
		}
		else
		{
			if(!$storage->sendFile($file))
			{
				$this->sendJsonResponse(array(
					'status' => static::STATUS_NOT_FOUND,
					'message' => 'Not found source file',
				));
			}
		}
	}

	protected function processActionDelete()
	{
		$this->enableIgnoreQuotaError();
		$this->checkRequiredPostParams(array('id', 'version', 'extra', 'storageExtra', 'storageId')); //isDirectory
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$id = $this->request->getPost('id');
		$version = $this->request->getPost('version');
		$isDirectory = $this->request->getPost('isDirectory') == 'true';

		$lastVersion = null;
		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$extra = $storage->parseElementExtra($this->request->getPost('extra'));
		// A delete addressed by another id than its object would remove what the client did not name.
		$this->refuseIfIdIsNotOfElement($storage, $id, $extra, $isDirectory);

		$element = $isDirectory?
			$storage->getDirectory($id, $extra):
			$storage->getFile($id, $extra);

		if($element)
		{
			if($storage->compareVersion($element['version'], $version) > 0)
			{
				$element['status'] = static::STATUS_OLD_VERSION;
				$this->sendJsonResponse($element);
			}
			$lastVersion = $isDirectory?
				$storage->deleteDirectory($element):
				$storage->deleteFile($element);
		}
		else //is already removed?
		{
			$lastVersion = $storage->getVersionDelete(array(
				'id' => $id,
				'version' => $version,
				'isDirectory' => $isDirectory,
				'extra' => $extra,
			));
		}

		if((bool)$lastVersion)
		{
			$event = new Event(
				Driver::INTERNAL_MODULE_ID,
				$isDirectory? self::EVENT_ON_AFTER_DISK_FOLDER_DELETE : self::EVENT_ON_AFTER_DISK_FILE_DELETE,
				array($element['extra']['id'], $element)
			);
			$event->send();

			$this->sendJsonSuccessResponse(array('version' => $this->storage->convertToExternalVersion((string)$lastVersion)));
		}
		$this->sendJsonResponse(array('status' => static::STATUS_NOT_FOUND));
	}

	protected function processActionDirectory()
	{
		$this->checkRequiredPostParams(array('name', 'storageExtra', 'storageId'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$directoryType = $this->request->getPost('directoryType');
		$folderName = $this->request->getPost('name');
		$inRoot = $this->request->getPost('inRoot') == 'true';
		$isUpdate = $this->request->getPost('update') == 'true';

		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));

		if(!$storage->isCorrectName($folderName, $msg))
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_DENIED,
				'message' => $msg,
			));
		}

		$folderName = trim($folderName);
		if ($folderName === '')
		{
			$this->sendJsonResponse([
				'status' => static::STATUS_DENIED,
				'message' => 'Directory name should not be empty',
			]);
		}

		$parentFolderId = null;
		if(!$inRoot)
		{
			$this->checkRequiredPostParams(array('parentExtra'));
			if($this->errorCollection->hasErrors())
			{
				$this->sendJsonErrorResponse();
			}

			$parentFolderExtra = $storage->parseElementExtra($this->request->getPost('parentExtra'));
			$parentFolderId = $parentFolderExtra['id'];
			//$parentFolderVersion = $_POST['version'];
		}

		if($isUpdate)
		{
			$this->checkRequiredPostParams(array('id', 'version'));
			if($this->errorCollection->hasErrors())
			{
				$this->sendJsonErrorResponse();
			}

			$id = $this->request->getPost('id');

			$folderExtra = $storage->parseElementExtra($this->request->getPost('extra'));
			$targetFolder = $storage->getDirectory($id, $folderExtra);
			if(empty($targetFolder))
			{
				$this->errorCollection->addOne(new Error('Not found directory to update'));
				$this->sendJsonErrorResponse();
			}

			$isSameName = $folderName == trim($targetFolder['name']);
			//it is the same directory todo this logic $storage->moveDirectory, but ....we have many query. Or refactor signature
			if($targetFolder['extra']['sectionId'] == $parentFolderId && $isSameName)
			{
				$this->sendJsonSuccessResponse($targetFolder);
			}
			$twinId = $this->findWindowsNameTwinOfRenameOrMove(
				$storage,
				$folderName,
				trim($targetFolder['name']),
				$targetFolder['extra']['sectionId'] ?? null,
				$parentFolderId,
				(int)$targetFolder['extra']['id'],
			);
			if($twinId)
			{
				$this->sendWindowsNameTwinOfFolderResponse();
			}
			if(!$isSameName)
			{
				$item = $storage->renameDirectory($folderName, $targetFolder['extra']['id'], $parentFolderId);
			}
			else
			{
				$item = $storage->moveDirectory($folderName, $targetFolder['extra']['id'], $parentFolderId);
			}

			if(!$item)
			{
				$this->errorCollection->addOne(new Error('Error in action move'));
				$this->sendJsonErrorResponse();
			}
			$event = new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_ON_AFTER_DISK_FOLDER_UPDATE, array($item['extra']['id'], $item));
			$event->send();

			$this->sendJsonSuccessResponse($item);
		}
		else
		{
			$this->refuseWindowsNameTwinOfFolder($storage, $folderName, $parentFolderId, null);
			//todo folder may make in storage root, but parentFolder not exist
			$item = $storage->addDirectory($folderName, $parentFolderId, array(
				'originalTimestamp' => $this->request->getPost('originalTimestamp'),
				'code' => $directoryType,
			));
		}

		if(empty($item))
		{
			$this->errorCollection->addOne(new Error('Error in makeDirectory'));
			$this->sendJsonErrorResponse();
		}
		$event = new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_ON_AFTER_DISK_FOLDER_ADD, array($item['extra']['id'], $item));
		$event->send();

		$this->sendJsonSuccessResponse($item);
	}

	protected function processActionGetChunkSize()
	{
		$this->checkRequiredPostParams(array('name', 'size'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$filename = $this->request->getPost('name');
		$size = (int)$this->request->getPost('size');

		if($size < 0)
		{
			throw new ArgumentException('Error in size');
		}

		$tmpFileManager = new Bitrix24Disk\UploadFileManager();
		$this->sendJsonSuccessResponse(array(
			'size' => $tmpFileManager->getChunkSize($filename, $size),
		));
	}

	protected function processActionRollbackUpload()
	{
		$this->enableIgnoreQuotaError();
		$this->checkRequiredPostParams(array('token'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$tmpFileManager = new Bitrix24Disk\UploadFileManager();
		$tmpFileManager
			->setToken($this->request->getPost('token'))
			->setUser($this->getUser())
		;

		if(!$tmpFileManager->rollbackByToken())
		{
			$this->errorCollection->add($tmpFileManager->getErrors());
			$this->sendJsonErrorResponse();
		}
		$this->sendJsonSuccessResponse();
	}

	protected function getMaxUploadSize()
	{
		$maxUploadSize = min(CUtil::unformat(ini_get('post_max_size')), CUtil::unformat(ini_get('upload_max_filesize')));
		$maxUploadSize -= 1024 * 200;

		return $maxUploadSize;
	}

	protected function processActionGetMaxUploadSize()
	{
		$this->sendJsonSuccessResponse(array(
			'size' => $this->getMaxUploadSize()
		));
	}

	protected function processActionUpdate()
	{
		$this->checkRequiredPostParams(array('storageExtra', 'storageId', 'name'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$tmpFile = $parentFolderId = $targetSectionId = $elementId = null;
		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$filename = $this->request->getPost('name');
		$token = $this->request->getPost('token');
		$inRoot = $this->request->getPost('inRoot') == 'true';
		$isUpdate = $this->request->getPost('update') == 'true';

		if($token)
		{
			$tmpFileManager = new Bitrix24Disk\UploadFileManager();
			$tmpFileManager
				->setToken($token)
				->setUser($this->getUser())
			;
			$tmpFile = $tmpFileManager->findUserSpecificTmpFileByToken();
			if(!$tmpFile)
			{
				throw new SystemException('Not found file by token');
			}
			$tmpFile->registerDelayedDeleteOnShutdown();
		}

		if(!$storage->isCorrectName($filename, $msg))
		{
			$tmpFile && ($tmpFile->delete());
			$this->sendJsonResponse(array(
				'status' => static::STATUS_DENIED,
				'message' => $msg,
			));
		}

		if($inRoot)
		{
			$storageExtra = $storage->getStorageExtra();
			$targetSectionId = $storageExtra['sectionId'] ?? null;
			$parentFolderId = $storageExtra['sectionId'] ?? null;
		}
		else
		{
			$this->checkRequiredPostParams(array('parentExtra'));
			if($this->errorCollection->hasErrors())
			{
				$this->sendJsonErrorResponse();
			}

			$parentFolderExtra = $storage->parseElementExtra($this->request->getPost('parentExtra'));
			$parentFolderId = $parentFolderExtra['id'];

			$folder = Folder::loadById($parentFolderId);
			if($folder && $folder->isLink())
			{
				$parentFolderId = $folder->getRealObjectId();
			}
		}

		if($isUpdate)
		{
			$this->checkRequiredPostParams(array('id', 'version'));
			if($this->errorCollection->hasErrors())
			{
				$this->sendJsonErrorResponse();
			}

			$version = $this->request->getPost('version');
			$fileExtra = $storage->parseElementExtra($this->request->getPost('extra'));
			$elementId = $fileExtra['id'];
			$this->refuseIfIdIsNotOfElement($storage, $this->request->getPost('id'), $fileExtra, false);

			$file = $storage->getFile($this->request->getPost('id'), $fileExtra);
			if(empty($file))
			{
				$this->sendJsonResponse(array(
					'status' => static::STATUS_NOT_FOUND,
				));
			}
			if(!empty($file['isDeleted']))
			{
				// A file in the trash takes neither content nor a new name: the client gets the deleted card.
				$file['status'] = static::STATUS_OLD_VERSION;
				$this->sendJsonResponse($file);
			}
			// A file named JSON before or after the save may hold such a text for its own sake.
			if(
				$tmpFile
				&& $this->makeUploadErrorBodyDetector()->isErrorBody(
					$tmpFile,
					(string)$filename,
					(string)$file['extra']['name'],
				)
			)
			{
				// The client wrote an error answer of a download into the file: it is not the content of it.
				$tmpFile->delete();
				$this->sendJsonResponse(array(
					'status' => static::STATUS_DENIED,
					'message' => 'Content looks like an error answer of the server',
				));
			}
			// The version is the time of synchronization: lock, unlock, rename and move move it on as well.
			// A save is a conflict only if the content itself changed after the version of the client.
			$baseFileId = (int)$file['revision'];
			$isBaseStale = $storage->compareVersion($file['version'], $version) > 0;
			$isSameContent = $tmpFile && $storage->isUploadSameAsContent($file, $tmpFile);
			$conflictMark = null;
			if($isBaseStale && !$isSameContent && $storage->isContentChangedAfter($file, $version))
			{
				// A real conflict: the content of the client becomes a new version over the head, which stays
				// in the history, if the history keeps it; otherwise the client keeps its change as a copy.
				$conflictMark = $this->makeConflictMark($storage, $file, $tmpFile, (string)$version);
				if(!$conflictMark)
				{
					$this->expectConflictCopy($storage, $file, $tmpFile);
					$file['status'] = static::STATUS_OLD_VERSION;
					$this->sendJsonResponse($file);
				}
			}

			if($isBaseStale)
			{
				// The name and the folder on the server are newer than the base of the client: a stale
				// client changes them only where it changed them itself, it does not undo the change of another.
				// A client that does not tell what it knew cannot tell its change apart: the server keeps its own.
				$clientExtra = $this->request->getPost('extra');
				$knownName = is_array($clientExtra) && isset($clientExtra['name'])
					? (string)$clientExtra['name']
					: null
				;
				if($knownName === null || ObjectNameKey::of((string)$filename) === ObjectNameKey::of($knownName))
				{
					$filename = $file['extra']['name'];
				}
				$knownParentId = $this->resolveRealFolderId((int)$fileExtra['sectionId']);
				// A save into the root names no folder: the root of the storage is the folder it asks for.
				$requestedParentId = $parentFolderId ?: $storage->getRootFolderId();
				if(!$knownParentId || $requestedParentId == $knownParentId)
				{
					$parentFolderId = $file['extra']['sectionId'];
				}
			}

			$isLockedByAnother = $tmpFile && !$isSameContent && $storage->isLockedByAnother($file);
			if($isLockedByAnother)
			{
				// The content cannot land, so neither do the name and the folder sent with it.
				if($this->isDesktopReadyForLockedStatus())
				{
					$this->sendLockedResponse($storage, (int)$elementId);
				}
				$filename = $file['extra']['name'];
				$parentFolderId = $file['extra']['sectionId'];
			}

			//todo simple check for move/rename
			$isMoveOrRename = $filename != $file['extra']['name'] || $parentFolderId != $file['extra']['sectionId'];
			$renameAfterContentUpdate = false;
			if($isMoveOrRename)
			{
				$twinId = $this->findWindowsNameTwinOfRenameOrMove(
					$storage,
					(string)$filename,
					$file['extra']['name'] ?? '',
					$file['extra']['sectionId'] ?? null,
					$parentFolderId,
					(int)$elementId,
				);
				if($twinId)
				{
					$opponentFile = $this->loadWindowsTwinCard($storage, $twinId);
					$opponentFile['status'] = static::STATUS_NON_UNIQUE_NAME;

					$this->sendJsonResponse($opponentFile);
				}

				// The name may differ from the stored one only by case or Unicode normalization.
				if(!$storage->isUnique($filename, $parentFolderId, $opponentId, (int)$elementId))
				{
					$opponentFile = array();
					if($opponentId)
					{
						$opponentFile = $storage->getFile(null, array('id' => $opponentId), true);
					}
					$opponentFile['status'] = static::STATUS_NON_UNIQUE_NAME;

					$this->sendJsonResponse($opponentFile);
				}

				// The only rival left is the file itself: the database takes the name for the stored one,
				// so it is a plain save and the name must not change unless the content does.
				$renameAfterContentUpdate =
					$tmpFile
					&& $parentFolderId == $file['extra']['sectionId']
					&& !$storage->isUnique($filename, $parentFolderId)
				;
			}

			if($isMoveOrRename && !$renameAfterContentUpdate)
			{
				if($filename != $file['extra']['name'])
				{
					$file = $storage->renameFile($filename, $elementId, $parentFolderId);
					if(!$file)
					{
						$this->errorCollection->addOne(new Error('Error in rename (update) file'));
						$this->sendJsonErrorResponse();
					}
				}

				if($parentFolderId != $file['extra']['sectionId'])
				{
					$file = $storage->moveFile($filename, $elementId, $parentFolderId);
				}

				if(!$file)
				{
					$this->errorCollection->addOne(new Error('Error in move/rename (update) file'));
					$this->sendJsonErrorResponse();
				}

				if(!$tmpFile)
				{
					$this->sendJsonSuccessResponse($file);
				}
			}

			if($tmpFile && $isSameContent)
			{
				// The file already holds this content: no version is written, the client gets the card.
				$this->sendSameContentSave(
					$storage,
					$file,
					$renameAfterContentUpdate ? array($filename, $elementId, $parentFolderId) : null,
				);
			}

			if($tmpFile) //update content
			{
				for($attempt = 1; ; $attempt++)
				{
					$file = $storage->updateFile($filename, $elementId, $tmpFile, array(
						'originalTimestamp' => $this->request->getPost('originalTimestamp'),
						'expectedBaseFileId' => $baseFileId,
						// A stale client may save over a content brought back by deleting the head version:
						// its write takes a version of its own, so the content it replaces stays in the history.
						'disableVersionJoin' => $isBaseStale,
						// A client that knows the status of a lock is told of it instead of getting a copy.
						'forkOnLock' => !$this->isDesktopReadyForLockedStatus(),
						'syncConflictMark' => $conflictMark,
					));
					if(
						$file
						|| $attempt > 1
						|| !$this->hasStorageError($storage, $storage::ERROR_CONTENT_VERSION_CONFLICT)
					)
					{
						break;
					}

					// Another write of the content landed between the check of the version and this one: once,
					// the content is written over it as a conflict version, if the history keeps the landed one.
					$currentFile = $this->findFileCard($storage, (int)$elementId);
					if($currentFile && $storage->isUploadSameAsContent($currentFile, $tmpFile))
					{
						// The landed write already holds the content of the client (a save sent twice): no conflict.
						$storage->clearErrors();
						$this->sendSameContentSave(
							$storage,
							$currentFile,
							$renameAfterContentUpdate ? array($filename, $elementId, $parentFolderId) : null,
						);
					}
					$conflictMark = $this->makeConflictMark($storage, $currentFile, $tmpFile, (string)$version);
					if(!$conflictMark)
					{
						break;
					}
					$storage->clearErrors();
					$baseFileId = (int)$currentFile['revision'];
				}
				if($file && $renameAfterContentUpdate)
				{
					$file = $storage->renameFile($filename, $elementId, $parentFolderId) ?: $file;
				}
				if($file)
				{
					$event = new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_ON_AFTER_DISK_FILE_UPDATE, array($file['extra']['id'], $file));
					$event->send();

					if($conflictMark)
					{
						$conflict = $this->completeConflictVersionSave($storage, $file);
						if(
							$conflict
							&& Desktop::getApiDiskVersion() >= self::MIN_API_DISK_VERSION_FOR_CONFLICT_VERSION
						)
						{
							$file['conflict'] = $conflict;
						}
					}

					$this->sendJsonSuccessResponse($file);
				}

				$this->errorCollection->add($storage->getErrors());
				if($this->errorCollection->getErrorByCode($storage::ERROR_CONTENT_VERSION_CONFLICT))
				{
					// Another write of the content landed between the check of the version and this one.
					$this->errorCollection->clear();
					$currentFile = $this->findFileCard($storage, (int)$elementId);
					$this->expectConflictCopy($storage, $currentFile, $tmpFile);
					$currentFile['status'] = static::STATUS_OLD_VERSION;
					$this->sendJsonResponse($currentFile);
				}
				if(
					$this->isDesktopReadyForLockedStatus()
					&& $this->errorCollection->getErrorByCode(File::ERROR_EXCLUSIVE_LOCK)
				)
				{
					// Another user locked the file between the check and the write.
					$this->errorCollection->clear();
					$this->sendLockedResponse($storage, (int)$elementId);
				}
				if($this->errorCollection->getErrorByCode($storage::ERROR_CREATE_FORK_FILE))
				{
					$urlManager = Driver::getInstance()->getUrlManager();
					/** @var Error $error */
					$error = $this->errorCollection->getErrorByCode($storage::ERROR_CREATE_FORK_FILE);
					/** @var File $forkedFile */
					$forkedFile = $error->getData();
					$this->errorCollection->clear();

					$this->errorCollection[] = new Error(
						$urlManager->getUrlFocusController('showObjectInGrid', array('objectId' => $forkedFile->getId())),
						self::ERROR_CREATE_FORK_FILE
					);

					$this->sendJsonErrorResponse();
				}

				$this->sendJsonResponse(array(
					'status' => static::STATUS_DENIED,
					'message'=> 'Error in updateFile',
				));
			}

			$this->sendJsonSuccessResponse($file);
		}
		elseif($tmpFile)
		{
			// A name that is another one on Windows is taken as that name: the client gets its rival. Without the
			// right to add the names of the folder are not told: the add is refused for rights.
			$targetFolderId = (int)($parentFolderId ?: $storage->getRootFolderId());
			$twinId = $storage->canAddToFolder($targetFolderId)
				? $storage->findWindowsNameTwinId((string)$filename, $targetFolderId)
				: null
			;
			if($twinId)
			{
				$opponentFile = $this->loadWindowsTwinCard($storage, $twinId);
				$opponentFile['status'] = static::STATUS_OLD_VERSION;

				$this->sendJsonResponse($opponentFile);
			}

			if(!$storage->isUnique($filename, $parentFolderId, $opponentId))
			{
				$opponentFile = array();
				$fixedBadFile = false;
				if ($opponentId)
				{
					$fixedBadFile = $this->tryToFixInvalidDeletedFile($opponentId);
				}

				if (!$fixedBadFile)
				{
					if($opponentId)
					{
						$opponentFile = $storage->getFile(null, array('id' => $opponentId), true);
					}
					$opponentFile['status'] = static::STATUS_OLD_VERSION;

					$this->sendJsonResponse($opponentFile);
				}
			}

			$newFile = $storage->addFile($filename, $parentFolderId, $tmpFile, array('originalTimestamp' => $this->request->getPost('originalTimestamp')));

			if($newFile)
			{
				$event = new Event(Driver::INTERNAL_MODULE_ID, self::EVENT_ON_AFTER_DISK_FILE_ADD, array($newFile['extra']['id'], $newFile));
				$event->send();

				$this->linkConflictCopy($storage, $newFile);

				$this->sendJsonSuccessResponse($newFile);
			}
			//else denied
		}

		$this->sendJsonResponse(array(
			'status' => static::STATUS_DENIED,
			'message'=> 'Error in add/update file',
		));
	}

	/**
	 * A folder named as another one on Windows only would mix two folders into one path there: it is refused,
	 * not merged into the rival.
	 */
	private function refuseWindowsNameTwinOfFolder(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		string $folderName,
		$parentFolderId,
		?int $excludeId,
	): void
	{
		$parentId = (int)($parentFolderId ?: $storage->getRootFolderId());
		// Without the right to add the names of the folder are not told: the add is refused for rights.
		if(!$storage->canAddToFolder($parentId) || !$storage->findWindowsNameTwinId($folderName, $parentId, $excludeId))
		{
			return;
		}

		$this->sendWindowsNameTwinOfFolderResponse();
	}

	/**
	 * A twin hidden from the user still makes the pair for those who see both: the name is refused, but the card
	 * is told only of an object the user can read.
	 */
	private function loadWindowsTwinCard(Bitrix24Disk\Legacy\AbstractStorage $storage, int $twinId): array
	{
		if(!$storage->canReadObject($twinId))
		{
			return array();
		}

		return $storage->getFile(null, array('id' => $twinId), true) ?: array();
	}

	private function sendWindowsNameTwinOfFolderResponse(): void
	{
		$this->sendJsonResponse(array(
			'status' => static::STATUS_DENIED,
			'message' => 'Name differs only by trailing dots or spaces',
		));
	}

	/**
	 * A rename is made in the folder the object is in, and a move then takes it with the name it has: the new
	 * name must not be a twin in either of the two folders.
	 */
	private function findWindowsNameTwinOfRenameOrMove(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		string $newName,
		string $currentName,
		$currentParentId,
		$targetParentId,
		int $objectId,
	): ?int
	{
		$rootId = $storage->getRootFolderId();
		$folderIds = array((int)($targetParentId ?: $rootId));
		if($newName !== $currentName)
		{
			$folderIds[] = (int)($currentParentId ?: $rootId);
		}

		foreach(array_unique($folderIds) as $folderId)
		{
			$twinId = $storage->findWindowsNameTwinId($newName, $folderId, $objectId);
			if($twinId)
			{
				return $twinId;
			}
		}

		return null;
	}

	protected function makeUploadErrorBodyDetector(): Bitrix24Disk\Legacy\UploadErrorBodyDetector
	{
		return new Bitrix24Disk\Legacy\UploadErrorBodyDetector();
	}

	/**
	 * Only a client of this version of the API and later handles the status of a lock: an older one could take
	 * an unknown status for a success and keep its change unsent, so it gets the copy in the saved files.
	 */
	private function isDesktopReadyForLockedStatus(): bool
	{
		return Desktop::getApiDiskVersion() >= self::MIN_API_DISK_VERSION_FOR_LOCKED_STATUS;
	}

	/**
	 * Answers a save of the content the file already holds: no version is written, but the new name and folder
	 * of the client land, if given as [name, id of the file, id of the folder].
	 */
	private function sendSameContentSave(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		array $file,
		?array $rename,
	): void
	{
		if($rename)
		{
			[$filename, $elementId, $parentFolderId] = $rename;
			$renamedFile = $storage->renameFile($filename, $elementId, $parentFolderId);
			if(!$renamedFile)
			{
				$this->errorCollection->addOne(new Error('Error in rename (update) file'));
				$this->sendJsonErrorResponse();
			}
			// Another content may have landed meanwhile: the client keeps the card of the content it holds.
			if((int)$renamedFile['revision'] === (int)$file['revision'])
			{
				$file = $renamedFile;
			}
		}
		$this->sendJsonSuccessResponse($storage->completeSameContentSave($file));
	}

	/**
	 * The mark of the conflict version a real conflict of the save is settled by, or null if the client gets
	 * old_version. Only content takes a version; a client that does not know the status of a lock keeps
	 * old_version instead of a copy in the saved files of the user.
	 */
	private function makeConflictMark(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		array $file,
		?Bitrix24Disk\TmpFile $tmpFile,
		string $clientVersion,
	): ?SyncConflictMark
	{
		if(
			!$tmpFile
			|| !$file
			|| !$storage->canWriteConflictVersion($file)
			|| (!$this->isDesktopReadyForLockedStatus() && $storage->isLockedByAnother($file))
		)
		{
			return null;
		}

		return $storage->buildSyncConflictMark($file, $clientVersion, $this->getDeviceName());
	}

	/**
	 * The name of the device the client runs on, if it tells it.
	 */
	private function getDeviceName(): ?string
	{
		$deviceName = $this->request->getPost('deviceName');
		if(!is_string($deviceName) || trim($deviceName) === '')
		{
			return null;
		}

		return mb_substr(trim($deviceName), 0, self::MAX_DEVICE_NAME_LENGTH);
	}

	/**
	 * A real conflict answered old_version makes the client upload its change as a copy: it is expected, to be
	 * linked to the file. A client that does not know the status of a lock gets old_version for the lock alone.
	 * The answer to the client does not depend on it.
	 */
	private function expectConflictCopy(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		array $file,
		?Bitrix24Disk\TmpFile $tmpFile,
	): void
	{
		try
		{
			if(
				!$tmpFile
				|| !$file
				|| (!$this->isDesktopReadyForLockedStatus() && $storage->isLockedByAnother($file))
			)
			{
				return;
			}

			$storage->expectConflictCopy($file);
		}
		catch(\Throwable $exception)
		{
			$this->logSyncConflictError('Sync conflict copy expectation failed: {message}', $exception);
		}
	}

	/**
	 * The conflict version is written: the answer to the client is a success whatever fails after the write,
	 * only the conflict field is left out of it then.
	 */
	private function completeConflictVersionSave(Bitrix24Disk\Legacy\AbstractStorage $storage, array $file): array
	{
		try
		{
			return $storage->completeConflictVersionSave($file);
		}
		catch(\Throwable $exception)
		{
			$this->logSyncConflictError('Sync conflict version completion failed: {message}', $exception);
		}

		return array();
	}

	/**
	 * The answer to the client does not depend on the link of an expected conflict copy and on the notification.
	 */
	private function linkConflictCopy(Bitrix24Disk\Legacy\AbstractStorage $storage, array $newFile): void
	{
		try
		{
			$storage->linkConflictCopy($newFile);
		}
		catch(\Throwable $exception)
		{
			$this->logSyncConflictError('Sync conflict copy link failed: {message}', $exception);
		}
	}

	private function logSyncConflictError(string $message, \Throwable $exception): void
	{
		try
		{
			LoggerFactory::create('sync_conflict')->error($message, ['message' => $exception->getMessage()]);
		}
		catch(\Throwable)
		{
			// Logging must not change the answer of the save.
		}
	}

	private function hasStorageError(Bitrix24Disk\Legacy\AbstractStorage $storage, string $code): bool
	{
		foreach($storage->getErrors() as $error)
		{
			if($error instanceof Error && $error->getCode() === $code)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Answers that the file is locked by another user, with the card of the file and its lock.
	 */
	private function sendLockedResponse(Bitrix24Disk\Legacy\AbstractStorage $storage, int $fileId): void
	{
		$card = $this->findFileCard($storage, $fileId);
		$card['status'] = static::STATUS_LOCKED;

		$this->sendJsonResponse($card);
	}

	/**
	 * Answers not_found when the id the client sent does not name the object of its extra.
	 */
	private function refuseIfIdIsNotOfElement(
		Bitrix24Disk\Legacy\AbstractStorage $storage,
		$id,
		array $extra,
		bool $isDirectory,
	): void
	{
		if($storage->isIdOfElement($id, $extra, $isDirectory))
		{
			return;
		}

		$this->sendJsonResponse(array(
			'status' => static::STATUS_NOT_FOUND,
			'message' => self::MESSAGE_ELEMENT_ID_MISMATCH,
		));
	}

	/**
	 * Returns the card of the file as it is stored now, or an empty array.
	 */
	private function findFileCard(Bitrix24Disk\Legacy\AbstractStorage $storage, int $fileId): array
	{
		$file = $fileId > 0 ? $storage->getFile(null, array('id' => $fileId), true) : null;

		return is_array($file) ? $file : array();
	}

	/**
	 * Returns the id of the real folder behind the given one (the folder itself if it is not a link), or 0.
	 */
	private function resolveRealFolderId(int $folderId): int
	{
		if($folderId <= 0)
		{
			return 0;
		}

		$folder = Folder::loadById($folderId);
		if(!$folder)
		{
			return $folderId;
		}

		return (int)($folder->isLink() ? $folder->getRealObjectId() : $folderId);
	}

	protected function tryToFixInvalidDeletedFile($fileId)
	{
		$file = File::loadById($fileId);
		if ($file && $file->getDeletedType() == ObjectTable::DELETED_TYPE_CHILD)
		{
			$parentFolder = $file->getParent();
			if ($parentFolder && $parentFolder->getDeletedType() != ObjectTable::DELETED_TYPE_ROOT)
			{
				$file->markDeleted($file->getDeletedBy());

				return true;
			}
		}

		return false;
	}

	/**
	 * Fake action to track BDisk disconnection.
	 */
	protected function processActionDisconnect()
	{
		$information = new Bitrix24Disk\Information($this->getUser());
		$information
			->setUninstallationDatetime(time())
			->setDiskSpaceUsage(0)
		;
	}

	protected function processActionUpdateDiskUsage()
	{
		$information = new Bitrix24Disk\Information($this->getUser());
		$information->setDiskSpaceUsage((int)$this->request->getPost('size'));
		if (!$information->hasInstallationDatetime())
		{
			$information->setInstallationDatetime(time());
		}
	}

	protected function processActionInitialize()
	{
		$information = new Bitrix24Disk\Information($this->getUser());
		if (!$information->hasInstallationDatetime())
		{
			$information->setInstallationDatetime(time());
		}

		$this->enableIgnoreQuotaError();
		$userStorageId = $this->getUserStorageId();
		$storage = $this->getStorageObject();
		$storage->setStorageId($userStorageId);

		$userModel = User::loadById($this->getUser()->getId());
		if (!$userModel)
		{
			throw new ObjectNotFoundException("Could not find user model for id {$this->getUser()->getId()}");
		}

		$storageModel = Driver::getInstance()->getStorageByUserId($this->getUser()->getId());
		if(!$storageModel)
		{
			throw new ObjectNotFoundException("Could not find storage model for user {$this->getUser()->getId()}");
		}

		$isExtranetUser = $userModel->isExtranetUser();

		$this->sendJsonSuccessResponse(array(
			'userId' => (string)$this->getUser()->getID(),
			'userStorageId' => $storage->getStringStorageId(),
			'pathToUserLib' => $this->getPathToUserLib($userModel, $storageModel),
			'pathToDiscuss' => $this->getPathToDiscuss($userModel),
			'userStorageExtra' => array(
				'iblockId' => (string)$userStorageId['IBLOCK_ID'],
				'sectionId'=> (string)$userStorageId['IBLOCK_SECTION_ID'],
			),
			'isB24' => (bool)isModuleInstalled('bitrix24'),
			'isExtranetUser' => (bool)$isExtranetUser,

			'version'=> self::VERSION,
			'token_sid' => bitrix_sessid(),

			'defaultChunkSize' => Bitrix24Disk\UploadFileManager::DEFAULT_CHUNK_SIZE,
			'maxChunkSize' => $this->getMaxUploadSize(),
		));
	}

	protected function processActionGetDiskSpace()
	{
		$this->enableIgnoreQuotaError();

		$diskQuota = new \CDiskQuota();
		$freeSpace = $diskQuota->getDiskQuota();
		if($freeSpace === true)
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_UNLIMITED,
				'freeSpace' => null,
				'diskSpace' => (float)COption::getOptionInt('main', 'disk_space', 0)*1024*1024,
			));
		}

		$this->sendJsonResponse(array(
			'status' => static::STATUS_LIMITED,
			'freeSpace' => $freeSpace === false? 0 : $freeSpace,
			'diskSpace' => (float)COption::getOptionInt('main', 'disk_space', 0)*1024*1024,
		));
	}

	protected function processActionGetDiskQuota()
	{
		$this->sendJsonResponse($this->getDiskQuotaData());
	}

	private function getPathToDiscuss(User $userModel)
	{
		$pathToDiscuss = '/';
		if($userModel->isExtranetUser())
		{

			$siteId = CExtranet::getExtranetSiteID();

			$site = CSite::getArrayByID($siteId);
			if(!empty($site['DIR']))
			{
				return  '/' . trim($site['DIR'], '/') . '/';
			}
		}
		else
		{
			$userPage = \COption::getOptionString('socialnetwork', 'user_page', false, SITE_ID);
			if($userPage)
			{
				$pathToDiscuss = $userPage . $this->getUser()->getId() . '/blog/';
			}
		}

		return $pathToDiscuss;
	}

	private function getPathToUserLib(User $userModel, Storage $storageModel)
	{
		return $storageModel->getProxyType()->getBaseUrlFolderList();
	}

	protected function onBeforeActionGetPublicLink()
	{
		if(!Configuration::isEnabledExternalLink())
		{
			return new EventResult(EventResult::ERROR);
		}

		return new EventResult(EventResult::SUCCESS);
	}

	protected function processActionGetPublicLink()
	{
		$this->checkRequiredPostParams(array('id', 'extra', 'storageExtra', 'storageId'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$id = $this->request->getPost('id');

		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$extra = $storage->parseElementExtra($this->request->getPost('extra'));

		$object = $storage->getFile($id, $extra);
		if (!$object)
		{
			$object = $storage->getDirectory($id, $extra);
		}

		//not found or we have new version
		if(!$object)
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_NOT_FOUND,
			));
		}

		$publicLink = $storage->getPublicLink($object);
		if ($publicLink)
		{
			$storage->clearErrors();
		}

		$this->sendJsonSuccessResponse(array(
		   'link' => $publicLink,
		));
	}

	protected function processActionLock()
	{
		$this->checkRequiredPostParams(array('id', 'extra', 'storageExtra', 'storageId'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$id = $this->request->getPost('id');

		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$extra = $storage->parseElementExtra($this->request->getPost('extra'));

		$file = $storage->getFile($id, $extra);
		if(!$file)
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_NOT_FOUND,
			));
		}

		if($storage->lockFile($file))
		{
			// The lock moves the version of the file on: the client gets it at once.
			$this->sendJsonSuccessResponse($this->findFileCard($storage, (int)$file['extra']['id']));
		}
		else
		{
			$this->sendJsonErrorResponse();
		}
	}

	protected function processActionUnlock()
	{
		$this->checkRequiredPostParams(array('id', 'extra', 'storageExtra', 'storageId'));
		if($this->errorCollection->hasErrors())
		{
			$this->sendJsonErrorResponse();
		}

		$id = $this->request->getPost('id');

		$storage = $this->getStorageObject($this->request->getPost('storageExtra'), $this->request->getPost('storageId'));
		$extra = $storage->parseElementExtra($this->request->getPost('extra'));

		$file = $storage->getFile($id, $extra);
		if(!$file)
		{
			$this->sendJsonResponse(array(
				'status' => static::STATUS_NOT_FOUND,
			));
		}

		if($storage->unlockFile($file))
		{
			// The lock moves the version of the file on: the client gets it at once.
			$this->sendJsonSuccessResponse($this->findFileCard($storage, (int)$file['extra']['id']));
		}
		else
		{
			$this->sendJsonErrorResponse();
		}
	}

	/**
	 * @see getallheaders()
	 * @return array|false
	 */
	private function getAllHeaders()
	{
		if (!function_exists('getallheaders'))
		{
			$headers = array();
			foreach ($_SERVER as $name => $value)
			{
				if (mb_substr($name, 0, 5) == 'HTTP_')
				{
					$headerName = str_replace(' ', '-', ucwords(mb_strtolower(str_replace('_', ' ', mb_substr($name, 5)))));
					$headers[$headerName] = $value;
				}
			}

			return $headers;
		}
		return getallheaders();
	}

	/**
	 * Return null, if not such range.
	 * Return array($start, $end, $length)
	 * @return array|null|false
	 */
	private function getContentRange()
	{
		$headers = $this->getAllHeaders();

		$normalizedHeaders = [];
		foreach ($headers as $name => $value) {
			$normalizedHeaders[strtolower($name)] = $value;
		}

		$contentRange = $normalizedHeaders['content-range']
			?? $_SERVER['HTTP_CONTENT_RANGE']
			?? $_SERVER['CONTENT_RANGE']
			?? $_SERVER['REDIRECT_HTTP_CONTENT_RANGE']
			?? $_SERVER['REDIRECT_CONTENT_RANGE']
			?? null;

		if (!$contentRange)
		{
			return false;
		}

		if (!preg_match('/(\d+)-(\d+)\/(\d+)$/', $contentRange, $match))
		{
			return null;
		}

		return [$match[1], $match[2], $match[3]];
	}

	/**
	 * @param $a
	 * @param $b
	 * @return int (1, -1, 0)
	 */
	private function compareStringVersion($a , $b)
	{
		$a = str_pad($a, mb_strlen($b), '0', STR_PAD_LEFT);
		$b = str_pad($b, mb_strlen($a), '0', STR_PAD_LEFT);

		return strcmp($a, $b);
	}

	private function enableIgnoreQuotaError()
	{
		$this->ignoreQuotaError = true;
	}

	/**
	 * @return int|null|string
	 */
	private function getVersionFromRequest()
	{
		$version = $this->request->getPost('version');
		if(!$version)
		{
			$version = $this->request->getQuery('version');
		}

		if(!$version)
		{
			$version = 0;

			return $version;
		}

		return $version;
	}

	/**
	 * @return Bitrix24Disk\PageState|null
	 */
	private function getPageStateFromRequest()
	{
		$pageStateString = $this->request->getPost('pageState');
		if(!$pageStateString)
		{
			$pageStateString = $this->request->getQuery('pageState');
		}

		if(!$pageStateString)
		{
			return null;
		}

		return Bitrix24Disk\PageState::createFromSignedString($pageStateString);
	}

	private function ignoreQuotaError()
	{
		return (bool)$this->ignoreQuotaError;
	}

	private function appendLastErrorToErrorCollection()
	{
		$lastError = $this->getApplication()->LAST_ERROR;
		if($lastError instanceof CAdminException)
		{
			$this->errorCollection->addOne(new Error($lastError->getMessages()));
		}
	}

	private function isQuotaError()
	{
		foreach($this->getApplication()->ERROR_STACK + array($this->getApplication()->LAST_ERROR) as $error)
		{
			if(!($error instanceof CAdminException))
			{
				continue;
			}
			if($error->getID() == 'QUOTA_BAD')
			{
				return true;
			}
			if(!is_array($error->getMessages()))
			{
				continue;
			}
			foreach ($error->getMessages() as $msg)
			{
				if($msg['id'] == 'QUOTA_BAD')
				{
					return true;
				}
			}
			unset($msg);
		}

		return false;
	}

	/**
	 * Names the refusal in the answer, when the transport map has a name for it and the answer
	 * carries none of its own yet.
	 *
	 * Only two statuses of this protocol name no reason: `error` and `denied` are what an action
	 * answers with when it could not say closer what went wrong, and a name from the map is exactly
	 * what they lack. Every other status - a lock held by somebody else, a version older than the
	 * stored one, a name already taken, a quota, and every successful answer as well - already
	 * answers the question the client asked, and the client acts on that word; a refusal lying in
	 * the error collection must not take its place, or the answer of one action would depend on
	 * what another has left behind.
	 *
	 * @param mixed $response Answer being built.
	 * @param Error[] $errors Errors left behind by the action and by the storage.
	 * @return mixed
	 */
	private function applyTransportStatus($response, array $errors)
	{
		$namelessRefusals = array(self::STATUS_ERROR, self::STATUS_DENIED);
		if(!is_array($response) || !in_array($response['status'] ?? null, $namelessRefusals, true))
		{
			return $response;
		}

		$transportStatus = $this->findTransportStatus($errors);
		if($transportStatus !== null)
		{
			$response['status'] = $transportStatus;
		}

		return $response;
	}

	/**
	 * Status this response carries for a domain refusal the transport map knows, or null when it
	 * knows none of them: then the status stays the one the action has set.
	 *
	 * @param Error[] $errors Errors of the controller and of the storage.
	 * @return string|null
	 */
	private function findTransportStatus(array $errors)
	{
		foreach($errors as $error)
		{
			$status = WriteErrorTransportMap::getDesktopStatus((string)$error->getCode());
			if($status !== null)
			{
				return $status;
			}
		}

		return null;
	}

	private function getUserStorageId()
	{
		$storage = Driver::getInstance()->getStorageByUserId($this->getUser()->getId());
		if(!$storage)
		{
			$storage = Driver::getInstance()->addUserStorage($this->getUser()->getId());
		}
		if(!$storage)
		{
			$this->errorCollection->addOne(new Error("Could not find storage for user {$this->getUser()->getId()}"));
			throw new SystemException("Could not find storage for user {$this->getUser()->getId()}");
		}

		return array(
			'IBLOCK_ID' => $storage->getId(),
			'IBLOCK_SECTION_ID' => $storage->getRootObjectId(),
		);
	}

	protected function getStorageObject(array $extra = array(), $storageId = '')
	{
		if(!empty($extra))
		{
			$extra = $this->storage->parseStorageExtra($extra);
			$this->storage->setStorageId(array(
				'IBLOCK_ID' => $extra['iblockId'],
				'IBLOCK_SECTION_ID' => $extra['sectionId'],
			));

			if($storageId && $storageId != $this->storage->getStringStorageId())
			{
				throw new ArgumentException('Wrong storage id!');
			}
			if(!$this->storage->getUserStorage())
			{
				throw new BadStorageAfterMigrateException;
			}
		}
		return $this->storage;
	}

	private function getDiskQuotaData()
	{
		$this->enableIgnoreQuotaError();
		$diskQuota = new \CDiskQuota();
		$quota = $diskQuota->getDiskQuota();
		if($quota === true)
		{
			return array(
				'status' => static::STATUS_UNLIMITED,
				'quota' => null,
			);
		}

		return array(
			'status' => static::STATUS_LIMITED,
			'quota' => $quota === false ? 0 : $quota,
		);
	}
}
