<?php

namespace Bitrix\Disk\Controller;

use Bitrix\Disk;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Controller\Response\PreviewResponseBuilder;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Infrastructure\Controller\HtmlViewerRefusalResponse;
use Bitrix\Disk\Internal\Command\BaseObject\CreateByContentCommand;
use Bitrix\Disk\Internal\Service\HtmlEditor\AccessCheckService;
use Bitrix\Disk\Internal\Service\HtmlViewerService;
use Bitrix\Disk\Internal\Service\HtmlEditor\SessionService;
use Bitrix\Disk\Internal\Service\HtmlEditor\SessionState;
use Bitrix\Disk\Internal\Service\HtmlEditor\AiLockService;
use Bitrix\Disk\Internal\Service\HtmlEditor\AvailabilityService;
use Bitrix\Disk\Internal\Service\UnifiedLink\BaseObjectResolver;
use Bitrix\Disk\Internal\Service\HtmlEditor\StoredHtmlReader;
use Bitrix\Disk\Internal\Service\MarkdownRenderService;
use Bitrix\Disk\Internal\Service\Thumbnail\VideoFrameAcceptor;
use Bitrix\Disk\Internal\Service\TiffPreviewService;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Security\ParameterSigner;
use Bitrix\Disk\TypeFile;
use Bitrix\Main;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\Response;
use Bitrix\Main\Localization\Loc;

class File extends BaseObject
{
	use HtmlViewerRefusalResponse;

	public const ERROR_INVALID_FILENAME = 'DISK_FILE_INVALID_FILENAME';

	public function configureActions()
	{
		$configureActions = parent::configureActions();

		$configureActions['showImage'] =
		$configureActions['showPreview'] = [
			'-prefilters' => [
				Main\Engine\ActionFilter\Csrf::class,
				Authentication::class,
			],
			'+prefilters' => [
				new Authentication(true),
				new Engine\ActionFilter\CheckImageSignature(),
				new Main\Engine\ActionFilter\CloseSession(),
			]
		];

		$configureActions['download'] =
		$configureActions['showMarkdown'] = [
			'-prefilters' => [
				Main\Engine\ActionFilter\Csrf::class,
				Authentication::class,
			],
			'+prefilters' => [
				new Authentication(true),
				new Main\Engine\ActionFilter\CloseSession(),
			]
		];
		$configureActions['showHtml'] = $configureActions['showMarkdown'];
		$configureActions['showHtml']['+prefilters'] = array_values(array_filter(
			$configureActions['showHtml']['+prefilters'],
			static fn(object $filter): bool => !$filter instanceof Authentication,
		));
		$configureActions['showHtml']['-prefilters'][] = Engine\ActionFilter\CheckReadPermission::class;
		$configureActions['showHtml']['+prefilters'][] = new Engine\ActionFilter\CheckHtmlViewerReadPermission();
		$configureActions['showHtml']['+prefilters'][] = new Main\Engine\ActionFilter\HttpMethod([
			Main\Engine\ActionFilter\HttpMethod::METHOD_GET,
		]);
		$configureActions['showTiffPreview'] = $configureActions['showMarkdown'];
		$configureActions['showTiffPreview']['+prefilters'][] = new Main\Engine\ActionFilter\HttpMethod([
			Main\Engine\ActionFilter\HttpMethod::METHOD_GET,
		]);
		$configureActions['attachVideoFrame'] = [
			'-prefilters' => [
				Main\Engine\ActionFilter\HttpMethod::class,
			],
			'+prefilters' => [
				new Main\Engine\ActionFilter\HttpMethod([
					Main\Engine\ActionFilter\HttpMethod::METHOD_POST,
				]),
			],
		];
		foreach ([
			'acquireHtmlEditingSession',
			'finishHtmlEditingSession',
			'getHtmlAiLockState',
			'getHtmlEditorAccess',
		] as $actionName)
		{
			$configureActions[$actionName] = [
				'-prefilters' => [Engine\ActionFilter\CheckReadPermission::class],
				'+prefilters' => [new Main\Engine\ActionFilter\HttpMethod([
					Main\Engine\ActionFilter\HttpMethod::METHOD_POST,
				])],
			];
		}
		return $configureActions;
	}

	public function getHtmlEditorAccessAction(string $uniqueCode, ?int $attachedObjectId = null): array
	{
		return (new AccessCheckService())->check($uniqueCode, (int)$this->getCurrentUser()->getId(), $attachedObjectId);
	}

	public function acquireHtmlEditingSessionAction(
		Disk\File $file,
		?int $attachedObjectId = null,
		?string $uniqueCode = null,
	): ?array
	{
		$opening = $this->getHtmlEditingOpening($file, $attachedObjectId, $uniqueCode);
		if ($opening === null)
		{
			return null;
		}
		[$realFile, $securityContext, $attachedObject, $shouldCheckUnifiedLink] = $opening;

		$result = (new SessionService())->acquire(
			$realFile,
			$securityContext,
			$attachedObject,
			$shouldCheckUnifiedLink,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [
			'state' => $result->getData()['state']->toArray(),
			'aiLock' => (new AiLockService())->getSnapshot((int)$realFile->getId()),
		];
	}

	public function getHtmlAiLockStateAction(
		Disk\File $file,
		?int $attachedObjectId = null,
		?string $uniqueCode = null,
		?string $sessionHash = null,
		bool $includeHistorySnapshot = false,
	): ?array
	{
		$opening = $this->getHtmlEditingOpening($file, $attachedObjectId, $uniqueCode);
		if ($opening === null)
		{
			return null;
		}
		[$realFile, $securityContext, , $shouldCheckUnifiedLink] = $opening;
		if (!Configuration::isEnabledHtmlEditor())
		{
			$this->addError(new Main\Error('feature_disabled', 'feature_disabled'));

			return null;
		}
		if (!Disk\Internal\Service\HtmlViewerPolicy::isViewableFile($realFile))
		{
			$this->addError(new Main\Error('unsupported_format', 'unsupported_format'));

			return null;
		}
		$session = null;
		if ($sessionHash !== null)
		{
			$state = (new SessionService())->getOwnedState(
				$realFile,
				$securityContext,
				$sessionHash,
				$attachedObjectId,
				$shouldCheckUnifiedLink,
			);
			if (!$state->isSuccess())
			{
				$this->addErrors($state->getErrors());

				return null;
			}
			$session = $state->getData()['session'];
		}
		try
		{
			$aiLock = (new AiLockService())->getSnapshot((int)$realFile->getId());
		}
		catch (\Throwable $exception)
		{
			Main\Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$this->addError(new Main\Error(AiLockService::ERROR_UNAVAILABLE, AiLockService::ERROR_UNAVAILABLE));

			return null;
		}

		$response = ['aiLock' => $aiLock, 'session' => $session];
		// The step of history is undone by restoring a version, so it is offered only to those who manage versions.
		if (
			$includeHistorySnapshot
			&& $aiLock === null
			&& ($session['status'] ?? null) === SessionState::STATUS_ACTIVE
			&& $realFile->canManageVersions($securityContext)
		)
		{
			$snapshot = (new StoredHtmlReader())->read($realFile)->getData();
			if (isset($snapshot['meta']['diskVersionId']))
			{
				$response['historySnapshot'] = [
					'diskVersionId' => $snapshot['meta']['diskVersionId'],
					'expectedVersion' => substr(sha1($snapshot['content']), 0, 12),
				];
			}
		}

		return $response;
	}

	public function finishHtmlEditingSessionAction(Disk\File $file, string $sessionHash): ?array
	{
		$result = $this->finishHtmlSession($file, $sessionHash);

		return $result?->getData();
	}

	private function finishHtmlSession(Disk\File $file, string $sessionHash): ?Main\Result
	{
		$realFile = $file->getRealObject();
		$securityContext = $realFile instanceof Disk\File
			? $realFile->getStorage()?->getSecurityContext((int)$this->getCurrentUser()->getId())
			: null
		;
		if (!$realFile instanceof Disk\File || $securityContext === null)
		{
			$this->addError(new Main\Error('access_denied', 'access_denied'));

			return null;
		}

		$result = (new SessionService())->finishOwned($realFile, $securityContext, $sessionHash);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result;
	}

	public function getPrimaryAutoWiredParameter()
	{
		return new ExactParameter(Disk\File::class, 'file', function($className, $id){
			return Disk\File::loadById($id);
		});
	}

	public function getAction(Disk\File $file)
	{
		return $this->get($file);
	}

	/**
	 * @param Disk\File $file
	 * @return array
	 * @deprecated
	 * @throws ArgumentTypeException
	 */
	public function getMetaDataForCreatedFileInUfAction(Disk\File $file)
	{
		if ($file->getCreatedBy() != $this->getCurrentUser()->getId())
		{
			return [];
		}

		$folder = $file->getParent();
		if (!$folder || $folder->getCode() !== Disk\SpecificFolder::CODE_FOR_CREATED_FILES)
		{
			return [];
		}

		$storage = $file->getStorage();

		return [
			'id' => $file->getId(),
			'object' => [
				'id' => $file->getId(),
				'name' => $file->getName(),
				'sizeInt' => $file->getSize(),
				'size' => \CFile::formatSize($file->getSize()),
				'extension' => $file->getExtension(),
				'nameWithoutExtension' => getFileNameWithoutExtension($file->getName()),
			],
			'folderName' => $storage->getProxyType()->getTitleForCurrentUser() . ' / ' . $folder->getName(),
		];
	}

	protected function get(Disk\BaseObject $file)
	{
		if (!($file instanceof Disk\File))
		{
			throw new ArgumentTypeException('file', Disk\File::class);
		}

		$data = parent::get($file);
		$data['file'] = $data['object'];
		unset($data['object']);

		$downloadUri = $this->getActionUri('download', ['fileId' => $file->getId(),]);
		$showObjectInGridUri = $this->getUriToShowObjectInGrid($file);

		$data['file'] = array_merge($data['file'], [
			'extra' => [
				'downloadUri' => $downloadUri,
				'showInGridUri' => $showObjectInGridUri,
			],
		]);

		if ($file->getPreviewId())
		{
			$data['file']['extra']['previewUri'] = $this->getActionUri('showPreview', ['fileId' => $file->getId(),]);
		}

		if (TypeFile::isImage($file))
		{
			$data['file']['extra']['imagePreviewUri'] = $this->getActionUri('showImage', [
				'fileId' => $file->getId(),
				'signature' => ParameterSigner::getImageSignature($file->getId(), 400, 400),
				'width' => 400,
				'height' => 400,
			]);
		}

		return $data;
	}

	protected function getUriToShowObjectInGrid(Disk\File $file)
	{
		$urlManager = Driver::getInstance()->getUrlManager();
		$urlShowObjectInGrid = $urlManager->getUrlFocusController('showObjectInGrid', array(
			'objectId' => $file->getId(),
		));

		return new Main\Web\Uri($urlShowObjectInGrid);
	}

	public function renameAction(Disk\File $file, $newName, $autoCorrect = false)
	{
		$newName = $this->normalizeFilename($newName);
		if ($newName === null)
		{
			$this->addInvalidFilenameError('newName');

			return null;
		}

		return $this->rename($file, $newName, $autoCorrect);
	}

	public function createByContentAction(Disk\Folder $folder, $filename, Disk\Bitrix24Disk\TmpFile $content, $generateUniqueName = false)
	{
		$filename = $this->normalizeFilename($filename);
		if ($filename === null || trim($filename) === '')
		{
			$this->addInvalidFilenameError('filename');

			return null;
		}

		$contentType = $this->request->getHeader('X-Upload-Content-Type')?: $content->getContentType();
		$previewFileData = $this->request->getFile('previewFile');

		$result = (new CreateByContentCommand(
			folder: $folder,
			filename: $filename,
			content: $content,
			createdBy: (int)$this->getCurrentUser()->getId(),
			contentType: $contentType,
			generateUniqueName: (bool)$generateUniqueName,
			previewFileData: is_array($previewFileData) ? $previewFileData : null,
		))->run();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$file = $result->getData()['file'];

		return $this->getAction($file);
	}

	/**
	 * Untyped name parameters may come as arrays from requests like filename[]=…, and as numbers from JSON bodies:
	 * numbers stay valid names as they were coerced to strings before.
	 */
	private function normalizeFilename(mixed $value): ?string
	{
		if (is_string($value))
		{
			return $value;
		}

		if (is_int($value) || is_float($value))
		{
			return (string)$value;
		}

		return null;
	}

	private function addInvalidFilenameError(string $parameterName): void
	{
		$this->addError(new Error("Invalid value of parameter {{$parameterName}}", self::ERROR_INVALID_FILENAME));
	}

	public function attachPreviewAction(Disk\File $file): array
	{
		$currentUserId = $this->getCurrentUser()->getId();
		$securityContext = $file->getStorage()->getSecurityContext($currentUserId);
		if (!$file->canUpdate($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return [];
		}

		$previewFileData = $this->request->getFile('previewFile');
		if (!is_array($previewFileData))
		{
			$this->addError(new Error('Could not find preview file in request'));

			return [];
		}

		$result = $file->attachImagePreview($previewFileData);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

		}

		return [];
	}

	/**
	 * The first frame of a video the browser of its uploader has taken. A refused frame is not an error:
	 * the file keeps its icon until the background thumbnail comes.
	 */
	/**
	 * @param int $size size of the uploaded video the frame is taken from: the frame of a replaced content is refused
	 */
	public function attachVideoFrameAction(Disk\File $file, int $size = 0): array
	{
		$frame = $this->request->getFile('frame');
		$result = ServiceLocator::getInstance()->get(VideoFrameAcceptor::class)->accept(
			$file,
			(int)$this->getCurrentUser()?->getId(),
			is_array($frame) ? $frame : [],
			$size,
		);

		return [
			'accepted' => $result->isSuccess(),
		];
	}

	public function showImageAction(Disk\File $file, $width = 0, $height = 0, $exact = null)
	{
		$fileName = $file->getName();
		$fileData = $file->getFile();

		if (empty($fileName) || empty($fileData) || !is_array($fileData))
		{
			return null;
		}

		$isImage = TypeFile::isImage($file);
		if (!$isImage)
		{
			return $this->downloadAction($file);
		}

		$response = Response\ResizedImage::createByImageData(
			$fileData,
			$width,
			$height
		);

		$response
			->setResizeType($exact === 'Y' ? BX_RESIZE_IMAGE_EXACT : BX_RESIZE_IMAGE_PROPORTIONAL)
			->setName($fileName)
			->setCacheTime(86400)
		;

		return $response;
	}

	public function showPreviewAction(Disk\File $file, $width = 0, $height = 0, $exact = null)
	{
		return (new PreviewResponseBuilder())->createByFile($file, $width, $height, $exact);
	}

	public function downloadAction(Disk\File $file)
	{
		$securityContext = $file->getStorage()?->getSecurityContext(
			user: $this->getCurrentUser()->getId(),
			shouldCheckUnifiedLink: $this->shouldCheckUnifiedLink($file),
		);

		if (!$securityContext || !$file->canDownload($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return null;
		}

		return $this->buildDownloadResponse($file);
	}

	private function buildDownloadResponse(Disk\File $file)
	{
		$response = Response\BFile::createByFileId($file->getFileId(), $file->getName());
		$response->setCacheTime(Disk\Configuration::DEFAULT_CACHE_TIME);

		return $response;
	}

	private function shouldCheckUnifiedLink(Disk\File $file): bool
	{
		$serviceLocator = Main\DI\ServiceLocator::getInstance();
		$unifiedLinkUrl = $serviceLocator->get(Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl::class);
		$uls = $unifiedLinkUrl->getUlsFromRequest($this->request);

		if (!is_string($uls))
		{
			return false;
		}

		$unifiedLinkAccessService = $serviceLocator->get(Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService::class);

		return $unifiedLinkAccessService->validateUlsForObjectId(
			objectId: $file->getId(),
			uls: $uls,
		);
	}

	/** @return array{Disk\File, Disk\Security\SecurityContext, ?Disk\AttachedObject, bool}|null */
	private function getHtmlEditingOpening(Disk\File $file, ?int $attachedObjectId, ?string $uniqueCode): ?array
	{
		$realFile = $file->getRealObject();
		if (!$realFile instanceof Disk\File)
		{
			$this->addError(new Main\Error('access_denied', 'access_denied'));

			return null;
		}

		$attachedObject = $attachedObjectId === null
			? null
			: BaseObjectResolver::resolveAttachedObject($realFile, Disk\AttachedObject::loadById($attachedObjectId, ['OBJECT']))
		;
		if ($attachedObjectId !== null && $attachedObject === null)
		{
			$this->addError(new Main\Error('access_denied', 'access_denied'));

			return null;
		}
		if ($attachedObject?->isSpecificVersion())
		{
			$code = 'historical_version_not_editable';
			$this->addError(new Main\Error($code, $code));

			return null;
		}

		$linkedFile = $uniqueCode !== null && $uniqueCode !== '' ? Disk\File::loadByUniqueCode($uniqueCode) : null;
		$shouldCheckUnifiedLink = $linkedFile !== null && (int)$linkedFile->getId() === (int)$realFile->getId();
		$securityContext = $realFile->getStorage()?->getSecurityContext(
			(int)$this->getCurrentUser()->getId(),
			$shouldCheckUnifiedLink,
		);
		if ($securityContext === null || !(new AvailabilityService())->canEdit($realFile, $securityContext, $attachedObject))
		{
			$this->addError(new Main\Error('access_denied', 'access_denied'));

			return null;
		}

		return [$realFile, $securityContext, $attachedObject, $shouldCheckUnifiedLink];
	}

	public function showMarkdownAction(Disk\File $file): ?array
	{
		if (!Configuration::isEnabledMarkdownViewer())
		{
			$this->addError(new Error('Markdown viewer is disabled by configuration.', MarkdownRenderService::ERROR_VIEWER_DISABLED));

			return null;
		}

		$result = (new MarkdownRenderService())->renderByFile($file);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	public function showHtmlAction(Disk\File $file): Main\HttpResponse
	{
		return ServiceLocator::getInstance()->get(HtmlViewerService::class)->showByFile($file);
	}

	public function showTiffPreviewAction(
		Disk\File $file,
		?string $previewToken = null,
	): array|Response\BFile|null
	{
		$unifiedLinkSignature = $this->getRequest()->getQuery('_uls');
		$result = (new TiffPreviewService())->getByFile(
			$file,
			$previewToken,
			is_string($unifiedLinkSignature) ? $unifiedLinkSignature : null,
		);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$data = $result->getData();

		return $data['response'] ?? $data;
	}

	public function copyToAction(Disk\File $file, Disk\Folder $toFolder)
	{
		return $this->copyTo($file, $toFolder);
	}

	public function moveToAction(Disk\File $file, Disk\Folder $toFolder)
	{
		return $this->move($file, $toFolder);
	}

	public function markDeletedAction(Disk\File $file)
	{
		$this->markDeleted($file);
	}

	public function deleteAction(Disk\File $file)
	{
		$this->deleteFile($file);
	}

	public function restoreAction(Disk\File $file)
	{
		return $this->restore($file);
	}

	public function restoreFromVersionAction(
		Disk\File $file,
		Disk\Version $version,
		?string $expectedBaseVersion = null,
	): ?array
	{
		$securityContext = $file->getStorage()->getCurrentUserSecurityContext();
		if (!$file->canManageVersions($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return null;
		}

		if (!$file->restoreFromVersion($version, $this->getCurrentUser()->getId(), $expectedBaseVersion))
		{
			$this->addErrors($file->getErrors());

			return null;
		}

		return $this->getAction($file);
	}

	public function generateExternalLinkAction(Disk\File $file)
	{
		return $this->generateExternalLink($file);
	}

	public function disableExternalLinkAction(Disk\File $file)
	{
		return $this->disableExternalLink($file);
	}

	public function getExternalLinkAction(Disk\File $file)
	{
		return $this->getExternalLink($file);
	}

	public function getAllowedOperationsRightsAction(Disk\File $file)
	{
		return $this->getAllowedOperationsRights($file);
	}

	public function addSharingAction(Disk\File $file, $entity, $taskName)
	{
		if (!Disk\Integration\Bitrix24Manager::isFeatureEnabled('disk_file_sharing'))
		{
			$this->addError(new Error('Not allowed'));

			return null;
		}

		$currentUserId = $this->getCurrentUser()->getId();
		$securityContext = $file->getStorage()->getSecurityContext($currentUserId);
		if (!$file->canShare($securityContext))
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$rightsManager = Driver::getInstance()->getRightsManager();
		if (!$rightsManager->isValidSharingTaskName($taskName))
		{
			$this->addError(new Error('Invalid task name'));

			return null;
		}

		// the same ceiling the access window offers: whoever may change rights may grant any level
		if (
			!$file->canChangeRights($securityContext)
			&& $rightsManager->pseudoCompareTaskName(
				$taskName,
				$rightsManager->getPseudoMaxTaskByObjectForUser($file, $currentUserId),
			) > 0
		)
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return null;
		}

		if (!Disk\Sharing::hasRightToKnowAboutEntity($currentUserId, $entity))
		{
			$this->addError(new Error("Could not share to entity {$entity}."));

			return null;
		}

		$sharing = Disk\Sharing::add(
			[
				'FROM_ENTITY' => Disk\Sharing::CODE_USER . $currentUserId,
				'REAL_OBJECT' => $file,
				'CREATED_BY' => $currentUserId,
				'CAN_FORWARD' => false,
				'TO_ENTITY' => $entity,
				'TASK_NAME' => $taskName,
			],
			$this->errorCollection
		);

		if(!$sharing)
		{
			return null;
		}

		return [
			'sharing' => [
				'id' => $sharing->getId(),
			],
		];
	}

	public function showSharingEntitiesAction(Disk\File $file)
	{
		$currentUserId = $this->getCurrentUser()->getId();
		$securityContext = $file->getStorage()->getSecurityContext($currentUserId);
		$rightsManager = Driver::getInstance()->getRightsManager();

		$entityList = [];
		//user has only read right. And he can't see on another sharing
		if(!$file->canShare($securityContext) && !$file->canChangeRights($securityContext))
		{
			/** @var Disk\User $user */
			$user = Disk\User::getById($currentUserId);

			$pseudoMaxTaskByObjectForUser = $rightsManager->getPseudoMaxTaskByObjectForUser($file, $currentUserId);
			$entityList = [
				[
					'entity' => [
						'id' => Disk\Sharing::CODE_USER . $currentUserId,
						'name' => $user->getFormattedName(),
						'avatar' => $user->getAvatarSrc(),
						'type' => 'users',
					],
					'sharing' => [
						'right' => $pseudoMaxTaskByObjectForUser,
						'name' => $rightsManager->getTaskTitleByName($pseudoMaxTaskByObjectForUser),
					],
				]
			];
		}
		else
		{
			foreach ($file->getMembersOfSharing() as $entity)
			{
				$entityList[] = [
					'entity' => [
						'id' => $entity['entityId'],
						'name' => $entity['name'],
						'avatar' => $entity['avatar'],
						'type' => $entity['type'],
					],
					'sharing' => [
						'id' => $entity['sharingId'],
						'taskName' => $entity['right'],
						'name' => $rightsManager->getTaskTitleByName($entity['right']),
						'canDelete' => true,
						'canChange' => true,
					],
				];
			}
		}

		return $entityList;
	}

	public function copyToMeAction(Disk\File $file)
	{
		$currentUserId = $this->getCurrentUser()->getId();
		if (!$this->canCopyToMe($file, $currentUserId))
		{
			$this->addError(new Error(Loc::getMessage('DISK_ERROR_MESSAGE_DENIED')));

			return null;
		}

		$userStorage = Driver::getInstance()->getStorageByUserId($currentUserId);
		if (!$userStorage)
		{
			$this->addError(new Error('Could not find storage for current user'));

			return null;
		}
		$folder = $userStorage->getFolderForSavedFiles();
		if (!$folder)
		{
			$this->addError(new Error('Could not find folder for created files'));

			return null;
		}

		//so, now we don't copy links in the method copyTo. But here we have to copy content.
		//And after we set name to new object as it was on link.
		$newFile = $file->getRealObject()->copyTo($folder, $currentUserId, true);
		if ($file->getRealObject()->getName() != $file->getName())
		{
			$newFile->renameInternal($file->getName(), true);
		}

		if (!$newFile)
		{
			$this->addError(new Error('Could not copy file to storage for current user'));

			return null;
		}

		return $this->get($newFile);
	}

	private function canCopyToMe(Disk\File $file, int $userId): bool
	{
		$securityContext = $file->getStorage()?->getSecurityContext($userId);

		return $securityContext instanceof Disk\Security\SecurityContext
			&& $file->canDownload($securityContext);
	}

	public function showPropertiesAction(Disk\File $file)
	{
		$params = [
			'STORAGE' => $file->getStorage(),
			'FILE' => $file,
			'FILE_ID' => $file->getId(),
		];

		return new Response\Component('bitrix:disk.file.view', 'properties', $params);
	}

	public function runPreviewGenerationAction(Disk\File $file)
	{
		if (Disk\Integration\TransformerManager::transformToView($file))
		{
			return [
				'previewGeneration' => [
					'status' => Disk\View\Base::TRANSFORM_STATUS_SUCCESS,
					'data' => [
						'pullTag' => Disk\Integration\TransformerManager::subscribe(
							$file->getId(),
							$this->getCurrentUser()->getId(),
						),
					],
				],
			];
		}

		return [
			'previewGeneration' => [
				'status' => Disk\View\Base::TRANSFORM_STATUS_NOT_ALLOWED,
			],
		];
	}

	public function unlockAction(Disk\File $file)
	{
		if (!Configuration::isEnabledObjectLock())
		{
			$this->addError(new Error('Could not unlock. Feature is disabled in modules settings.'));

			return null;
		}

		$securityContext = $file->getStorage()->getCurrentUserSecurityContext();
		if (!$file->canUnlock($securityContext))
		{
			$this->addError(new Error('Could not unlock due to lack of rights.'));

			return null;
		}

		if (!$file->unlock($this->getCurrentUser()->getId()))
		{
			$this->addErrors($file->getErrors());

			return null;
		}

		return [
			'unlock' => null,
		];
	}
}
