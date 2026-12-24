<?php

namespace Bitrix\Disk;

use Bitrix\Disk\Internal\Access\ConvertedPreviewRequest;
use Bitrix\Disk\Internal\Access\PasswordProtectedPreviewRequest;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Access\ShowOriginalPolicy;
use Bitrix\Disk\Internal\Service\CardDownloadHeaders;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Security\ParameterSigner;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class DownloadController extends Internals\Controller
{
	const ERROR_COULD_NOT_FIND_VERSION   = 'DISK_DC_22003';
	const ERROR_COULD_NOT_FIND_FILE      = 'DISK_DC_22004';
	const ERROR_BAD_RIGHTS               = 'DISK_DC_22005';
	const ERROR_COULD_NOT_FIND_REAL_FILE = 'DISK_DC_22006';

	protected UnifiedLinkAccessService $unifiedLinkAccessService;
	protected UnifiedLinkUrl $unifiedLinkUrl;
	protected DownloadAccess $downloadAccess;
	protected $fileId;
	protected $versionId;
	/** @var File */
	protected $file;
	/** @var Version */
	protected $version;

	public function __construct()
	{
		parent::__construct();
		$serviceLocator = ServiceLocator::getInstance();
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);
		$this->downloadAccess = $serviceLocator->get(DownloadAccess::class);
	}

	protected function listActions()
	{
		return array(
			'showFile' => array(
				'method' => array('GET'),
				'redirect_on_auth' => true,
				'close_session' => true,
			),
			'showPreview' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'showView' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'showViewHtml' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'showVersionView' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'transformOnOpen' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'showTransformationInfo' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'downloadFile',
			'downloadVersion',
			'downloadArchive' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
			'copyToMe' => array(
				'method' => array('POST', 'GET'),
				'check_csrf_token' => true,
			),
			'downloadByExternalLink' => array(
				'method' => array('GET'),
				'close_session' => true,
			),
		);
	}

	protected function onBeforeActionShowFile()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionShowPreview()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionShowView()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionShowViewHtml()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionShowVersionView()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionShowTransformationInfo()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onBeforeActionDownloadFile()
	{
		return $this->onWorkWithOneFile(true);
	}

	protected function onBeforeActionDownloadVersion()
	{
		return $this->onWorkWithOneFile(true);
	}

	protected function onBeforeActionCopyToMe()
	{
		return $this->onWorkWithOneFile(true);
	}

	protected function onBeforeActionTransformOnOpen()
	{
		return $this->onWorkWithOneFile();
	}

	protected function onWorkWithOneFile($shouldCheckDownload = false)
	{
		if(!$this->checkRequiredGetParams(array('fileId')))
		{
			return new EventResult(EventResult::ERROR);
		}

		$this->fileId = (int)$this->request->getQuery('fileId');
		if($this->request->getQuery('versionId'))
		{
			$this->versionId = (int)$this->request->getQuery('versionId');
		}

		$this->file = File::loadById($this->fileId, array('STORAGE'));
		if(!$this->file)
		{
			$this->errorCollection->addOne(new Error(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_FILE'), self::ERROR_COULD_NOT_FIND_FILE));

			return new EventResult(EventResult::ERROR);
		}

		if($this->file instanceof FileLink && !$this->file->getRealObject())
		{
			$this->errorCollection->addOne(new Error(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_FILE'), self::ERROR_COULD_NOT_FIND_REAL_FILE));

			return new EventResult(EventResult::ERROR);
		}
		//todo refactor. The method send response. It's bad.
		$this->checkPermissions($shouldCheckDownload);

		return new EventResult(EventResult::SUCCESS);
	}

	protected function checkPermissions($shouldCheckDownload = false)
	{
		$securityContext = $this->file->getStorage()->getCurrentUserSecurityContext($this->hasUnifiedLinkAccess());

		$hasAccess = $shouldCheckDownload
			? $this->file->canDownload($securityContext)
			: $this->file->canRead($securityContext)
		;

		if(!$hasAccess)
		{
			$this->sendBadRightsResponse();
		}
	}

	private function sendBadRightsResponse(): void
	{
		$this->errorCollection->addOne(
			new Error(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_BAD_RIGHTS'), self::ERROR_BAD_RIGHTS),
		);

		if(Desktop::getDiskVersion())
		{
			$this->sendJsonErrorResponse();
		}
		//general for user we show simple message
		$this->sendResponse(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_BAD_RIGHTS'));
	}

	protected function hasUnifiedLinkAccess(): bool
	{
		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);
		if (!is_string($uls) || !$this->file->supportsUnifiedLink())
		{
			return false;
		}

		$isSignatureValid = $this->versionId
			? $this->unifiedLinkAccessService->validateUlsForVersion(
				objectId: $this->file->getId(),
				versionId: $this->versionId,
				uls: $uls,
			)
			: $this->unifiedLinkAccessService->validateUlsForObjectId(
				objectId: $this->file->getId(),
				uls: $uls,
			)
		;

		return $isSignatureValid && $this->unifiedLinkAccessService->check($this->file)->canRead();
	}

	protected function processActionDownloadFile()
	{
		$result = (new Document\Vibeoffice\SavedDownloadSynchronizer())->synchronize($this->file);
		if (!$result->isSuccess())
		{
			$this->sendDownloadUnavailableResponse();

			return;
		}
		$fileData = null;
		if ($result->getData()['synchronized'])
		{
			$fileData = Document\Vibeoffice\SavedDownloadSynchronizer::readOnPrimary(function () {
				$file = File::loadById((int)$this->file->getId(), ['STORAGE']);
				if (!$file || (int)$file->getRealObjectId() !== (int)$this->file->getRealObjectId()
					|| ($file instanceof FileLink && !$file->getRealObject()))
				{
					return null;
				}
				$this->file = $file;
				$this->checkPermissions(true);

				return $file->getFile();
			});
			if (!is_array($fileData) || $fileData === [])
			{
				$this->sendDownloadUnavailableResponse();

				return;
			}
		}

		$fileData ??= $this->file->getFile();
		if (empty($fileData))
		{
			$this->sendFileNotFoundResponse();

			return;
		}
		$options = [
			'force_download' => true,
			'cache_time' => Configuration::DEFAULT_CACHE_TIME,
			'attachment_name' => $this->file->getName(),
		];
		$response = null;
		$originalHeaders = null;
		if ($this->request->getQuery(UrlManager::CARD_DOWNLOAD_PARAMETER) === UrlManager::CARD_DOWNLOAD_VALUE)
		{
			$options['prevent_work_with_preview'] = true;
			$response = Context::getCurrent()->getResponse();
			$originalHeaders = $response->getHeaders();
			$response->setHeaders(new CardDownloadHeaders($originalHeaders));
		}
		else
		{
			(new PasswordProtectedPreviewRequest())->answer($this->file);
		}

		try
		{
			\CFile::viewByUser($fileData, $options);
		}
		finally
		{
			if ($originalHeaders !== null)
			{
				$response->setHeaders($originalHeaders);
			}
		}
	}

	private function sendDownloadUnavailableResponse(): void
	{
		\Bitrix\Main\Context::getCurrent()->getResponse()->setStatus('503 Service Unavailable');
		$this->errorCollection[] = new Error(
			Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_FILE'), self::ERROR_COULD_NOT_FIND_FILE,
		);
		$this->sendJsonErrorResponse();
	}

	/**
	 * The object is in place, but its record in b_file is lost: there is nothing to hand over.
	 */
	private function sendFileNotFoundResponse(): void
	{
		\Bitrix\Main\Context::getCurrent()->getResponse()->setStatus('404 Not Found');
		$this->errorCollection[] = new Error(
			Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_FILE'), self::ERROR_COULD_NOT_FIND_FILE,
		);
		$this->sendJsonErrorResponse();
	}

	protected function processActionShowViewHtml($pathToView, $mode = '', $print = '', $preview = '', $sizeType = '', $printUrl = '', $autostart = 'Y')
	{
		$printParam = $iframe = 'N';
		if($mode === 'iframe')
		{
			$iframe = 'Y';
			if($print === 'Y')
			{
				$printParam = 'Y';
			}
		}
		$elementId = 'bx_ajaxelement_' . $this->file->getId() . '_' . randString(4);
		$this->version = $this->file->getVersion($this->versionId);
		if($this->version)
		{
			$view = $this->version->getView();
		}
		else
		{
			$view = $this->file->getView();
		}
		$html = $view->render(array(
			'PATH' => $pathToView,
			'IFRAME' => $iframe,
			'ID' => $elementId,
			'PRINT' => $printParam,
			'PREVIEW' => $preview,
			'SIZE_TYPE' => $sizeType,
			'PRINT_URL' => $printUrl,
			'AUTOSTART' => ($autostart !== 'Y' ? 'N' : 'Y'),
		));
		if($iframe == 'Y')
		{
			echo $html;
		}
		else
		{
			$result = array('html' => $html, 'innerElementId' => $elementId);
			$result = array_merge($result, $view->getJsViewerAdditionalJsonParams());
			$this->sendJsonResponse($result);
		}
		$this->end();
	}

	protected function processActionShowVersionView()
	{
		$this->version = $this->file->getVersion($this->versionId);
		if(!$this->version)
		{
			$this->errorCollection[] = new Error(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_VERSION'), self::ERROR_COULD_NOT_FIND_VERSION);
			$this->sendJsonErrorResponse();
		}

		$this->checkViewOfOriginal(
			$this->version->getView(),
			(int)$this->version->getFileId(),
			$this->version->getName(),
		);

		$fileName = $this->version->getView()->getName();
		$fileData = $this->version->getView()->getData();

		$cacheTime = Configuration::DEFAULT_CACHE_TIME;

		$this->showFileByArray($fileName, $fileData, $cacheTime);
	}

	protected function processActionShowView()
	{
		if(!$this->file->getView()->getId())
		{
			$this->end();
		}

		$this->checkViewOfOriginal($this->file->getView(), (int)$this->file->getFileId(), $this->file->getName());

		$fileName = $this->file->getView()->getName();
		$fileData = $this->file->getView()->getData();

		$cacheTime = Configuration::DEFAULT_CACHE_TIME;

		$this->showFileByArray($fileName, $fileData, $cacheTime);
	}

	protected function processActionTransformOnOpen()
	{
		$result = $this->file->getView()->transformOnOpen($this->file);
		$this->sendJsonResponse($result);
	}

	protected function processActionShowTransformationInfo($noError = '')
	{
		if(!$this->file->getView()->isShowTransformationInfo())
		{
			$this->sendJsonErrorResponse();
		}
		if($noError == 'y' && $this->file->getView()->isLastTransformationFailed())
		{
			$this->sendJsonErrorResponse();
		}
		$urlManager = Driver::getInstance()->getUrlManager();
		$params = array(
			'TRANSFORM_URL' => $urlManager->getUrlForTransformOnOpen($this->file),
			'REFRESH_URL' => $urlManager->getUrlForShowViewHtml($this->file, array('autostart' => 'N', 'sizeType' => 'adjust')),
		);
		$result = array(
			'html' => $this->file->getView()->renderTransformationInProcessMessage($params)
		);
		$this->sendJsonSuccessResponse($result);
	}

	protected function processActionShowFile(): void
	{
		$fileName = $this->file->getName();
		$fileData = $this->file->getFile();

		if (!$fileData)
		{
			$this->end();
		}

		(new PasswordProtectedPreviewRequest())->answer($this->file);

		$isImage = TypeFile::isImage($this->file);
		$cacheTime = $isImage ? 86400 : Configuration::DEFAULT_CACHE_TIME;

		if (!$this->canShowOriginal($fileData, $fileName))
		{
			(new ConvertedPreviewRequest())->answer($fileData, ['cache_time' => $cacheTime]);
			$this->sendBadRightsResponse();
		}

		$this->showFileByArray($fileName, $fileData, $cacheTime);
	}

	/**
	 * Whom the download is banned is shown the original only of a type the viewer draws by itself.
	 * The converted preview the viewer asks for instead is answered by ConvertedPreviewRequest.
	 */
	private function canShowOriginal(array $fileData, string $fileName): bool
	{
		$securityContext = $this->file->getStorage()->getCurrentUserSecurityContext($this->hasUnifiedLinkAccess());

		return $this->file->canDownload($securityContext)
			|| (new ShowOriginalPolicy())->isShownByViewer($fileData, $fileName)
		;
	}

	/**
	 * A file without a conversion is its own view: the view is the original then.
	 */
	private function checkViewOfOriginal(View\Base $view, int $originalFileId, string $originalName): void
	{
		if ((int)$view->getId() !== $originalFileId)
		{
			return;
		}

		$fileData = $view->getData();
		if (\is_array($fileData) && !$this->canShowOriginal($fileData, $originalName))
		{
			(new ConvertedPreviewRequest())->answer($fileData);
			$this->sendBadRightsResponse();
		}
	}

	protected function processActionShowPreview()
	{
		if(!$this->file->getPreviewId())
		{
			$this->end();
		}

		$fileName = $this->file->getView()->getPreviewName();
		$fileData = $this->file->getView()->getPreviewData();

		$cacheTime = 86400;

		$this->showFileByArray($fileName, $fileData, $cacheTime);
	}

	private function showFileByArray($fileName, $fileData = array(), $cacheTime = 86400, $forceDownload = false): void
	{
		if (empty($fileName) || !\is_array($fileData) || empty($fileData))
		{
			$this->end();
		}

		if (TypeFile::isImage($fileData['ORIGINAL_NAME']) || TypeFile::isImage($fileName))
		{
			$fileData = $this->resizeImage($fileData, $this->file->getId());
		}

		\CFile::viewByUser($fileData, [
			'force_download' => $forceDownload,
			'cache_time' => $cacheTime,
			'attachment_name' => $fileName
		]);
	}

	protected function processActionDownloadVersion()
	{
		$this->version = $this->file->getVersion($this->versionId);
		if(!$this->version)
		{
			$this->errorCollection->addOne(new Error(Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_COULD_NOT_FIND_VERSION'), self::ERROR_COULD_NOT_FIND_VERSION));
			$this->sendJsonErrorResponse();
		}

		$fileData = $this->version->getFile();
		if (empty($fileData))
		{
			$this->sendFileNotFoundResponse();

			return;
		}
		(new PasswordProtectedPreviewRequest())->answer($this->file, $this->version);
		\CFile::viewByUser($fileData, [
			'force_download' => true,
			'cache_time' => Configuration::DEFAULT_CACHE_TIME,
			'attachment_name' => $this->version->getName()
		]);
	}

	protected function processActionCopyToMe()
	{
		$userStorage = Driver::getInstance()->getStorageByUserId($this->getUser()->getId());
		if(!$userStorage)
		{
			$this->errorCollection->addOne(new Error('Could not find storage for current user'));
			$this->sendJsonErrorResponse();
		}
		$folder = $userStorage->getFolderForSavedFiles();
		if(!$folder)
		{
			$this->errorCollection->addOne(new Error('Could not find folder for created files'));
			$this->sendJsonErrorResponse();
		}

		//so, now we don't copy links in the method copyTo. But here we have to copy content.
		//And after we set name to new object as it was on link.
		$newFile = $this->file->getRealObject()->copyTo($folder, $this->getUser()->getId(), true);
		if ($this->file->getRealObject()->getName() != $this->file->getName())
		{
			$newFile->renameInternal($this->file->getName(), true);
		}

		if(!$newFile)
		{
			$this->errorCollection->addOne(new Error('Could not copy file to storage for current user'));
			$this->sendJsonErrorResponse();
		}

		$urlManager = Driver::getInstance()->getUrlManager();
		$viewUrl = $urlManager->encodeUrn(
			$urlManager->getUrlFocusController('showObjectInGrid', array(
				'objectId' => $newFile->getId(),
			))
		);
		$runViewerUrl = $urlManager->encodeUrn(
			$urlManager->getUrlFocusController('showObjectInGrid', array(
				'objectId' => $newFile->getId(),
				'cmd' => 'show',
			))
		);

		$this->sendJsonSuccessResponse(array(
			'newId' => $newFile->getId(),
			'viewUrl' => $viewUrl,
			'runViewUrl' => $runViewerUrl,
		));
	}

	protected function processActionDownloadArchive($signature, array $objectIds)
	{
		if(!ParameterSigner::validateArchiveSignature($signature, $objectIds))
		{
			$this->sendJsonInvalidSignResponse('Invalid signature');
		}

		if(!ZipNginx\Configuration::isEnabled())
		{
			$this->errorCollection[] = new Error('Work with mod_zip is disabled in module settings.');
			$this->sendJsonErrorResponse();
		}

		$zipArchive = new ZipNginx\Archive('archive' . date('y-m-d') . '.zip');
		$files = File::loadBatchById(array_map('intval', $objectIds), ['STORAGE']);
		$securityContextByFile = $this->preloadArchiveFileSecurityContexts(
			$files,
			(int)$this->getUser()->getId(),
		);

		foreach($files as $file)
		{
			if (!$file instanceof File)
			{
				continue;
			}

			$securityContext = $securityContextByFile[spl_object_id($file)] ?? null;

			if(!$securityContext || !$file->canDownload($securityContext))
			{
				continue;
			}

			$zipArchive->addEntry(
				ZipNginx\ArchiveEntry::createFromFileModel($file)
			);
		}

		if($zipArchive->isEmpty())
		{
			$this->errorCollection[] = new Error('Archive is empty');
			$this->sendJsonErrorResponse();
		}

		$zipArchive->send();
		$this->end();
	}

	protected function preloadArchiveFileSecurityContexts(array $files, int $userId): array
	{
		return DownloadAccess::preloadForFilesBySecurityContext($files, $userId);
	}

	protected function processActionDownloadByExternalLink($externalLink)
	{
		if(!ExternalLink::isValidValueForField('HASH', $externalLink, $this->errorCollection))
		{
			$this->sendJsonErrorResponse();
		}

		/** @var ExternalLink $externalLink */
		$externalLink = $this->loadExternalLinkForDownload(
			$externalLink,
		);

		if (!$externalLink || $externalLink->isExpired() || $externalLink->isSpecificVersion() || !$externalLink->getFile())
		{
			$this->errorCollection[] = new Error('Could not find external link');
			$this->sendJsonErrorResponse();
		}

		if ($externalLink->hasPassword())
		{
			$this->errorCollection[] = new Error('Could not use external link with password');
			$this->sendJsonErrorResponse();
		}

		$file = $externalLink->getFile();
		$canDownloadWithReadAccess = $this->downloadAccess->checkExternalLink($file, $externalLink);

		if (!$externalLink->allowEdit() && !$canDownloadWithReadAccess)
		{
			$this->errorCollection[] = new Error(
				Loc::getMessage('DISK_DOWNLOAD_CONTROLLER_ERROR_BAD_RIGHTS'),
				self::ERROR_BAD_RIGHTS,
			);
			$this->sendJsonErrorResponse();
		}

		$this->sendExternalLinkFile($file);
	}

	protected function loadExternalLinkForDownload(string $externalLink): ?ExternalLink
	{
		return ExternalLink::load(
			array(
				'=HASH' => $externalLink,
			),
			array(
				'FILE'
			)
		);
	}

	protected function sendExternalLinkFile(File $file): void
	{
		$fileData = $file->getFile();
		if (empty($fileData))
		{
			$this->sendFileNotFoundResponse();

			return;
		}

		\CFile::viewByUser($fileData, array('force_download' => false, 'attachment_name' => $file->getName()));
	}
}
