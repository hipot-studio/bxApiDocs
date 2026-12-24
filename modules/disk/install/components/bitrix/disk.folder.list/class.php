<?php

use Bitrix\Bizproc\Public\Dto\ManualStartContext;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\ManualStartPolicyService;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Disk\Analytics\Availability;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Integration\Collab\CollabService;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Enum\WriteOperationContext;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Integration\AiAssistant\FileChatAvailability;
use Bitrix\Disk\Internal\Service\Audit\AuditBulkOperation;
use Bitrix\Disk\Internal\Service\Audit\AuditTrashcanEventProducer;
use Bitrix\Disk\Internal\Service\Folder\FolderListRowPreloader;
use Bitrix\Disk\Internal\Service\Folder\StoredFileRecordLoader;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailKindResolver;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailQueueService;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailSettings;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Public\Features\Favorites;
use Bitrix\Disk\Public\Features\PasswordProtectedBadgeFlag;
use Bitrix\Disk\Public\Features\SearchResultsStreaming;
use Bitrix\Disk\Public\Provider\FavoriteProvider;
use Bitrix\Disk\Public\Provider\Thumbnail\ThumbnailProvider;
use Bitrix\Disk\Public\Provider\Thumbnail\ThumbnailSource;
use Bitrix\Disk\Public\Service\DockedUpload\UploadOwner;
use Bitrix\Disk\Public\Service\Favorite\FavoriteOnboardingService;
use Bitrix\Disk\Realtime\Tags\FolderThumbnailTag;
use Bitrix\Disk\QuickAccess\FileDataParameterService;
use Bitrix\Disk\Search\Reindex\BaseObjectIndex;
use Bitrix\Disk\Search\Reindex\ExtendedIndex;
use Bitrix\Disk\Search\Reindex\HeadIndex;
use Bitrix\Disk\Search\SearchFilterBuilder;
use Bitrix\Disk\Security\ParameterSigner;
use Bitrix\Disk\Storage;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Ui\Avatar;
use Bitrix\Disk\Ui\FileAttributes;
use Bitrix\Disk\Ui\Text;
use Bitrix\Disk\UserConfiguration;
use Bitrix\Disk\ZipNginx;
use Bitrix\Disk\Document\LocalDocumentController;
use Bitrix\Disk\Driver;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\Integration\BizProcManager;
use Bitrix\Disk\Internal\Service\Quota\QuotaOnboarding;
use Bitrix\Disk\Internals\ExternalLinkTable;
use Bitrix\Disk\Internals\Grid\FolderListOptions;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\Public\Enum\RestrictionPolicy;
use Bitrix\Disk\Public\Enum\RestrictionsAvailabilityState;
use Bitrix\Disk\Internals\DiskComponent;
use Bitrix\Disk\File;
use Bitrix\Disk\FileLink;
use Bitrix\Disk\Folder;
use Bitrix\Disk\FolderLink;
use Bitrix\Disk\Internals\SharingTable;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Sharing;
use Bitrix\Disk\SpecificFolder;
use Bitrix\Disk\Ui;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\ArgumentTypeException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DI\Exception\CircularDependencyException;
use Bitrix\Main\DI\Exception\ServiceNotFoundException;
use Bitrix\Main\Engine\Contract\Controllerable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\LoaderException;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Result;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Grid;
use Bitrix\Main\Loader;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Search\Content;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\UI\UiTour;
use Bitrix\Main\UI\Viewer\ItemAttributes;
use Bitrix\Main\Web\Cookie;
use Bitrix\Main\Web\Uri;
use Bitrix\Socialnetwork;
use Bitrix\Main\DI\ServiceLocator;
use Psr\Container\NotFoundExceptionInterface;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)
{
	die;
}

Loc::loadMessages(__FILE__);

class CDiskFolderListComponent extends DiskComponent implements Controllerable
{
	private const FILTER_WITH_EXTERNAL_LINK = 1;
	private const FILTER_SHARED_FROM_ME     = 2;
	public const FILTER_SHARED_TO_ME       = 3;

	private const COLLABER_TOUR_ON_ADD_BUTTON_ID =  'tour-guide-on-add-button-for-collaber';
	private const READONLY_COLLAB_FOLDER_STATE_COOKIE_NAME = 'DISK_IS_READONLY_COLLAB_FOLDER';
	/** Tells the ajax redraw of the grid, which keeps the data of the page it was drawn with, of a failed list. */
	private const FAVORITES_LOAD_ERROR_HEADER = 'X-Disk-Favorites-Load-Error';
	// mirrored by the id limit of reloadTileSharingItems in templates/.default/script.js
	private const TILE_ITEM_IDS_LIMIT = 10;
	private const ERROR_TRASHCAN_ACCESS_DENIED = 'DISK_FOLDER_LIST_TRASHCAN_ACCESS_DENIED';

	protected $componentId = 'folder_list';

	protected $trashMode = false;
	/** @var Folder */
	protected $folder;
	/** @var  array */
	protected $breadcrumbs;
	/** @var  Bitrix\Disk\Internals\Grid\FolderListOptions */
	protected $gridOptions;
	/** @var string */
	private $information = '';
	/** @var  array */
	private $imageSize = ['width' => 64, 'height' => 64, 'exact' => 'Y'];
	private $templateBizProc;
	private ?bool $hasManualStartRightOnStorage = null;
	/** @var CollabService */
	private $collabService;
	private bool $isUserCollaber = false;
	private bool $isViewByUnifiedLink = false;
	private ?Cookie $readOnlyCollabFolderStateCookie = null;
	private UnifiedLinkAccessService $unifiedLinkAccessService;
	private UnifiedLinkUrl $unifiedLinkUrl;
	private UploadOwner $uploadOwner;
	private ?array $analytics = null;
	private FileDataParameterService $fileDataParameterService;
	private ?Ui\FolderListFileTypePageCollector $fileTypePageCollector = null;
	/** @var array<int, array{kind: ThumbnailKind|null, hasPreview: bool}> files of the page by object id */
	private array $pageThumbnails = [];
	/** Value of the filter field «Избранные» applied to the list, null when the field is not applied. */
	private ?string $favoriteFilterValue = null;
	private bool $isFavoriteLoadError = false;
	/** Ids of the tile items the internal hit of the tile is asked for, null when the whole page is asked for. */
	private ?array $requestedTileItemIds = null;

	public function __construct($component = null)
	{
		parent::__construct($component);

		$serviceLocator = ServiceLocator::getInstance();

		$this->fileDataParameterService = $serviceLocator->get('disk.fileDataParameterService');
		$this->unifiedLinkAccessService = $serviceLocator->get(UnifiedLinkAccessService::class);
		$this->unifiedLinkUrl = $serviceLocator->get(UnifiedLinkUrl::class);
		$this->uploadOwner = $serviceLocator->get(UploadOwner::class);
	}

	protected function processBeforeAction($actionName)
	{
		Loader::includeModule('ui');
		parent::processBeforeAction($actionName);

		$this->findFolder();
		$this->buildGridOptions();

		if ($this->request->getQuery('viewMode'))
		{
			$this->gridOptions->storeViewMode($this->request->getQuery('viewMode'));
		}
		if ($this->request->getQuery('viewSize'))
		{
			$this->gridOptions->storeViewSize($this->request->getQuery('viewSize'));
		}
		if ($this->request->getQuery('sortMode') || $this->request->getPost('sortMode'))
		{
			$this->gridOptions->storeSortMode($this->request->getQuery('sortMode') ?: $this->request->getPost('sortMode'));
		}

		$this->collabService = new CollabService();
		$this->isUserCollaber = $this->isCollaber();
		$this->isViewByUnifiedLink = $this->isViewByUnifiedLink();

		return true;
	}

	private function findFolder()
	{
		if (Bitrix\Main\Grid\Context::isInternalRequest() && $this->request->getPost('folderId'))
		{
			$this->arParams['FOLDER_ID'] = (int)$this->request->getPost('folderId');
		}

		$this->folder = Folder::loadById($this->arParams['FOLDER_ID']);

		if (!$this->folder)
		{
			throw new SystemException("Invalid file.");
		}

		return $this;
	}

	private function buildGridOptions()
	{
		$viewStorage = null;
		if (
			Bitrix\Main\Grid\Context::isInternalRequest()
			&& ($this->request->getPost('viewGridStorageId') || $this->request->get('grid_id'))
		)
		{
			$viewStorageId = (int)$this->request->getPost('viewGridStorageId');
			if (!$viewStorageId && $this->request->get('grid_id'))
			{
				$viewStorageId = (int)FolderListOptions::extractStorageId($this->request->get('grid_id'));
			}

			$viewStorage = \Bitrix\Disk\Storage::loadById($viewStorageId);
		}

		if (!$viewStorage)
		{
			$viewStorage = $this->storage;
		}

		if ($this->isTrashMode())
		{
			$this->gridOptions = new Bitrix\Disk\Internals\Grid\TrashCanOptions($viewStorage);
		}
		else
		{
			$this->gridOptions = new Bitrix\Disk\Internals\Grid\FolderListOptions($viewStorage);
		}
	}

	protected function prepareParams()
	{
		parent::prepareParams();

		if (isset($this->arParams['FOLDER']))
		{
			if (!$this->arParams['FOLDER'] instanceof Folder)
			{
				throw new ArgumentException('FOLDER not instance of \\Bitrix\\Disk\\Folder');
			}
			$this->arParams['FOLDER_ID'] = $this->arParams['FOLDER']->getId();
		}
		if (!isset($this->arParams['FOLDER_ID']))
		{
			throw new ArgumentException('FOLDER_ID required');
		}
		$this->arParams['FOLDER_ID'] = (int)$this->arParams['FOLDER_ID'];
		if ($this->arParams['FOLDER_ID'] <= 0)
		{
			throw new ArgumentException('FOLDER_ID < 0');
		}

		if (empty($this->arParams['PATH_TO_GROUP']))
		{
			$this->arParams['PATH_TO_GROUP'] = '/';
		}

		if (!is_array($this->arParams['RELATIVE_ITEMS'] ?? null))
		{
			$this->arParams['RELATIVE_ITEMS'] = [];
		}

		if (!empty($this->arParams['TRASH_MODE']))
		{
			$this->trashMode = true;
		}

		$this->arParams['DOCKED_UPLOADER_SUPPORTED'] = ($this->arParams['DOCKED_UPLOADER_SUPPORTED'] ?? 'N') === 'Y' ? 'Y' : 'N';

		$this->analytics = $this->arParams['ANALYTICS'] ?? ['c_element' => 'disk_page'];

		return $this;
	}

	private function existActionButton($buttonName)
	{
		return $this->getActionButtonValue($buttonName) !== null;
	}

	private function getActionButtonValue($buttonName)
	{
		if (!$this->request->isPost())
		{
			return null;
		}

		$controls = $this->request->getPost('controls');
		if (empty($controls[$buttonName]))
		{
			return null;
		}

		return $controls[$buttonName];
	}

	private function shouldBeBlockAddButtons(Storage $storage): bool
	{
		$proxyType = $storage->getProxyType();
		if (!$proxyType instanceof ProxyType\Common)
		{
			return false;
		}

		return !Bitrix24Manager::isFeatureEnabled('disk_common_storage');
	}

	private function setPageTitle(): void
	{
		$proxyType = $this->storage->getProxyType();
		$this->application->setTitle(htmlspecialcharsbx($proxyType->getTitleForCurrentUser()));

		if ($proxyType instanceof ProxyType\Group)
		{
			$this->application->SetPageProperty('title', Socialnetwork\ComponentHelper::getWorkgroupPageTitle([
				'WORKGROUP_ID' => (int)$this->storage->getEntityId(),
				'TITLE' => $proxyType->getTitle(),
			]));
		}
	}

	/**
	 * @throws ArgumentNullException
	 * @throws ArgumentOutOfRangeException
	 * @throws ArgumentTypeException
	 * @throws LoaderException
	 * @throws ObjectException
	 * @throws ArgumentException
	 * @throws CircularDependencyException
	 * @throws ServiceNotFoundException
	 * @throws NotImplementedException
	 * @throws ObjectNotFoundException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws NotFoundExceptionInterface
	 */
	protected function processActionDefault(): void
	{
		$errorsInGridActions = $this->processGridActions();
		if (
			Grid\Context::isInternalRequest()
			&& $this->gridOptions->getViewMode() === FolderListOptions::VIEW_MODE_TILE
		)
		{
			$this->processTileInternalHit($errorsInGridActions);

			return;
		}

		$this->setPageTitle();

		$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);
		$proxyType = $this->storage->getProxyType();

		$connectedGroupObject = $this->getConnectedGroupObject();
		$filterOptions = new Options($this->gridOptions->getGridId());
		$folderListFilter = new Ui\FolderListFilter(
			$this->storage->getId(),
			$this->isTrashMode(),
			$this->isViewByUnifiedLink,
		);
		$filterConfig = $folderListFilter->getConfig();
		if (!$this->isTrashMode())
		{
			// main.ui.filter draws the menu from the saved presets of the user, {@see Ui\FilterPresetSynchronizer}
			(new Ui\FilterPresetSynchronizer())->addMissingPresets(
				$filterConfig['FILTER_ID'],
				$filterConfig['FILTER_PRESETS'],
			);
		}

		$isCollab = $this->collabService->isCollabStorage($this->storage);
		$isFavoriteStarAllowed =
			$isCollab
			&& ($this->arParams['ALLOW_FAVORITE_STAR'] ?? false) === true
		;
		$avatar = null;
		if ($isCollab)
		{
			$avatar = $proxyType->getEntityImageSrc(58, 58);
			if ($avatar === Avatar::getDefaultGroup())
			{
				$avatar = null;
			}
		}
		$canAddInCurrentFolder = $this->folder->canAdd($securityContext);

		$this->setUiFlagForReadonlyCollabFolderState($canAddInCurrentFolder);

		$restrictionsAvailabilityStates = $this->readRestrictionsAvailabilityStates();
		$restrictionsMenuEntry = $this->buildRestrictionsMenuEntry($restrictionsAvailabilityStates);
		if ($this->isViewByUnifiedLink)
		{
			$currentFolderUls = $this->getUlsForNavigation($this->folder->getId());
		}
		else
		{
			$currentFolderUls = null;
		}

		$this->arResult = [
			'GRID_INFORMATION' => $this->information,
			'ERRORS_IN_GRID_ACTIONS' => $errorsInGridActions->toArray(),
			'FILTER' => $filterConfig,
			'IS_RUNNING_FILTER' => !empty($filterOptions->getSearchString()),
			'GRID' => $this->getGridData(),
			'IS_BITRIX24' => ModuleManager::isModuleInstalled('bitrix24'),
			'IS_TRASH_MODE' => $this->isTrashMode(),
			'IS_FAVORITE_STAR_ALLOWED' => $isFavoriteStarAllowed,
			'FAVORITES' => $this->buildFavoritesResult(),
			'FOLDER' => [
				'ID' => $this->folder->getId(),
				'MODEL' => $this->folder,
				'NAME' => $this->folder->getName(),
				'IS_DELETED' => $this->folder->isDeleted(),
				'CAN_ADD' => $canAddInCurrentFolder,
				'ULS' => $currentFolderUls,
				'UNIQUE_CODE' => $this->folder->getUniqueCode(),
				'IS_FOLDER_LINK' => $this->folder->isLink(),
				'CREATE_TIME' => $this->folder->getCreateTime(),
				'UPDATE_TIME' => $this->folder->getUpdateTime(),
			],
			'STORAGE' => [
				'ID' => $this->storage->getId(),
				'IS_COLLAB' => $isCollab,
				'AVATAR' => $avatar,
				'NAME' => $proxyType->getEntityTitle(),
				'BLOCK_ADD_BUTTONS' => $this->shouldBeBlockAddButtons($this->storage),
				'LINK' => $proxyType->getBaseUrlFolderList(),
				'TRASH_LINK' => $proxyType->getBaseUrlTashcanList(),
				'FILE_LINK_PREFIX' => $proxyType->getBaseUrlFileDetail(),
				'TRASH_FILE_LINK_PREFIX' => $proxyType->getBaseUrlTrashcanFileDetail(),
				'ROOT_OBJECT_ID' => $this->storage->getRootObjectId(),
				'CAN_ADD' => $this->storage->canAdd($securityContext),
				'CAN_EMPTY_TRASH' => (bool)$this->storage->getRootObject()?->canDelete($securityContext),
				'CAN_CHANGE_RIGHTS_ON_STORAGE' => $this->storage->canChangeRights($securityContext),
				'CAN_CHANGE_SETTINGS_ON_STORAGE' => $this->storage->canChangeSettings($securityContext),
				'CAN_CHANGE_SETTINGS_ON_BIZPROC' => $this->storage->canCreateWorkflow($securityContext),
				'CAN_CHANGE_SETTINGS_ON_BIZPROC_EXCEPT_USER' => !$proxyType instanceof ProxyType\User,
				'SHOW_BIZPROC' => $this->isItTimeToShowBizProc(),
				'FOR_SOCNET_GROUP' => $proxyType instanceof ProxyType\Group,
				'CONNECTED_SOCNET_GROUP_OBJECT_ID' => $connectedGroupObject['LINK_OBJECT_ID'] ?? null,
				'NETWORK_DRIVE_LINK' => Driver::getInstance()->getUrlManager()->getHostUrl() . $proxyType->getBaseUrlFolderList(),
			],
			'RELATIVE_PATH' => $this->arParams['RELATIVE_PATH'],
			'RELATIVE_PATH_ENCODED' => $this->getUrlManager()->encodeUrn($this->arParams['RELATIVE_PATH']),
			'BREADCRUMBS' => $this->getBreadcrumbs(),
			'BREADCRUMBS_ROOT' => $this->getRootBreadcrumb(),
			'DESTINATION_ROOT_OBJECT' => $this->getDestinationRootObject(),
			'URL_TO_DETACH_OBJECT' => '?action=detachConnectedObject',
			'ENABLED_MOD_ZIP' => ZipNginx\Configuration::isEnabled(),
			'ENABLED_EXTERNAL_LINK' => Configuration::isEnabledExternalLink(),
			'ENABLED_OBJECT_LOCK' => Configuration::isEnabledObjectLock(),
			'ENABLED_DOCKED_UPLOADER' => $this->isDockedUploaderOwner(),
			'DOCKED_UPLOADER_AVAILABLE' => !$this->isTrashMode()
				&& $this->arParams['DOCKED_UPLOADER_SUPPORTED'] === 'Y'
				&& Configuration::isEnabledDockedUploader(),
			'DESTINATION_PICKER_ENABLED' => $this->isDestinationPickerAvailable(),
			'ENABLED_TRASHCAN_TTL' => Configuration::getTrashCanTtl() !== -1,
			'TRASHCAN_TTL' => Configuration::getTrashCanTtl(),
			'CLOUD_DOCUMENT' => $this->getConfigurationOfCloudDocument(),
			'PATH_TO_DISK_VOLUME' => $this->buildPathToDiskVolume(),
			'RESTRICTIONS_MENU_ENTRY' => $restrictionsMenuEntry,
			'IS_QUOTA_ONBOARDING_SHOWN' => $this->isQuotaOnboardingShown(
				$restrictionsMenuEntry,
				$restrictionsAvailabilityStates,
			),
			'PATH_TO_USER_TRASHCAN_LIST' => $this->buildPathToUserTrashcanList(),
			'DOCUMENT_HANDLERS' => $this->getDocumentHandlersForCreatingFile(),
			'STATUS_BIZPROC' => $this->storage->isEnabledBizProc() && Loader::includeModule("bizproc"),
			'SHOW_SEARCH_NOTICE' => \Bitrix\Main\Config\Option::get('disk', 'needBaseObjectIndex', 'x') !== 'N',
			'SEARCH_RESULTS_STREAMING_ENABLED' => Feature::isEnabled(SearchResultsStreaming::class),
			'IS_USER_COLLABER' => $this->isUserCollaber,
			'COLLABER_TOUR_ON_ADD_BUTTON_ID' => self::COLLABER_TOUR_ON_ADD_BUTTON_ID,
			'IS_COLLABER_TOUR_ON_ADD_BUTTON_VIEWED' => $this->isCollaberTourOnAddButtonViewed(),
			'READONLY_COLLAB_FOLDER_STATE_COOKIE_NAME' => $this->getReadOnlyCollabFolderStateCookie()->getName(),
			'ANALYTICS' => $this->analytics,
			'IS_VIEW_BY_UNIFIED_LINK' => $this->isViewByUnifiedLink,
		];
		$this->arResult['TRASHCAN_CLEANER_BOOTSTRAP'] = $this->getTrashCanCleanerBootstrap(
			!empty($this->arResult['STORAGE']['CAN_EMPTY_TRASH']),
		);
		$this->arResult['THUMBNAIL_PULL_TAG'] = $this->subscribeToThumbnails($this->folder);

		$user = $this->getUser();
		$showObjectUniqueCode = $this->request->getQuery('show_object_code');

		if ($user instanceof CUser && is_string($showObjectUniqueCode) && $showObjectUniqueCode !== '')
		{
			$objectForShow = BaseObject::loadByUniqueCode($showObjectUniqueCode);

			$accessLevel = $objectForShow instanceof BaseObject
				? $this->unifiedLinkAccessService->check($objectForShow)
				: null;

			if ($accessLevel instanceof UnifiedLinkAccessLevel && $accessLevel->canRead())
			{
				$urlManager = $this->getUrlManager();
				$uls = $this->unifiedLinkAccessService->getUlsForObjectId($objectForShow->getId());

				if ($objectForShow instanceof File)
				{
					$unifiedLinkSecurityContext = $objectForShow->getStorage()->getCurrentUserSecurityContext(true);
					$canDownload = $objectForShow->canDownload($unifiedLinkSecurityContext);

					$sourceUrl = $canDownload
						? $urlManager->getUrlForDownloadFile($objectForShow)
						: $urlManager->getUrlForShowFile($objectForShow);

					$sourceUri = new Uri($sourceUrl);
					$sourceUrlParams = $this->unifiedLinkUrl->addUlsToParams([], $uls);

					if ($canDownload)
					{
						$encryptedFileData = $this->fileDataParameterService->getEncryptedFileData($objectForShow);

						if ($encryptedFileData !== null)
						{
							$sourceUrlParams[FileDataParameterService::PARAMETER_NAME] = $encryptedFileData;
						}
					}

					$sourceUri->addParams($sourceUrlParams);

					$objectId = $objectForShow->getId();
					$fileForShowData = $objectForShow->getFile();
					$fileForShowData[FileAttributes::KEY_FILE_OBJECT] = $objectForShow;

					$attr = FileAttributes::buildByFileData($fileForShowData, $sourceUri)
						->setObjectId($objectId)
						->setTitle($objectForShow->getName())
						->setAttribute('data-uls', $uls)
						->setDownloadDisabled(!$canDownload)
						->usePasswordProtectedStub()
						->addAction([
							'type' => 'download',
						])
						->addAction([
							'type' => 'copyToMe',
							'text' => Loc::getMessage('DISK_ACTION_SAVE_TO_OWN_FILES'),
							'action' => "BX.Disk.Viewer.Actions.runActionCopyToMe",
							'params' => [
								'objectId' => $objectId,
								'uls' => $uls,
							],
							'extension' => 'disk.viewer.actions',
							'buttonIconClass' => 'ui-btn-icon-cloud',
						])
					;

					// trigger unified link set
					$attr->toDataSet();

					$markdownUrl = $attr->getAttribute(FileAttributes::ATTRIBUTE_MARKDOWN_URL);

					if (is_string($markdownUrl) && $markdownUrl !== '')
					{
						$markdownUri = new Uri($markdownUrl);

						$markdownUri->addParams([
							'_uls' => $uls,
						]);

						$attr->setAttribute(FileAttributes::ATTRIBUTE_MARKDOWN_URL, (string)$markdownUri);
					}

					$tiffPreviewUrl = $attr->getAttribute(FileAttributes::ATTRIBUTE_TIFF_PREVIEW_URL);
					if (is_string($tiffPreviewUrl) && $tiffPreviewUrl !== '')
					{
						$tiffPreviewUri = new Uri($tiffPreviewUrl);

						$tiffPreviewUri->addParams([
							'_uls' => $uls,
						]);

						$attr->setAttribute(FileAttributes::ATTRIBUTE_TIFF_PREVIEW_URL, (string)$tiffPreviewUri);
					}

					$isBoard = (int)$objectForShow->getTypeFile() === TypeFile::BOARD;

					if ($accessLevel->canEdit() && !$isBoard)
					{
						$this->addEditActionToViewerAttributes($attr, $objectForShow, $uls);
					}

					$attr->addAction([
						'type' => 'info',
						'action' => 'BX.Disk.Viewer.Actions.runActionInfo',
						'params' => [
							'objectId' => $objectId,
							'uls' => $uls,
						],
						'extension' => 'disk.viewer.actions',
					]);

					$this->arResult['SHOW_OBJECT'] = [
						'type' => 'file',
						'attributes' => (string)$attr,
					];
				}
			}
		}

		if ($this->gridOptions->getViewMode() === FolderListOptions::VIEW_MODE_TILE)
		{
			$this->arResult['TILE_ITEMS'] = $this->buildTileItems($this->arResult['GRID']['ROWS'], $securityContext);
		}

		if ($this->arResult['STORAGE']['SHOW_BIZPROC'])
		{
			$this->appendToResultAutoloadTemplateBizProc();
		}

		$this->includeComponentTemplate();
	}

	/**
	 * An internal hit of the tile is answered by only_grid: the data of the full page is not built for it.
	 */
	private function processTileInternalHit(\Bitrix\Disk\Internals\Error\ErrorCollection $errorsInGridActions): void
	{
		$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);
		if ($this->isUserCollaber)
		{
			$this->setUiFlagForReadonlyCollabFolderState($this->folder->canAdd($securityContext));
		}

		$tileItemIds = $this->request->getPost('tileItemIds');
		if ($tileItemIds !== null)
		{
			// the answer fits one page starting from the first object, so no more ids are taken than a page holds
			$limit = min(self::TILE_ITEM_IDS_LIMIT, $this->gridOptions->getPageSize());
			$this->requestedTileItemIds = is_array($tileItemIds)
				? array_slice($this->filterObjectIds($tileItemIds), 0, $limit)
				: []
			;
		}

		$grid = $this->getGridData();
		$filterOptions = new Options($this->gridOptions->getGridId());

		$this->arResult = [
			'ERRORS_IN_GRID_ACTIONS' => $errorsInGridActions->toArray(),
			'IS_RUNNING_FILTER' => !empty($filterOptions->getSearchString()),
			'IS_TRASH_MODE' => $this->isTrashMode(),
			'STORAGE' => [
				'BLOCK_ADD_BUTTONS' => $this->shouldBeBlockAddButtons($this->storage),
			],
			'GRID' => $grid,
			'TILE_ITEMS' => $this->buildTileItems($grid['ROWS'], $securityContext),
		];

		$this->includeComponentTemplate('only_grid');
	}

	/**
	 * The actions of the name cell, left to right: the password badge, the folder info button, the favorite star.
	 *
	 * @param array<int, mixed>|null $favoriteObjectIds null when the favorites are not shown
	 */
	private static function buildNameCellActions(
		BaseObject $object,
		array &$attrs,
		bool $isFolder,
		bool $isTile,
		?array $favoriteObjectIds,
	): array
	{
		$objectId = $object->getId();
		$nameCellActions = [];

		if (
			!$isTile
			&& ($attrs['data-password-protected'] ?? '0') === '1'
			&& Feature::isEnabled(PasswordProtectedBadgeFlag::class)
		)
		{
			// The badge extension replaces the placeholder on the client.
			$nameCellActions[] = [
				'class' => 'js-disk-password-badge-placeholder',
				'attributes' => [
					'data-test-id' => "disk-folder-list-row-password-badge-{$objectId}",
				],
			];
		}

		if ($isFolder && !$object->isDeleted() && !$isTile)
		{
			$nameCellActions[] = [
				'class' => 'js-disk-folder-info-placeholder',
				'attributes' => [
					'data-object-id' => $objectId,
					'data-unique-code' => $object->getRealObject()?->getUniqueCode(),
				],
			];
		}

		if ($favoriteObjectIds !== null)
		{
			$favoriteState = isset($favoriteObjectIds[$objectId]) ? '1' : '0';
			$attrs['data-favorite'] = $favoriteState;

			if (!$isTile)
			{
				// The star goes last: the stars of files and folders line up at the right edge of the cell.
				$nameCellActions[] = [
					'class' => 'js-disk-favorite-star',
					'attributes' => [
						'data-object-id' => $objectId,
						'data-favorite' => $favoriteState,
						// the notification of the toggle names the object
						'data-name' => $object->getName(),
					],
				];
			}
		}

		return $nameCellActions;
	}

	/**
	 * The flag of a document encrypted with a password; "not checked" is shown as not protected.
	 */
	private static function getPasswordProtectedAttributes(BaseObject $object): array
	{
		if (!$object instanceof File)
		{
			return [];
		}

		return ['data-password-protected' => $object->isPasswordProtected() ? '1' : '0'];
	}

	private function buildTileItems(array $rows, SecurityContext $securityContext): array
	{
		$isEnabledObjectLock = Configuration::isEnabledObjectLock();
		$tileItems = [];
		foreach ($rows as $row)
		{
			/** @var BaseObject $object */
			$object = $row['object'];
			$uls = $this->getUlsForNavigation($object->getId());
			$objectUls = $this->unifiedLinkAccessService->getUlsForObjectId($object->getId());

			$dataSet = null;
			$viewerAttributes = $row['data']['VIEWER_ATTRS'] ?? null;
			if ($viewerAttributes instanceof ItemAttributes)
			{
				$dataSet = $viewerAttributes->toDataSet();
			}

			if ($this->isViewByUnifiedLink && $object instanceof Folder)
			{
				$dataSet['uls'] = $uls;
				$dataSet['isFolderLink'] = (int)$object->isLink();
			}

			$showFolderInfo = $object instanceof Folder && !$object->isDeleted();
			$info = [
				'id' => $row['id'],
				'name' => $object->getName(),
				'uniqueCode' => $object instanceof Folder || $this->isViewByUnifiedLink
					? $object->getUniqueCode()
					: null,
				'isViewByUnifiedLink' => $this->isViewByUnifiedLink,
				'isFolder' => $object instanceof Folder,
				'showFolderInfo' => $showFolderInfo,
				'folderInfoUniqueCode' => $showFolderInfo ? $object->getRealObject()?->getUniqueCode() : null,
				'isFile' => $object instanceof File,
				'canDownload' => (bool)$row['attrs']['data-can-download'],
				'isPasswordProtected' => ($row['attrs']['data-password-protected'] ?? '0') === '1',
				'isMailAttachments' => ($object instanceof Folder) && $object->getCode() === SpecificFolder::CODE_FOR_MAIL_ATTACHMENTS,
				'canAdd' => ($object instanceof Folder) && $object->canAdd($securityContext),
				'canDelete' => $object->canDelete($securityContext),
				'link' => $row['data']['OPEN_URL'] ?? '',
				'isSymlink' => !empty($row['data']['SHARED']) || $object->isLink(),
				'isLocked' => $isEnabledObjectLock && ($object instanceof File) && $object->getLock(),
				'isDraggable' => !$this->isTrashMode(),
				'isDroppable' => !$this->isTrashMode() && ($object instanceof Folder),
				'formattedSize' => $row['columns']['FORMATTED_SIZE'],
				'actions' => $row['actions'],
				'attributes' => $dataSet,
				'realObjectId' => (int)$object->getRealObjectId(),
				'thumbnailKind' => null,
			];

			if (isset($row['attrs']['data-favorite']))
			{
				$info['isFavorite'] = $row['attrs']['data-favorite'] === '1';
			}

			if ($object instanceof File && TypeFile::isImage($object))
			{
				$info['image'] = $this->buildImageThumbnailUrl(
					$object,
					$this->isViewByUnifiedLink ? $objectUls : null,
					$info['canDownload'],
				);
			}
			elseif ($object instanceof File)
			{
				$previewUrl = $this->buildThumbnailPreviewUrl(
					$object,
					$this->isViewByUnifiedLink ? $objectUls : null,
				);
				if ($previewUrl !== null)
				{
					$info['image'] = $previewUrl;
					$info['thumbnailKind'] = $this->getPageThumbnailKind($object);
				}
			}

			$tileItems[] = $info;
		}

		return $tileItems;
	}

	private function isItTimeToShowBizProc()
	{
		if ($this->isTrashMode())
		{
			return false;
		}

		return $this->storage->isEnabledBizProc() && BizProcManager::isAvailable();
	}

	private function getGridData(): array
	{
		$grid = [
			'ID' => $this->gridOptions->getGridId(),
			'MODE' => $this->gridOptions->getViewMode(),
			'SORT_MODE' => $this->gridOptions->getSortMode(),
			'VIEW_SIZE' => $this->gridOptions->getViewSize(),
		];
		[$grid['SORT'], $grid['SORT_VARS']] = $this->gridOptions->getGridOptionsSorting();
		$isTile = $grid['MODE'] === FolderListOptions::VIEW_MODE_TILE;

		$possibleColumnForSorting = $this->gridOptions->getPossibleColumnForSorting();
		$visibleColumns = array_combine(
			$this->gridOptions->getVisibleColumns(),
			$this->gridOptions->getVisibleColumns(),
		);

		$isEnabledObjectLock = Configuration::isEnabledObjectLock();
		$isEnabledShowExtendedRights = $this->storage->isEnabledShowExtendedRights();
		$isItTimeToShowBizProc = $this->isItTimeToShowBizProc();
		$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);
		$proxyType = $this->storage->getProxyType();
		$isStorageCurrentUser = $proxyType instanceof ProxyType\User && $proxyType->getTitleForCurrentUser() !== $proxyType->getTitle();

		$pageSize = $this->gridOptions->getPageSize();
		$nav = $this->gridOptions->getNavigation();
		$nav->initFromUri();
		if ($this->requestedTileItemIds !== null)
		{
			// the items asked for by id are listed from the start of the list, whatever page the tile is on
			$nav->setCurrentPage(1);
		}

		$parameters = [];

		if (!$this->isViewByUnifiedLink)
		{
			$parameters = Driver::getInstance()->getRightsManager()->addRightsCheck(
				securityContext: $securityContext,
				parameters: $parameters,
				specificColumns: ['ID', 'CREATED_BY'],
			);
		}

		$parameters['order'] = $this->gridOptions->getOrderForOrm();

		if ($isStorageCurrentUser && $this->isCollaber())
		{
			$folderForUploadedFilesId = $this->storage->getFolderForUploadedFiles()?->getId();
			$folderForCreatedFilesId = $this->storage->getFolderForCreatedFiles()?->getId();
			if ($folderForUploadedFilesId !== null)
			{
				$parameters['filter']['!=ID'] = [
					$folderForUploadedFilesId,
					$folderForCreatedFilesId,
				];
			}
		}

		$parameters = $this->modifyByFilter($parameters);
		if ($this->requestedTileItemIds !== null)
		{
			// no object has id 0: an empty list of ids answers no items
			$parameters['filter'][] = ['@ID' => $this->requestedTileItemIds ?: [0]];
		}
		$gridOrder = $parameters['order'];

		try
		{
			if ($this->fileTypePageCollector?->needsExactMatching())
			{
				// stored file type does not tell these categories apart, so the page is built from exact matches
				$gridOrder = $this->appendPrimaryKeyToOrder($parameters['order']);
				$objectIds = $this->collectExactFileTypePageIds($parameters, $gridOrder, $pageSize, $nav->getOffset());
				// exact matching stops at a candidate budget, so the total is only known up to the current page
				$totalObjectCount = $nav->getOffset() + min(count($objectIds), $pageSize);
			}
			else
			{
				$parameters['select'] = ['ID'];
				// +1 lets orm resolve the total on the last page without a dedicated count query
				$parameters['limit'] = $pageSize + 1;
				$parameters['offset'] = $nav->getOffset();
				// the tile pages by "has more" only, so its id query skips the count
				$parameters['count_total'] = !$isTile;

				$objectIds = [];
				$objectIdsCursor = ObjectTable::getList($parameters);
				foreach ($objectIdsCursor as $row)
				{
					$objectIds[] = $row['ID'];
				}
				$totalObjectCount =
					$isTile
						? $nav->getOffset() + count($objectIds)
						: (int)$objectIdsCursor->getCount()
				;

				// a page past the last one is empty, and for an empty page orm reports the offset as the
				// total; only a query from the start of the list tells the real count
				if (!$objectIds && $nav->getOffset() > 0)
				{
					$countParameters = $parameters;
					$countParameters['limit'] = 1;
					$countParameters['offset'] = 0;
					$countParameters['count_total'] = true;

					$totalObjectCount = (int)ObjectTable::getList($countParameters)->getCount();

					// the list could shrink after a deletion: show the last page with records, not an empty one
					$nav->setRecordCount($totalObjectCount);
					if ($this->pinNavigationToLastPage($nav) && $totalObjectCount > 0)
					{
						$parameters['offset'] = $nav->getOffset();
						foreach (ObjectTable::getList($parameters) as $row)
						{
							$objectIds[] = $row['ID'];
						}
					}
				}
			}
		}
		catch (SystemException $exception)
		{
			if ($this->favoriteFilterValue === null)
			{
				throw $exception;
			}

			// the page tells a failed list of the favorites from an empty one
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$this->isFavoriteLoadError = true;
			$objectIds = [];
			$totalObjectCount = 0;
		}

		$favoriteObjectIds = $this->loadFavoriteObjectIds($objectIds);

		$this->folder->preloadOperationsForSpecifiedObjects(
			$objectIds,
			$securityContext,
			shouldPreloadDownloadAccess: true,
		);
		$isShowFromDifferentLevels = $this->isShowFromDifferentLevels($parameters['filter']);
		$isTrashSearchFromDifferentLevels =
			$isShowFromDifferentLevels
			&& isset($parameters['filter']['!=DELETED_TYPE'])
		;
		$trashPathCrumbs = [];
		$sharedObjectIds = [];
		if (!$this->isTrashMode() && $objectIds)
		{
			$sharedObjectIds = $this->getUserShareObjectIds($objectIds);
			$crumbStorage = \Bitrix\Disk\CrumbStorage::getInstance();
		}
		else
		{
			$crumbStorage = \Bitrix\Disk\TrashCrumbStorage::getInstance();
		}

		$possibleToDownloadArchive = ZipNginx\Configuration::isEnabled();
		$nowTime = time() + CTimeZone::getOffset();
		$fullFormatWithoutSec = preg_replace('/:s$/', '', CDatabase::dateFormatToPHP(CSite::GetDateFormat("FULL")));

		$onlyRead = true;

		$urlManager = Driver::getInstance()->getUrlManager();
		$storageTitle = $proxyType->getTitle();

		$countObjectsOnPage = 0;
		if ($this->arParams['RELATIVE_PATH'] !== '/')
		{
			$relativePath = trim($this->arParams['RELATIVE_PATH'], '/');
		}
		else
		{
			$relativePath = '/';
		}

		$parameters = [
			'select' => [
				'*',
				'FILE_CONTENT_TYPE' => 'FILE_CONTENT.CONTENT_TYPE',
				'FILE_WIDTH' => 'FILE_CONTENT.WIDTH',
				'FILE_HEIGHT' => 'FILE_CONTENT.HEIGHT',
				...StoredFileRecordLoader::listingSelect(),
			],
			'runtime' => StoredFileRecordLoader::listingRuntime(),
			'with' => $this->buildWithByVisibleColumns($visibleColumns),
			'filter' => [
				'@ID' => $objectIds ?: [0],
			],
			'order' => $gridOrder,
		];
		if ($isEnabledObjectLock && !$this->isTrashMode())
		{
			$parameters['with'][] = 'LOCK';
		}
		if (!$this->isTrashMode())
		{
			// a link reads its original for its b_file and unified link support, the page loads them together
			$parameters['with'][] = 'REAL_OBJECT';
		}

		$pageRows = [];
		foreach (Folder::getList($parameters) as $row)
		{
			$countObjectsOnPage++;

			if ($countObjectsOnPage > $pageSize)
			{
				break;
			}

			$pageRows[] = [$row, BaseObject::buildFromRow($row, $parameters['with'])];
		}

		$this->preloadRowData($pageRows);
		$this->loadPageThumbnails(array_column($pageRows, 1));

		$rows = [];
		foreach ($pageRows as [$row, $object])
		{
			/** @var File|Folder $object */
			$name = $object->getName();
			$objectId = $object->getId();
			$uls = $this->getUlsForNavigation($objectId);
			$objectUls = $this->unifiedLinkAccessService->getUlsForObjectId($objectId);
			$exportData = [
				'TYPE' => $object->getType(),
				'NAME' => $name,
				'SHARED' => !empty($sharedObjectIds[$row['ID']]),
				'ID' => $objectId,
			];

			$isFolder = $object instanceof Folder;
			$isFile = !$isFolder;
			$supportsUnifiedLink = $object->supportsUnifiedLink();
			$supportsSharingAccessPopup = $supportsUnifiedLink;
			$shouldUseUnifiedLink = $this->shouldUseUnifiedLinkForObject($object, $isStorageCurrentUser);
			$fileType = $isFile ? (int)$object->getTypeFile() : null;
			$isBoard = $fileType === TypeFile::FLIPCHART;
			$downloadSecurityContext = $shouldUseUnifiedLink
				? $this->storage->getCurrentUserSecurityContext(true)
				: $securityContext
			;
			$canDownload = $object->canDownload($downloadSecurityContext);
			$canMarkDeleted = $object->canMarkDeleted($securityContext);
			$canDelete = $object->canDelete($securityContext);

			$actions = $columns = [];

			if ($isTrashSearchFromDifferentLevels)
			{
				// the distance from the current folder loses the deleted folders between it and the object;
				// the deleted part of the path depends only on the parent, so folders and files under it
				// reuse one query: the page is the base url of the trashcan page, the crumbs and the file name
				$trashPathKey = $object->getParentId() . ':' . $object->getDeletedType();
				$objectProxyType = $object->getStorage()->getProxyType();
				if ($isFolder)
				{
					$trashBaseUrl = $objectProxyType->getBaseUrlTashcanList();
					$trashPathCrumbs[$trashPathKey] ??= substr(
						$this->getListingPage($object, null),
						strlen($trashBaseUrl),
					);
					$listingPage = $trashBaseUrl . $trashPathCrumbs[$trashPathKey];
				}
				else
				{
					$trashBaseUrl = $objectProxyType->getBaseUrlTrashcanFileDetail();
					$originalName = $object->getOriginalName();
					$trashPathCrumbs[$trashPathKey] ??= substr(
						$this->getDetailFilePage($object, null),
						strlen($trashBaseUrl),
						-strlen($originalName),
					);
					$detailPageFile = $trashBaseUrl . $trashPathCrumbs[$trashPathKey] . $originalName;
				}
			}
			elseif ($isShowFromDifferentLevels)
			{
				$distance = $crumbStorage->calculateDistance($this->folder, $object) ?: [];
				$pathFromFolder = trim(implode('/', $distance), '/');

				if (!$isFolder)
				{
					$detailPageFile = $this->getDetailFilePage($object, trim($relativePath . '/' . $pathFromFolder, '/'));
				}
				$listingPage = $this->getListingPage($object, trim($relativePath . '/' . $pathFromFolder, '/'));
			}
			else
			{
				if (!$isFolder)
				{
					$detailPageFile = $this->getDetailFilePage($object, $relativePath);
				}
				$listingPage = $this->getListingPage($object, $relativePath);
			}

			if (
				$onlyRead
				&& ($object->canUpdate($securityContext) || $canMarkDeleted)
			)
			{
				$onlyRead = false;
			}

			if ($object->canRead($securityContext))
			{
				if ($isFolder)
				{
					$openUrl = rtrim($listingPage, '/') . '/' . $object->getOriginalName() . '/';

					if ($shouldUseUnifiedLink)
					{
						$openUrl = $this->unifiedLinkUrl->addUlsToUrl($openUrl, $uls);
					}

					$exportData['OPEN_URL'] = $urlManager->encodeUrn($openUrl);

					if ($shouldUseUnifiedLink)
					{
						$ulsJs = htmlspecialcharsbx(CUtil::JSEscape($uls));
						$ulsJs = "'$ulsJs'";
					}
					else
					{
						$ulsJs = 'null';
					}

					$openAction = [
						'id' => 'open',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_OPEN'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_open.svg',
						'actionPanelIcon' => 'go-to-m',
						'className' => 'disk-folder-list-context-menu-item',
						'href' => $exportData['OPEN_URL'],
						'onclick' => "BX.Disk['FolderListClass_{$this->componentId}'].openFolderByContextMenu(this, event, {$objectId}, {
							id: {$objectId},
							name: '" . CUtil::JSEscape($name) . "',
							uniqueCode: '" . CUtil::JSEscape($object->getUniqueCode()) . "',
							isFolderLink: " . ($object->isLink() ? 'true' : 'false') . ",
							uls: $ulsJs,
						});",
					];
				}
				elseif ($isBoard)
				{
					$openUrl = $this->getUrlManager()->getUrlForViewBoard($object, false, 'disk_page');

					$openAction = [
						'id' => 'open',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_OPEN'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_open.svg',
						'actionPanelIcon' => 'go-to-m',
						'className' => 'disk-folder-list-context-menu-item',
						'href' => $openUrl,
						'target' => '_blank',
					];
				}
				else
				{
					if ($shouldUseUnifiedLink)
					{
						$detailPageFile = $this->unifiedLinkUrl->addUlsToUrl($detailPageFile, $objectUls);
					}

					$exportData['OPEN_URL'] = $urlManager->encodeUrn($detailPageFile);
					$openAction = [
						'id' => 'open',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_DETAILS'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_open.svg',
						'className' => 'disk-folder-list-context-menu-item',
						'href' => $exportData['OPEN_URL'],
						'onclick' => "BX.SidePanel.Instance.open('" . CUtil::JSEscape($exportData['OPEN_URL']) . "'); event.preventDefault();",
					];
				}

				$actions[] = $openAction;

				if ($isFile && !$isBoard && $supportsUnifiedLink)
				{
					$viewUnifiedLinkOptions = [];

					if (!empty($this->analytics) && Availability::isAvailableForObject($object))
					{
						$viewUnifiedLinkOptions['additionalQueryParams']['analytics'] = $this->analytics;
					}

					$viewUnifiedLink = $urlManager->getUnifiedLink($object, $viewUnifiedLinkOptions);

					$actions[] = [
						'id' => 'view',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_OPEN'),
						'icon' => '/bitrix/js/disk/css/images/disk-icon-opened-eye.svg',
						'className' => 'disk-folder-list-context-menu-item',
						'onclick' => "BX.Disk.Viewer.Actions.openInNewTab(null, { url: '" . CUtil::JSEscape($viewUnifiedLink) . "'}); event.preventDefault();",
					];
				}

				if ($isFile && $canDownload)
				{
					$downloadUrl = $urlManager->getUrlForDownloadFile($object);

					if ($shouldUseUnifiedLink)
					{
						$downloadUrl = $this->unifiedLinkUrl->addUlsToUrl($downloadUrl, $objectUls);
					}

					$actions[] = [
						'className' => 'disk-folder-list-context-menu-item',
						'attrs' => [
							'data-testid' => 'disk-folder-list-file-download-menu-item',
						],
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_download.svg',
						"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_DOWNLOAD'),
						"href" => $downloadUrl,
					];
				}
				elseif (
					$isFolder
					&& $possibleToDownloadArchive
					&& !$object->isDeleted()
					&& $canDownload
				)
				{
					if ($shouldUseUnifiedLink)
					{
						$folderUniqueCodeJs = CUtil::JSEscape($object->getUniqueCode());
						$folderUniqueCodeJs = "'$folderUniqueCodeJs'";

						$downloadArchiveAction = "
							event.preventDefault();
							BX.Disk.FolderListClass_{$this->getComponentId()}.downloadFolderArchiveByUnifiedLink($folderUniqueCodeJs);
						";

						$uriToDownloadArchive = '#';
					}
					else
					{
						$uriToDownloadArchive = UrlManager::getInstance()->create(
							action: 'disk.api.folder.downloadArchive',
							params: [
								'folderId' => $objectId,
							],
						);

						$downloadArchiveAction = "
							event.preventDefault();
							BX.Disk.FolderListClass_{$this->getComponentId()}.checkFileLimit('" . $objectId . "', '" . $uriToDownloadArchive . "', " . $ulsJs . ");
						";
					}

					$actions[] = [
						'className' => 'disk-folder-list-context-menu-item',
						'attrs' => [
							'data-testid' => 'disk-folder-list-folder-download-menu-item',
						],
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_download.svg',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_DOWNLOAD'),
						'href' => $uriToDownloadArchive,
						'onclick' => $downloadArchiveAction,
					];
				}

				if ($object->isDeleted() && $object->canRestore($securityContext))
				{
					if ($this->isViewByUnifiedLink)
					{
						$uniqueCodeJs = CUtil::JSEscape($object->getUniqueCode());
						$uniqueCodeJs = "'$uniqueCodeJs'";
					}
					else
					{
						$uniqueCodeJs = 'null';
					}

					$actions[] = [
						"text" => Loc::getMessage('DISK_TRASHCAN_ACT_RESTORE'),
						'className' => 'disk-folder-list-context-menu-item',
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_recover.svg',
						"onclick" => "BX.Disk['FolderListClass_{$this->getComponentId()}'].openConfirmRestore({
							object: {
								id: {$object->getId()},
								name: '" . CUtil::JSEscape($name) . "',
								isFolder: " . ($isFolder ? 'true' : 'false') . ",
								uniqueCode: $uniqueCodeJs,
							 }
						})",
					];
				}

				if ($isFile
					&& !$isBoard
					&& $object->canUpdate($securityContext)
					&& DocumentHandler::isEditable($object->getExtension())
				)
				{
					$isSetLocalDocumentService = UserConfiguration::isSetLocalDocumentService();
					$actions[] = [
						'id' => 'edit',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_EDIT'),
						'className' => $isSetLocalDocumentService ? 'disk-folder-list-context-menu-item' : 'disk-popup-menu-hidden-item disk-folder-list-context-menu-item',
						'hide' => !$isSetLocalDocumentService,
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_edit.svg',
						'onclick' => "BX.UI.Viewer.Instance.runActionByNode(BX('disk_obj_{$objectId}'), 'edit', {
							modalWindow: BX.Disk.openBlankDocumentPopup()
						});",
					];
				}

				if ($supportsUnifiedLink)
				{
					$internalLink = $urlManager->getUnifiedLink($object, ['absolute' => true]);
				}
				elseif ($isFolder)
				{
					$internalLink = $urlManager->getUrlFocusController('openFolderList', ['folderId' => $object->getId()], true);
				}
				else
				{
					$internalLink = $urlManager->getUrlFocusController('showObjectInGrid', [
						'objectId' => $object->getId(),
						'cmd' => 'show',
					], true);
				}

				$closeActionsMenu = "BX.Disk['FolderListClass_{$this->componentId}']"
					. ".closeRowActionsMenu?.({$objectId});"
				;


				$actionToShare = $this->buildShareSectionItems(
					$object,
					$securityContext,
					$internalLink,
					$closeActionsMenu,
					$objectId,
					$name,
					$isFolder,
					$supportsUnifiedLink,
					$supportsSharingAccessPopup,
				);

				if (!$isFolder && !$object->isDeleted() && $isEnabledObjectLock && $object->canLock($securityContext))
				{
					$actions[] = [
						"id" => "lock",
						"className" => $object->getLock() ? "disk-popup-menu-hidden-item disk-folder-list-context-menu-item" : 'disk-folder-list-context-menu-item',
						"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_LOCK'),
						'hide' => $object->getLock() ? true : false,
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_lock.svg',
						"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].lockFile({
							object: {
								id: {$objectId},
								name: '" . CUtil::JSEscape($name) . "'
							}
						}); BX.fireEvent(document.body, 'click');",
					];
				}
				if ($isEnabledObjectLock && !$isFolder && !$object->isDeleted() && $object->canUnlock($securityContext))
				{
					$actions[] = [
						"id" => "unlock",
						"className" => !$object->getLock() ? "disk-popup-menu-hidden-item disk-folder-list-context-menu-item" : 'disk-folder-list-context-menu-item',
						"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_UNLOCK'),
						'hide' => !$object->getLock() ? true : false,
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_unlock.svg',
						"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].unlockFile({
							object: {
								id: {$objectId},
								name: '" . CUtil::JSEscape($name) . "'
							}
						}); BX.fireEvent(document.body, 'click');",
					];
				}

				if ($actionToShare)
				{
					$actions[] = [
						'id' => 'share-section',
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_SHARE_COMPLEX'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_share.svg',
						'className' => 'disk-folder-list-context-menu-item',
						'attrs' => [
							'data-testid' => 'disk-folder-list-share-menu-item',
						],
						'dataset' => [
							'preventCloseContextMenu' => true,
							'testid' => 'disk-folder-list-menu-share-section',
						],
						'items' => $actionToShare,
					];
				}

				if ($isEnabledShowExtendedRights && !$object->isDeleted() && !$object->isLink() && $object->canChangeRights($securityContext))
				{
					$actions[] = [
						"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_RIGHTS_SETTINGS'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_general_access.svg',
						'className' => 'disk-folder-list-context-menu-item',
						"onclick" => $this->filterB24Feature(
							$isFolder ? 'disk_folder_rights' : 'disk_file_rights',
							"BX.Disk['FolderListClass_{$this->componentId}'].showRightsOnObjectDetail({
								object: {
									id: {$objectId},
									name: '" . CUtil::JSEscape($name) . "',
									isFolder: " . ($isFolder ? 'true' : 'false') . "
								 }
							})",
						),
					];
				}

				if (!$object->isDeleted())
				{
					if ($object->canRename($securityContext))
					{
						$actions[] = [
							"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_RENAME'),
							'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_rename.svg',
							'className' => 'disk-folder-list-context-menu-item',
							"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].renameInline({$objectId})",
						];
					}

					$actions[] = [
						"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_COPY'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_copy.svg',
						'className' => 'disk-folder-list-context-menu-item',
						"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].openCopyModalWindow(BX.Disk['FolderListClass_{$this->componentId}'].destinationRootObject, {
							id: {$objectId},
							name: '" . CUtil::JSEscape($name) . "',
							uls: " . ($this->isViewByUnifiedLink ? "'" . CUtil::JSEscape($objectUls) . "'" : 'null') . "
						});",
					];

					if ($canMarkDeleted)
					{
						$actions[] = [
							"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_MOVE'),
							'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_move.svg',
							'className' => 'disk-folder-list-context-menu-item',
							"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].openMoveModalWindow(BX.Disk['FolderListClass_{$this->componentId}'].destinationRootObject, {
								id: {$objectId},
								name: '" . CUtil::JSEscape($name) . "',
								uls: " . ($this->isViewByUnifiedLink ? "'" . CUtil::JSEscape($objectUls) . "'" : 'null') . "
							});",
						];
					}

					if (
						!$isStorageCurrentUser
						&& (!isset($sharedObjectIds[$object->getRealObjectId()])
							|| $sharedObjectIds[$object->getRealObjectId()]['TO_ENTITY'] != Sharing::CODE_USER . $this->getUser()->getId())
					)
					{
						$actions[] = [
							'id' => 'connect',
							"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_CONNECT'),
							'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_connect_to_disk.svg',
							'className' => 'disk-folder-list-context-menu-item',
							"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].connectObjectToDisk({
								object: {
									id: {$objectId},
									name: '" . CUtil::JSEscape($name) . "',
									isFolder: " . ($isFolder ? 'true' : 'false') . "
								}
							});",
						];
					}
				}

				if (!$isFolder)
				{
					$linkOnHistory = CComponentEngine::makePathFromTemplate(
						$this->arParams['PATH_TO_FILE_HISTORY'],
						[
							'FILE_ID' => $object->getId(),
						],
					);

					if ($shouldUseUnifiedLink)
					{
						$linkOnHistory = $this->unifiedLinkUrl->addUlsToUrl($linkOnHistory, $objectUls);
					}

					$actions[] = [
						'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_SHOW_HISTORY'),
						'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_history.svg',
						'className' => 'disk-folder-list-context-menu-item',
						'onclick' =>  Bitrix24Manager::isFeatureEnabled('disk_file_history') ? "BX.SidePanel.Instance.open('{$linkOnHistory}')" : "BX.UI.InfoHelper.show('limit_office_version_storage');",
					];
				}
			}

			$columnsBizProc = [
				'BIZPROC' => '',
			];
			$bizprocIcon = [
				'BIZPROC' => '',
			];
			if ($isItTimeToShowBizProc && !$isFolder)
			{
				[$actions, $columnsBizProc, $bizprocIcon] = $this->getBizProcData(
					$object,
					$securityContext,
					$actions,
					$columnsBizProc,
					$bizprocIcon,
					$exportData,
					(string)$row['ID'],
					menuOnly: $isTile,
				);
			}

			if (!$object->isDeleted() && $canMarkDeleted && $object->isLink())
			{
				$actions[] = [
					"id" => "detach",
					'className' => 'disk-folder-list-context-menu-item',
					"text" => Loc::getMessage('DISK_FOLDER_LIST_DETACH_BUTTON'),
					'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_disconnect.svg',
					"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmDetach({
								object: {
									id: {$objectId},
									name: '" . CUtil::JSEscape($name) . "',
									isFolder: " . ($isFolder ? 'true' : 'false') . "
								 }
							})",
				];
			}
			elseif (
				$object->getCode() !== Folder::CODE_FOR_UPLOADED_FILES
				&& (
					(
						!$object->isDeleted()
						&& !$object->isLink()
						&& ($canMarkDeleted || $canDelete)
					)
					|| ($object->isDeleted() && $canDelete)
				)
			)
			{
				if ($this->isViewByUnifiedLink)
				{
					$uniqueCodeJs = CUtil::JSEscape($object->getUniqueCode());
					$uniqueCodeJs = "'$uniqueCodeJs'";
				}
				else
				{
					$uniqueCodeJs = 'null';
				}

				$actions[] = [
					// the menu script puts the BitrixGPT item right above this one
					'id' => 'delete',
					"text" => Loc::getMessage('DISK_FOLDER_LIST_ACT_MARK_DELETED'),
					'icon' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_remove.svg',
					'className' => 'disk-folder-list-context-menu-item',
					"onclick" => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmDelete({
							object: {
								id: {$objectId},
								name: '" . CUtil::JSEscape($name) . "',
								isDeleted: " . ($object->isDeleted() ? 'true' : 'false') . ",
								isFolder: " . ($isFolder ? 'true' : 'false') . ",
								uniqueCode: $uniqueCodeJs,
							 },
							canMarkDeleted: " . ($canMarkDeleted ? 'true' : 'false') . ",
							canDelete: " . ($canDelete ? 'true' : 'false') . "
						})",
				];
			}
			$iconClass = Ui\Icon::getIconClassByObject($object, !empty($sharedObjectIds[$objectId]));

			if ($isFolder && !$isTile)
			{
				$nameSpecialChars = htmlspecialcharsbx($name);
				$ulsSpecialChars = htmlspecialcharsbx($uls);
				$uniqueCodeSpecialChars = htmlspecialcharsbx($object->getUniqueCode());
				$isFolderLink = (int)$object->isLink();
				$hrefAttribute = empty($exportData['OPEN_URL']) ? '' : " href=\"{$exportData['OPEN_URL']}\"";

				$columnName = "
					<table class=\"bx-disk-object-name\"><tr>
							<td style=\"width: 45px;\">
								<div data-object-id=\"{$objectId}\" class=\"js-disk-grid-open-folder bx-file-icon-container-small {$iconClass}\"></div>
							</td>
							<td><a class=\"bx-disk-folder-title js-disk-grid-folder\" id=\"disk_obj_{$objectId}\"{$hrefAttribute}
								data-object-id=\"{$objectId}\" data-can-add=\"{$object->canAdd($securityContext)}\"
								data-unique-code=\"$uniqueCodeSpecialChars\" data-is-folder-link=\"$isFolderLink\"
								data-uls=\"$ulsSpecialChars\"
								onclick=\"BX.Disk['FolderListClass_{$this->componentId}'].openFolderByAnchor(this, event);\"
							>{$nameSpecialChars}</a></td>
					</tr></table>
				";
			}
			elseif (!$isFolder)
			{
				$sourceUrl = $canDownload
					? $urlManager->getUrlForDownloadFile($object)
					: $urlManager->getUrlForShowFile($object);

				$sourceUri = new Uri($sourceUrl);

				if ($shouldUseUnifiedLink)
				{
					$this->unifiedLinkUrl->addUlsToUri($sourceUri, $objectUls);
				}

				if ($canDownload)
				{
					$encryptedFileData = $this->fileDataParameterService->getEncryptedFileData($object);

					if ($encryptedFileData !== null)
					{
						$sourceUri->addParams([
							FileDataParameterService::PARAMETER_NAME => $encryptedFileData,
						]);
					}
				}

				$fileData = [
					'ID' => $object->getFileId(),
					'CONTENT_TYPE' => $row['FILE_CONTENT_TYPE'],
					'WIDTH' => $row['FILE_WIDTH'],
					'HEIGHT' => $row['FILE_HEIGHT'],
					'ORIGINAL_NAME' => $object->getName(),
					'FILE_SIZE' => $object->getSize(),
				];
				$attr = $this->buildItemAttributes($object, $sourceUri, $fileData)
					->setTitle($object->getName())
					->setGroupBy($this->componentId)
					->setDownloadDisabled(!$canDownload)
				;

				if ($canDownload)
				{
					$attr->addAction([
						'type' => 'download',
					]);
					$attr->addAction([
						'type' => 'copyToMe',
						'text' => Loc::getMessage('DISK_ACTION_SAVE_TO_OWN_FILES'),
						'action' => "BX.Disk.Viewer.Actions.runActionCopyToMe",
						'params' => [
							'objectId' => $objectId,
							'uls' => $shouldUseUnifiedLink ? $objectUls : null,
						],
						'extension' => 'disk.viewer.actions',
						'buttonIconClass' => 'ui-btn-icon-cloud',
						'attrs' => [
							'data-testid' => 'disk-folder-list-copy-to-me-viewer-action',
						],
					]);
				}

				if ($shouldUseUnifiedLink)
				{
					$attr->setAttribute('data-uls', $objectUls);
				}

				if ($isFile && $object->canUpdate($securityContext) && !$isBoard)
				{
					$this->addEditActionToViewerAttributes(
						attr: $attr,
						file: $object,
						uls: $shouldUseUnifiedLink ? $objectUls : null,
					);
				}

				$attr->addAction([
					'type' => 'info',
					'action' => 'BX.Disk.Viewer.Actions.runActionInfo',
					'params' => [
						'objectId' => $objectId,
						'uls' => $shouldUseUnifiedLink ? $objectUls : null,
					],
					'extension' => 'disk.viewer.actions',
				]);

				if ($isBoard)
				{
					$cElementParam = 'disk_page';
					if ($supportsUnifiedLink)
					{
						$attr->setUnifiedLinkOptions(['additionalQueryParams' => ['c_element' => $cElementParam]]);
					}
					else
					{
						$openUrl = $this->getUrlManager()->getUrlForViewBoard($object, false, $cElementParam);
						$attr->addAction(
							[
								'type' => 'open',
								'buttonIconClass' => ' ',
								'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
								'params' => [
									'objectId' => $objectId,
									'url' => $openUrl,
								],
							],
						);
					}
				}
				elseif (
					$supportsUnifiedLink
					&& !empty($this->analytics)
					&& Availability::isAvailableForObject($object)
				)
				{
					$attr->setUnifiedLinkOptions([
						'additionalQueryParams' => [
							'analytics' => $this->analytics,
						],
					]);
				}

				if ($isTile)
				{
					$exportData['VIEWER_ATTRS'] = $attr;
				}
			}

			if (!$isFolder && !$isTile)
			{
				$lockedBy = null;
				$inlineStyleLockIcon = 'style="display:none;"';
				if ($isEnabledObjectLock && $object->getLock())
				{
					$lockedBy = $object->getLock()->getCreatedBy();
					$inlineStyleLockIcon = '';
				}

				$nameSpecialChars = htmlspecialcharsbx($name);
				$thumbnailMarkup = $this->buildListThumbnailMarkup(
					$object,
					$shouldUseUnifiedLink ? $objectUls : null,
					$canDownload,
				);

				$columnName = "
					<table class=\"bx-disk-object-name\"><tr>
						<td style=\"width: 45px;\">
							<div data-object-id=\"{$objectId}\" {$thumbnailMarkup['attributes']} class=\"bx-file-icon-container-small {$iconClass}{$thumbnailMarkup['class']}\">{$thumbnailMarkup['image']}
								<div id=\"lock-anchor-created-{$objectId}-{$this->componentId}\" {$inlineStyleLockIcon} class=\"js-lock-icon js-disk-locked-document-tooltip disk-locked-document-block-icon-small-list disk-locked-document-block-icon-small-folder\" data-lock-created-by=\"{$lockedBy}\"></div>
							</div>
						</td>
						<td><span class=\"bx-disk-folder-title\" style='cursor: pointer;' id=\"disk_obj_{$objectId}\" href=\"{$exportData['OPEN_URL']}\" {$attr}>{$nameSpecialChars}</span></td>
						<td>{$bizprocIcon['BIZPROC']}</td>
					</tr></table>
				";

			}

			if ($isTile)
			{
				// the tile reads only the size from the columns, table cells are not rendered there
				$columns = [
					'ID' => $objectId,
					'FORMATTED_SIZE' => $isFolder ? '' : CFile::formatSize($object->getSize()),
				];
			}
			else
			{
				$timestampCreate = $object->getCreateTime()->toUserTime()->getTimestamp();
				$timestampUpdate = $object->getUpdateTime()->toUserTime()->getTimestamp();
				$timestampDelete = $object->isDeleted() ? $object->getDeleteTime()->toUserTime()->getTimestamp() : 0;

				$columns = [
					'ID' => $objectId,
					'CREATE_TIME' => ($nowTime - $timestampCreate > 158400) ? formatDate($fullFormatWithoutSec, $timestampCreate, $nowTime) : formatDate('x', $timestampCreate, $nowTime),
					'UPDATE_TIME' => ($nowTime - $timestampUpdate > 158400) ? formatDate($fullFormatWithoutSec, $timestampUpdate, $nowTime) : formatDate('x', $timestampUpdate, $nowTime),
					'DELETE_TIME' => ($nowTime - $timestampDelete > 158400) ? formatDate($fullFormatWithoutSec, $timestampDelete, $nowTime) : formatDate('x', $timestampDelete, $nowTime),
					'NAME' => $columnName,
					'FORMATTED_SIZE' => $isFolder ? '' : CFile::formatSize($object->getSize()),
				];
			}

			if (isset($visibleColumns['CREATE_USER']))
			{
				$createUser = $object->getCreateUser();
				$createdByLink = \CComponentEngine::makePathFromTemplate(
					$this->arParams['PATH_TO_USER'],
					['user_id' => $object->getCreatedBy()],
				);

				$columns['CREATE_USER'] = '
					<div class="bx-disk-user-link">' . $createUser->renderAvatar() . "</span><a target='_blank' href=\"{$createdByLink}\" id=\"\">" . htmlspecialcharsbx(
						$createUser->getFormattedName()) . "</a></div>
				";
			}

			if (isset($visibleColumns['UPDATE_USER']))
			{
				$updateUser = $object->getUpdateUser() ?: $object->getCreateUser();
				$updatedByLink = \CComponentEngine::makePathFromTemplate(
					$this->arParams['PATH_TO_USER'],
					['user_id' => $updateUser->getId()],
				);

				$columns['UPDATE_USER'] = "
					<div class=\"bx-disk-user-link\">{$updateUser->renderAvatar()}<a target='_blank' href=\"{$updatedByLink}\" id=\"\">" . htmlspecialcharsbx(
						$updateUser->getFormattedName()) . "</a></div>
				";
			}

			if (isset($visibleColumns['DELETE_USER']))
			{
				$deleteUser = $object->getDeleteUser() ?: $object->getCreateUser();
				$deletedByLink = \CComponentEngine::makePathFromTemplate(
					$this->arParams['PATH_TO_USER'],
					['user_id' => $deleteUser->getId()],
				);

				$columns['DELETE_USER'] = "
					<div class=\"bx-disk-user-link\">{$deleteUser->renderAvatar()}<a target='_blank' href=\"{$deletedByLink}\" id=\"\">" . htmlspecialcharsbx(
						$deleteUser->getFormattedName()) . "</a></div>
				";
			}

			if ($isItTimeToShowBizProc && !$isTile)
			{
				$columns['BIZPROC'] = $columnsBizProc["BIZPROC"];
			}

			$attrs = [
				'data-testid' => "disk-folder-list-grid-row-{$objectId}",
				'data-can-destroy' => (int)$canDelete,
				'data-can-download' => $canDownload,
				'data-is-folder' => $isFolder,
				'data-is-file' => !$isFolder,
			] + self::getPasswordProtectedAttributes($object);

			if ($this->isViewByUnifiedLink)
			{
				$attrs['data-unique-code'] = $object->getUniqueCode();
			}

			$nameCellActions = self::buildNameCellActions($object, $attrs, $isFolder, $isTile, $favoriteObjectIds);

			$rows[] = [
				'id' => $objectId,
				'object' => $object,
				'data' => $exportData,
				'columns' => $columns,
				'cellActions' => $nameCellActions ? ['NAME' => $nameCellActions] : [],
				'attrs' => $attrs,
				'actions' => $this->appendBitrixGptMenuAction($actions, $object),
			];
		}

		$nav->setRecordCount($totalObjectCount);

		$grid['HEADERS'] = $this->getGridHeaders();
		$grid['NAV_OBJECT'] = $nav;

		$grid['COLUMN_FOR_SORTING'] = $possibleColumnForSorting;
		$grid['ROWS'] = $rows;
		$grid['ACTION_PANEL'] = $this->getGroupActions([
			'edit' => !$onlyRead,
			'delete' => !$onlyRead,
		]);

		$grid['ONLY_READ_ACTIONS'] = $onlyRead;

		return $grid;
	}

	/**
	 * Reads the thumbnails of the files of the page at once and queues the files still without them.
	 * A link is shown with the thumbnail of its original and queues the original.
	 *
	 * @param BaseObject[] $objects
	 */
	private function loadPageThumbnails(array $objects): void
	{
		$this->pageThumbnails = [];

		try
		{
			$provider = new ThumbnailProvider();
			$sources = $provider->resolveSources($objects);
			if (empty($sources))
			{
				return;
			}

			$previewImageIds = $provider->getPreviewImageIds(
				array_map(static fn(ThumbnailSource $source): int => $source->fileId, $sources),
			);
			$kindResolver = new ThumbnailKindResolver();
			$lazyCandidates = [];
			foreach ($sources as $objectId => $source)
			{
				$kind = $kindResolver->resolve($source->name);
				$previewImageId = $previewImageIds[$source->fileId] ?? 0;
				$this->pageThumbnails[$objectId] = [
					'kind' => $kind,
					'hasPreview' => $previewImageId > 0,
				];

				if ($kind !== null && $previewImageId <= 0)
				{
					$lazyCandidates[] = [
						'fileId' => $source->fileId,
						'objectId' => $source->realObjectId,
						'name' => $source->name,
						'size' => $source->size,
					];
				}
			}

			if (!empty($lazyCandidates) && !$this->isTrashMode())
			{
				ServiceLocator::getInstance()->get(ThumbnailQueueService::class)->enqueueLazy($lazyCandidates);
			}
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create('thumbnail', feature: 'thumbnail')->error(
				'Thumbnails of the folder page could not be read: {message}',
				['message' => $exception->getMessage(), 'folderId' => $this->folder?->getId()],
			);
		}
	}

	/**
	 * Kind of the thumbnail a file of the page is shown with, null for a file shown with its icon.
	 */
	private function getPageThumbnailKind(BaseObject $object): ?string
	{
		$thumbnail = $this->pageThumbnails[(int)$object->getId()] ?? null;
		if ($thumbnail === null || !$thumbnail['hasPreview'])
		{
			return null;
		}

		return $thumbnail['kind']?->value;
	}

	/**
	 * @param string|null $uls unified link session the url is opened with
	 */
	private function buildThumbnailPreviewUrl(File $object, ?string $uls): ?string
	{
		if ($this->getPageThumbnailKind($object) === null)
		{
			return null;
		}

		$params = [
			'fileId' => $object->getId(),
			// the content of the version in the url: the browser keeps a thumbnail for a day
			'contentId' => (int)$object->getFileId(),
			'signature' => ParameterSigner::getImageSignature($object->getId(), 400, 400),
			'width' => 400,
			'height' => 400,
		];
		if ($uls !== null)
		{
			$params = $this->unifiedLinkUrl->addUlsToParams($params, $uls);
		}

		$encryptedFileData = $this->fileDataParameterService->getEncryptedFileData($object);
		if ($encryptedFileData !== null)
		{
			$params[FileDataParameterService::PARAMETER_NAME] = $encryptedFileData;
		}

		return (string)UrlManager::getInstance()->create('disk.api.file.showPreview', $params);
	}

	/**
	 * The tile and the list share the size, so they share the resized copy of the image.
	 *
	 * @param string|null $uls unified link session the url is opened with
	 */
	private function buildImageThumbnailUrl(File $object, ?string $uls, bool $canDownload): Uri
	{
		$params = [
			'fileId' => $object->getId(),
			// the content of the version in the url: the browser keeps an image for a day
			'contentId' => (int)$object->getFileId(),
			'signature' => ParameterSigner::getImageSignature($object->getId(), 400, 400),
			'width' => 400,
			'height' => 400,
		];
		if ($uls !== null)
		{
			$params = $this->unifiedLinkUrl->addUlsToParams($params, $uls);
		}

		if ($canDownload)
		{
			$encryptedFileData = $this->fileDataParameterService->getEncryptedFileData($object);
			if ($encryptedFileData !== null)
			{
				$params[FileDataParameterService::PARAMETER_NAME] = $encryptedFileData;
			}
		}

		return UrlManager::getInstance()->create('disk.api.file.showImage', $params);
	}

	/**
	 * Markup of the small icon of a file in the list: the thumbnail, or the kind of the thumbnail the icon
	 * waits for. The page finds the icons of a file and of the links to it by data-real-object-id.
	 *
	 * @return array{attributes: string, class: string, image: string}
	 */
	private function buildListThumbnailMarkup(File $object, ?string $uls, bool $canDownload): array
	{
		$attributes = 'data-real-object-id="' . (int)$object->getRealObjectId() . '"';

		$previewUrl = TypeFile::isImage($object)
			? $this->buildImageThumbnailUrl($object, $uls, $canDownload)
			: $this->buildThumbnailPreviewUrl($object, $uls)
		;
		if ($previewUrl !== null)
		{
			$image = '<img class="disk-folder-list-thumbnail" src="' . htmlspecialcharsbx((string)$previewUrl) . '"'
				. ' loading="lazy" alt="' . htmlspecialcharsbx((string)$object->getName()) . '">'
			;

			return [
				'attributes' => $attributes,
				'class' => ' disk-folder-list-icon-has-thumbnail',
				'image' => $image,
			];
		}

		$kind = $this->pageThumbnails[(int)$object->getId()]['kind'] ?? null;
		if ($kind instanceof ThumbnailKind)
		{
			$attributes .= ' data-thumbnail-kind="' . $kind->value . '"';
		}

		return [
			'attributes' => $attributes,
			'class' => '',
			'image' => '',
		];
	}

	/**
	 * The open folder learns about thumbnails getting ready, also when every file of the page already has one:
	 * a file uploaded into the folder gets its thumbnail later.
	 *
	 * @return string|null watch tag the page extends while it is open
	 */
	private function subscribeToThumbnails(Folder $folder): ?string
	{
		if ($this->isTrashMode())
		{
			return null;
		}

		$isAnyKindEnabled = false;
		foreach (ThumbnailKind::cases() as $kind)
		{
			$isAnyKindEnabled = $isAnyKindEnabled || ThumbnailSettings::isKindEnabled($kind);
		}
		if (!$isAnyKindEnabled)
		{
			return null;
		}

		$tag = new FolderThumbnailTag((int)$folder->getRealObjectId());
		$tag->subscribe((int)CurrentUser::get()->getId());

		return $tag->getName();
	}

	private function appendBitrixGptMenuAction(array $actions, BaseObject $object): array
	{
		if (
			!$object instanceof File
			|| $this->isTrashMode()
			|| $this->isViewByUnifiedLink
			|| (int)$object->getTypeFile() === TypeFile::FLIPCHART
		)
		{
			return $actions;
		}

		// the availability service is wired with aiassistant classes, so the locator needs the module loaded
		if (!Loader::includeModule('aiassistant'))
		{
			return $actions;
		}

		$file = ServiceLocator::getInstance()->get(FileChatAvailability::class)->getAvailableMenuFile(
			$object,
			(int)CurrentUser::get()->getId(),
		);
		if ($file === null)
		{
			return $actions;
		}

		// a menu rebuilt from these actions keeps the item where the menu script puts it: right above Delete, else last
		$position = count($actions);
		foreach (array_values($actions) as $index => $action)
		{
			if (($action['id'] ?? null) === 'delete')
			{
				$position = $index;
				break;
			}
		}
		array_splice($actions, $position, 0, [['id' => 'bitrixgpt', 'fileId' => (int)$file->getId()]]);

		return $actions;
	}

	/**
	 * Reads candidates in batches until the page of exactly classified files is complete.
	 * Every batch uses the filter, runtime fields and rights check of the original query.
	 * @param array $parameters Query parameters built for the page of the folder list.
	 * @param array $order Order of candidates, stable across batches.
	 * @param int $pageSize Size of the current page.
	 * @param int $offset Offset counted in matched objects.
	 * @return array Ids of the page and one extra id when the next page exists.
	 * @throws SystemException
	 */
	private function collectExactFileTypePageIds(array $parameters, array $order, int $pageSize, int $offset): array
	{
		// a symlink row keeps its own name and file type, so the prefilter and the exact check read the same data
		$parameters['select'] = ['ID', 'TYPE', 'NAME', 'TYPE_FILE'];
		$parameters['order'] = $order;

		$collectResult = $this->fileTypePageCollector->collectPage(
			static function(int $batchOffset, int $batchLimit) use ($parameters): Result {
				$parameters['offset'] = $batchOffset;
				$parameters['limit'] = $batchLimit;

				$objects = [];
				foreach (ObjectTable::getList($parameters) as $row)
				{
					$objects[] = BaseObject::buildFromArray($row);
				}

				return (new Result())->setData(['objects' => $objects]);
			},
			$pageSize,
			$offset,
		);

		if (!$collectResult->isSuccess())
		{
			throw new SystemException(implode('; ', $collectResult->getErrorMessages()));
		}

		$objectIds = [];
		foreach ($collectResult->getData()['objects'] as $object)
		{
			$objectIds[] = $object->getId();
		}

		return $objectIds;
	}

	/** Makes the candidate order the same in every batch: the unique key follows the direction of the main one. */
	private function appendPrimaryKeyToOrder(array $order): array
	{
		if (isset($order['ID']))
		{
			return $order;
		}

		$mainDirection = mb_strtoupper((string)reset($order)) === 'DESC' ? 'DESC' : 'ASC';
		$order['ID'] = $mainDirection;

		return $order;
	}

	/**
	 * Moves a request for a page past the last one to the last page. Record count has to be set.
	 * @return bool Whether the current page has been changed.
	 */
	private function pinNavigationToLastPage(PageNavigation $nav): bool
	{
		$lastPage = max($nav->getPageCount(), 1);
		if ($nav->getCurrentPage() <= $lastPage)
		{
			return false;
		}

		$nav->setCurrentPage($lastPage);

		return true;
	}

	private function filterB24Feature($feature, $js, $skip = false)
	{
		return Bitrix24Manager::filterJsAction($feature, $js, $skip);
	}

	protected function getGroupActions(array $configuration = [])
	{
		$snippet = new \Bitrix\Main\Grid\Panel\Snippet();

		$deleteButton = [
			'ICON' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_remove.svg',
			'TYPE' => Grid\Panel\Types::BUTTON,
			'NAME' => Loc::getMessage('DISK_FOLDER_LIST_ACT_MARK_DELETED'),
			'TEXT' => Loc::getMessage('DISK_FOLDER_LIST_ACT_MARK_DELETED'),
			'VALUE' => 'delete',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmDeleteGroup()",
						],
					],
				],
			],
		];
		$destroyLink = [
			'ICON' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_remove.svg',
			'NAME' => Loc::getMessage('DISK_TRASHCAN_ACT_DESTROY'),
			'TEXT' => Loc::getMessage('DISK_TRASHCAN_ACT_DESTROY'),
			'TYPE' => Grid\Panel\Types::BUTTON,
			'VALUE' => 'destroy',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmDestroyGroup()",
						],
					],
				],
			],
		];
		$restoreLink = [
			"TYPE" => Grid\Panel\Types::BUTTON,
			'NAME' => Loc::getMessage('DISK_TRASHCAN_ACT_RESTORE'),
			'TEXT' => Loc::getMessage('DISK_TRASHCAN_ACT_RESTORE'),
			'VALUE' => 'restore',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'CONFIRM' => true,
					'CONFIRM_APPLY_BUTTON' => Loc::getMessage('DISK_TRASHCAN_ACT_RESTORE'),
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].processGridGroupActionRestore()",
						],
					],
				],
			],
		];

		$copyButton = [
			'ICON' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_copy.svg',
			'TYPE' => Grid\Panel\Types::BUTTON,
			'NAME' => Loc::getMessage('DISK_FOLDER_LIST_ACT_COPY'),
			'TEXT' => Loc::getMessage('DISK_FOLDER_LIST_ACT_COPY'),
			'VALUE' => 'copy',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmCopyGroup()",
						],
					],
				],
			],
		];
		$moveButton = [
			'ICON' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_move.svg',
			'TYPE' => Grid\Panel\Types::BUTTON,
			'NAME' => Loc::getMessage('DISK_FOLDER_LIST_ACT_MOVE'),
			'TEXT' => Loc::getMessage('DISK_FOLDER_LIST_ACT_MOVE'),
			'VALUE' => 'move',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].openConfirmMoveGroup()",
						],
					],
				],
			],
		];
		//
		$downloadButton = [
			'ID' => 'disk-folder-list-group-download-button',
			'ICON' => '/bitrix/js/ui/actionpanel/images/ui_icon_actionpanel_download.svg',
			'TYPE' => Grid\Panel\Types::BUTTON,
			'NAME' => Loc::getMessage('DISK_FOLDER_LIST_ACT_DOWNLOAD'),
			'TEXT' => Loc::getMessage('DISK_FOLDER_LIST_ACT_DOWNLOAD'),
			'VALUE' => 'download',
			'ONCHANGE' => [
				[
					'ACTION' => Grid\Panel\Actions::CALLBACK,
					'DATA' => [
						[
							'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].downloadGroup()",
						],
					],
				],
			],
		];

		if ($this->isTrashMode())
		{
			$buttons = [
				$restoreLink,
				$this->isViewByUnifiedLink ? null : $destroyLink,
			];
		}
		else
		{
			$buttons = [
				ZipNginx\Configuration::isEnabled() ? $downloadButton : null,
				$copyButton,
				$configuration['delete'] ? $moveButton : null,
				$configuration['edit'] ? $snippet->getEditAction() : null,
				...$this->getFavoriteGroupActions(),
				$configuration['delete'] ? $deleteButton : null,
			];
		}

		return [
			'GROUPS' => [
				[
					'ITEMS' => array_values(array_filter($buttons)),
				],
			],
		];
	}

	/**
	 * Both actions are offered for any selection: a selection may mix favorites and plain objects.
	 */
	private function getFavoriteGroupActions(): array
	{
		if (!$this->isFavoritesEnabled())
		{
			return [];
		}

		$actions = [];
		foreach ([
			'favoriteAdd' => ['DISK_FOLDER_LIST_ACT_FAVORITE_ADD', 'addSelectedToFavorites'],
			'favoriteRemove' => ['DISK_FOLDER_LIST_ACT_FAVORITE_REMOVE', 'removeSelectedFromFavorites'],
		] as $value => [$phraseCode, $jsMethod])
		{
			$actions[] = [
				'TYPE' => Grid\Panel\Types::BUTTON,
				'NAME' => Loc::getMessage($phraseCode),
				'TEXT' => Loc::getMessage($phraseCode),
				'VALUE' => $value,
				'ONCHANGE' => [
					[
						'ACTION' => Grid\Panel\Actions::CALLBACK,
						'DATA' => [
							[
								'JS' => "BX.Disk['FolderListClass_{$this->componentId}'].{$jsMethod}()",
							],
						],
					],
				],
			];
		}

		return $actions;
	}

	/**
	 * The favorites belong to the main interface of Disk. A unified link opens its folder without the rights check
	 * of the list, while a mark is answered by the general rights and the favorites span the whole storage.
	 */
	private function isFavoritesEnabled(): bool
	{
		return !$this->isTrashMode() && !$this->isViewByUnifiedLink && Feature::isEnabled(Favorites::class);
	}

	/**
	 * @param array $objectIds ids of the objects of the page
	 * @return array<int, int>|null ids marked by the current user as keys, null when the list has no favorites
	 */
	private function loadFavoriteObjectIds(array $objectIds): ?array
	{
		if (!$this->isFavoritesEnabled())
		{
			return null;
		}

		if (!$objectIds)
		{
			return [];
		}

		$markedIds = ServiceLocator::getInstance()->get(FavoriteProvider::class)->getMarkedIds(
			(int)$this->getUser()->getId(),
			array_map('intval', $objectIds),
		);

		return array_flip($markedIds);
	}

	/**
	 * The favorites data of the page. A full load of the list outside the trashcan counts as an entry into Disk
	 * for the onboarding of the favorites.
	 */
	private function buildFavoritesResult(): array
	{
		$isEnabled = $this->isFavoritesEnabled();
		$showOnboarding = false;
		if ($isEnabled && !Grid\Context::isInternalRequest() && !$this->request->isAjaxRequest())
		{
			$userId = (int)$this->getUser()->getId();
			$onboardingService = ServiceLocator::getInstance()->get(FavoriteOnboardingService::class);
			$onboardingService->registerEntry($userId, new Date());
			$showOnboarding = $onboardingService->shouldShow($userId);
		}

		if ($isEnabled && $this->isFavoriteLoadError)
		{
			Application::getInstance()->getContext()->getResponse()->addHeader(self::FAVORITES_LOAD_ERROR_HEADER, 'Y');
		}

		return [
			'enabled' => $isEnabled,
			'filterActive' => $isEnabled && $this->favoriteFilterValue === Ui\FolderListFilter::FAVORITE_YES,
			'loadError' => $isEnabled && $this->isFavoriteLoadError,
			'storageId' => (int)$this->storage->getId(),
			'showOnboarding' => $showOnboarding,
		];
	}

	/**
	 * Loads in a batch what the rows of the page read: the originals of links and the stored files.
	 *
	 * @param array<array{0: array, 1: BaseObject}> $pageRows Rows of the page with their models.
	 */
	protected function preloadRowData(array $pageRows): void
	{
		$objects = [];
		$records = [];
		$versionedFileIds = [];
		$knownOriginals = [];
		foreach ($pageRows as [$row, $object])
		{
			$objects[] = $object;
			$original = $this->getJoinedOriginal($row, $object);
			if ($original !== null)
			{
				$knownOriginals[(int)$original->getId()] = $original;
			}

			$record = StoredFileRecordLoader::fromListingRow($row);
			if ($record !== null)
			{
				$records[(int)$row['FILE_ID']] = $record;
			}
			elseif (StoredFileRecordLoader::hasVersionInListingRow($row))
			{
				$versionedFileIds[] = (int)$row['FILE_ID'];
			}
		}

		(new FolderListRowPreloader())->preload($objects, $records, $versionedFileIds, $knownOriginals);
	}

	private function getJoinedOriginal(array $row, BaseObject $object): ?BaseObject
	{
		$expectedType = match (true)
		{
			$object instanceof FileLink => ObjectTable::TYPE_FILE,
			$object instanceof FolderLink => ObjectTable::TYPE_FOLDER,
			default => null,
		};
		if ($expectedType === null)
		{
			return null;
		}

		// The page hydrates REAL_OBJECT from a full join. Do not lazy-load absent or mismatched relations.
		foreach (['ID', 'TYPE', 'NAME', 'FILE_ID', 'SIZE'] as $field)
		{
			if (!array_key_exists('REAL_OBJECTREF_' . $field, $row))
			{
				return null;
			}
		}

		$originalId = (int)$object->getRealObjectId();
		if ($originalId <= 0 || (int)$row['REAL_OBJECTREF_ID'] !== $originalId
			|| (int)$row['REAL_OBJECTREF_TYPE'] !== $expectedType)
		{
			return null;
		}

		$original = $object->getRealObject();

		return $original !== null && (int)$original->getId() === $originalId ? $original : null;
	}

	/**
	 * Tells whether the viewer attributes of a row without its own stored file (a link) are built from the
	 * record the model already holds instead of a new read of b_file.
	 */
	protected function useStoredFileForAttributes(): bool
	{
		return true;
	}

	/**
	 * The rows of the grid and of the search open Markdown on a page of its own; the trashcan keeps the
	 * viewer, as a deleted file has no page to open.
	 */
	private function buildItemAttributes(File $file, Uri $sourceUri, array $possibleFileData = [])
	{
		if (!isset($possibleFileData['CONTENT_TYPE']) && $this->useStoredFileForAttributes())
		{
			$storedFile = $file->getFile();
			if (isset($storedFile['ID'], $storedFile['CONTENT_TYPE']))
			{
				$possibleFileData = $storedFile;
			}
		}

		if (isset($possibleFileData['ID'], $possibleFileData['CONTENT_TYPE']))
		{
			$possibleFileData[FileAttributes::KEY_FILE_OBJECT] = $file;

			return FileAttributes::buildByFileData($possibleFileData, $sourceUri)
				->setObjectId($file->getId())
				->setMarkdownTabAllowed(!$this->isTrashMode())
				->usePasswordProtectedStub()
			;
		}

		return FileAttributes::tryBuildByFileId($file->getFileId(), $sourceUri, $file)
			->setObjectId($file->getId())
			->setMarkdownTabAllowed(!$this->isTrashMode())
			->usePasswordProtectedStub()
		;
	}

	private function addEditActionToViewerAttributes(FileAttributes $attr, File $file, ?string $uls = null): void
	{
		$documentName = \CUtil::JSEscape($file->getName());
		$items = [];

		if (DocumentHandler::isEditable($file->getExtension()))
		{
			$objectUlsJs = CUtil::JSEscape($uls ?? '');
			$objectId = $file->getId();

			foreach ($this->getDocumentHandlersForEditingFile() as $handlerData)
			{
				$items[] = [
					'text' => $handlerData['name'],
					'onclick' => "BX.Disk.Viewer.Actions.runActionEdit({name: '" . CUtil::JSEscape($documentName) . "', objectId: {$objectId}, serviceCode: '{$handlerData['code']}', uls: '{$objectUlsJs}'})",
				];
			}
		}

		$attr->addAction(
			[
				'type' => 'edit',
				'buttonIconClass' => ' ',
				'action' => 'BX.Disk.Viewer.Actions.runActionDefaultEdit',
				'params' => [
					'objectId' => $file->getId(),
					'name' => $documentName,
					'dependsOnService' => $items ? null : LocalDocumentController::getCode(),
					'uls' => $uls,
				],
				'items' => $items,
			],
		);
	}

	private function getListingPage(BaseObject $object, $relativePath = null)
	{
		if ($this->isTrashMode())
		{
			if ($relativePath)
			{
				return rtrim(CComponentEngine::makePathFromTemplate($this->arParams['PATH_TO_TRASHCAN_LIST'], [
					'TRASH_PATH' => $relativePath,
				]), '/');
			}

			return $this->getUrlManager()->getPathInTrashcanListing($object);
		}

		if ($relativePath)
		{
			return rtrim(CComponentEngine::makePathFromTemplate($this->arParams['PATH_TO_FOLDER_LIST'], [
				'PATH' => $relativePath,
			]), '/');
		}

		if (!$object->getParent())
		{
			return '';
		}

		return $this->getUrlManager()->getPathFolderList($object->getParent());
	}

	private function getDetailFilePage(File $file, $relativePath = null)
	{
		if ($this->isTrashMode())
		{
			if ($relativePath)
			{
				return CComponentEngine::makePathFromTemplate($this->arParams['PATH_TO_TRASHCAN_FILE_VIEW'], [
					'FILE_ID' => $file->getId(),
					'TRASH_FILE_PATH' => ltrim($relativePath . '/' . $file->getOriginalName(), '/'),
				]);

			}

			return $this->getUrlManager()->getPathTrashcanFileDetail($file);
		}

		if ($relativePath)
		{
			return CComponentEngine::makePathFromTemplate($this->arParams['PATH_TO_FILE_VIEW'], [
				'FILE_ID' => $file->getId(),
				'FILE_PATH' => ltrim($relativePath . '/' . $file->getName(), '/'),
			]);

		}

		return $this->getUrlManager()->getPathFileDetail($file);
	}

	private function isShowFromDifferentLevels(array $filter = [])
	{
		return !empty($filter['PATH_CHILD.PARENT_ID']);
	}

	private function buildWithByVisibleColumns(array $visibleColumns)
	{
		return array_intersect_key(
			$visibleColumns,
			[
				'CREATE_USER' => true,
				'UPDATE_USER' => true,
				'DELETE_USER' => true,
			],
		);
	}

	private function modifyByFilter(array $parameters)
	{
		$filterOptions = new Options($this->gridOptions->getGridId());
		if ($this->request->getPost('resetFilter') || $this->request->get('resetFilter'))
		{
			$filterOptions->reset();
		}

		$filterData = $filterOptions->getFilter();

		$filter = [];
		if ($this->isTrashMode())
		{
			//shown trash can root
			if ($this->arParams['RELATIVE_PATH'] == '/')
			{
				$filter['DELETED_TYPE'] = ObjectTable::DELETED_TYPE_ROOT;
				$filter['PATH_CHILD.PARENT_ID'] = $this->folder->getRealObjectId();
				$filter['!PATH_CHILD.OBJECT_ID'] = $this->folder->getRealObjectId();
			}
			else
			{
				$filter['PARENT_ID'] = $this->folder->getId();
				$filter['DELETED_TYPE'] = ObjectTable::DELETED_TYPE_CHILD;
			}

			$ttl = Configuration::getTrashCanTtl();
			if ($ttl !== -1)
			{
				$filter['>DELETE_TIME'] = DateTime::createFromTimestamp(time() - $ttl * 86400);
			}

			if ($this->isViewByUnifiedLink)
			{
				$filter['DELETED_BY'] = CurrentUser::get()->getId();
			}
		}
		else
		{
			$filter = [
				'PARENT_ID' => $this->folder->getRealObjectId(),
				'DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
			];
		}

		$fulltextContent = null;
		if (array_key_exists('FIND', $filterData) && !empty($filterData['FIND']))
		{
			$fulltextContent = \Bitrix\Disk\Search\FullTextBuilder::create()
				->addText(trim($filterData['FIND']))
				->getSearchValue()
			;
		}

		if (
			!array_key_exists('FILTER_APPLIED', $filterData)
			|| $filterData['FILTER_APPLIED'] != true
		)
		{
			$parameters['filter'] = array_merge($parameters['filter'] ?? [], $filter);

			return $parameters;
		}

		if ($this->isTrashMode())
		{
			unset($filter['DELETED_TYPE'], $filter['PARENT_ID']);
			$filter['!=DELETED_TYPE'] = ObjectTable::DELETED_TYPE_NONE;
		}

		//when we are searching we use only this way to sort data
		$parameters['order'] = $this->gridOptions->getDefaultSorting();

		if ($fulltextContent && Content::canUseFulltextSearch($fulltextContent))
		{
			if (HeadIndex::isReady() && empty($filterData['SEARCH_BY_CONTENT']))
			{
				$filter["*HEAD_INDEX.SEARCH_INDEX"] = $fulltextContent;
			}
			elseif (
				!empty($filterData['SEARCH_BY_CONTENT'])
				&& Configuration::allowUseExtendedFullText()
				&& ExtendedIndex::isReady()
			)
			{
				$filter[] = (new SearchFilterBuilder())->buildExtendedIndexFilter(
					trim($filterData['FIND']),
					$fulltextContent,
				);
			}
			elseif (
				(!empty($filterData['SEARCH_BY_CONTENT']) || !HeadIndex::isReady())
				&& BaseObjectIndex::isReady()
			)
			{
				$filter["*SEARCH_INDEX"] = $fulltextContent;
			}
		}

		$this->favoriteFilterValue = $this->readFavoriteFilterValue($filterData);

		if (!empty($filterData['SEARCH_IN_CURRENT_FOLDER']))
		{
			$filter['PARENT_ID'] = $this->folder->getRealObjectId();
		}
		else
		{
			// the favorites of the storage are searched for from its root, whatever folder is open
			$subtreeRootId = $this->favoriteFilterValue === Ui\FolderListFilter::FAVORITE_YES
				? (int)$this->storage->getRootObjectId()
				: $this->folder->getRealObjectId()
			;
			$filter['PATH_CHILD.PARENT_ID'] = $subtreeRootId;
			$filter['!PATH_CHILD.OBJECT_ID'] = $subtreeRootId;

			unset($filter['PARENT_ID']);
		}

		if (!empty($filterData['NAME']))
		{
			$filter['%=NAME'] = str_replace('%', '', $filterData['NAME']) . '%';
		}

		if (!empty($filterData['CREATED_BY']))
		{
			$filter['CREATED_BY'] = (int)$filterData['CREATED_BY'];
		}

		if (!empty($filterData['ID_from']))
		{
			$filter['>=ID'] = (int)$filterData['ID_from'];
		}
		if (!empty($filterData['ID_to']))
		{
			$filter['<=ID'] = (int)$filterData['ID_to'];
		}

		if (!empty($filterData['CREATE_TIME_from']))
		{
			try
			{
				$filter['>=CREATE_TIME'] = new DateTime($filterData['CREATE_TIME_from']);
			}
			catch (Exception)
			{}
		}

		if (!empty($filterData['CREATE_TIME_to']))
		{
			try
			{
				$filter['<=CREATE_TIME'] = new DateTime($filterData['CREATE_TIME_to']);
			}
			catch (Exception)
			{}
		}

		if (!empty($filterData['UPDATE_TIME_from']))
		{
			try
			{
				$filter['>=UPDATE_TIME'] = new DateTime($filterData['UPDATE_TIME_from']);
			}
			catch (Exception)
			{}
		}

		if (!empty($filterData['UPDATE_TIME_to']))
		{
			try
			{
				$filter['<=UPDATE_TIME'] = new DateTime($filterData['UPDATE_TIME_to']);
			}
			catch (Exception $e)
			{}
		}

		if (!empty($filterData['DELETE_TIME_from']))
		{
			try
			{
				$filter['>=DELETE_TIME'] = new DateTime($filterData['DELETE_TIME_from']);
			}
			catch (Exception)
			{}
		}

		if (!empty($filterData['DELETE_TIME_to']))
		{
			try
			{
				$filter['<=DELETE_TIME'] = new DateTime($filterData['DELETE_TIME_to']);
			}
			catch (Exception)
			{}
		}

		if (!empty($filterData['WITH_EXTERNAL_LINK']))
		{
			$filter[ExternalLinkTable::className() . ':OBJECT.CREATED_BY'] = $this->getUser()->getId();
			$filter[ExternalLinkTable::className() . ':OBJECT.IS_EXPIRED'] = 0;
			$filter[ExternalLinkTable::className() . ':OBJECT.TYPE'] = ExternalLink::TYPE_MANUAL;
		}

		if (!empty($filterData['SHARED']))
		{
			if ($filterData['SHARED'] == self::FILTER_SHARED_TO_ME)
			{
				$filter[SharingTable::className() . ':LINK_OBJECT.LINK_STORAGE_ID'] = $this->storage->getId();
				$filter['=' . SharingTable::className() . ':LINK_OBJECT.TO_ENTITY'] = Sharing::CODE_USER . $this->getUser()->getId();
				$filter['!=' . SharingTable::className() . ':LINK_OBJECT.FROM_ENTITY'] = Sharing::CODE_USER . $this->getUser()->getId();
			}
			if ($filterData['SHARED'] == self::FILTER_SHARED_FROM_ME)
			{
				$fromEntity = Application::getConnection()->getSqlHelper()->forSql(Sharing::CODE_USER . $this->getUser()->getId());
				$parameters['runtime'][] = new ExpressionField(
					'HAS_SHARING',
					'CASE WHEN EXISTS (
							SELECT 1 FROM b_disk_sharing s
							WHERE s.REAL_OBJECT_ID = %1$s AND s.REAL_STORAGE_ID = %2$s AND
							s.STATUS = ' . SharingTable::STATUS_IS_APPROVED . ' AND s.FROM_ENTITY = "' . $fromEntity . '"
						)
					THEN 1 ELSE 0 END',
					['REAL_OBJECT_ID', 'STORAGE_ID'],
					['data_type' => 'boolean'],
				);

				$filter['HAS_SHARING'] = 1;
			}
		}

		if (!$this->isTrashMode())
		{
			// a filter saved before the field appeared has no key at all, which means no file type restriction
			$rawFileTypeFilters = array_key_exists(Ui\FolderListFilter::FILE_TYPE_FIELD_ID, $filterData)
				? $filterData[Ui\FolderListFilter::FILE_TYPE_FIELD_ID]
				: []
			;

			$this->fileTypePageCollector = Ui\FolderListFileTypePageCollector::createFromFilterValue(
				$rawFileTypeFilters,
			);
			$filter = array_merge($filter, $this->fileTypePageCollector->getObjectQueryFilter());
		}

		$parameters['filter'] = array_merge($parameters['filter'] ?? [], $filter);

		if ($this->favoriteFilterValue !== null)
		{
			$parameters = ServiceLocator::getInstance()->get(FavoriteProvider::class)->applyListFilter(
				$parameters,
				(int)$this->getUser()->getId(),
				$this->favoriteFilterValue === Ui\FolderListFilter::FAVORITE_YES,
			);
		}

		return $parameters;
	}

	private function readFavoriteFilterValue(array $filterData): ?string
	{
		// a unified link opens its folder without the rights check, while the favorites span the whole storage
		if (!$this->isFavoritesEnabled() || $this->isViewByUnifiedLink)
		{
			return null;
		}

		$value = $filterData[Ui\FolderListFilter::FAVORITE_FIELD_ID] ?? null;

		return in_array($value, [Ui\FolderListFilter::FAVORITE_YES, Ui\FolderListFilter::FAVORITE_NO], true)
			? $value
			: null
		;
	}

	private function getUserShareObjectIds(array $objectIds): array
	{
		$sharedObjectIds = [];
		foreach (SharingTable::getList([
			'select' => ['REAL_OBJECT_ID', 'TO_ENTITY', 'FROM_ENTITY'],
			'filter' => [
				[
					'LOGIC' => 'OR',
					'=TO_ENTITY' => Sharing::CODE_USER . $this->getUser()->getId(),
					'=FROM_ENTITY' => Sharing::CODE_USER . $this->getUser()->getId(),
				],
				'!=STATUS' => SharingTable::STATUS_IS_DECLINED,
				'REAL_STORAGE_ID' => $this->folder->getStorageId(),
				'@REAL_OBJECT_ID' => $objectIds,
			],
		])->fetchAll() as $row)
		{
			$sharedObjectIds[$row['REAL_OBJECT_ID']] = $row;
		}
		unset($row);

		return $sharedObjectIds;
	}

	private function appendToResultAutoloadTemplateBizProc(): void
	{
		$this->arResult['WORKFLOW_TEMPLATES'] = [];
		$this->arResult['BIZPROC_PARAMETERS'] = false;

		$hasWebDavTemplatesWithParams = false;
		$hasDiskTemplatesWithParams = false;

		$storageId = $this->storage->getId();
		$documentData = [
			'DISK' => ['DOCUMENT_TYPE' => \Bitrix\Disk\BizProcDocument::generateDocumentComplexType($storageId)],
			'WEBDAV' => ['DOCUMENT_TYPE' => \Bitrix\Disk\BizProcDocumentCompatible::generateDocumentComplexType($storageId)],
		];

		foreach ($documentData as $nameModule => $data)
		{
			$workflowTemplateObject = CBPWorkflowTemplateLoader::getList(
				[],
				[
					'DOCUMENT_TYPE' => $data['DOCUMENT_TYPE'],
					'AUTO_EXECUTE' => CBPDocumentEventType::Create,
					'ACTIVE' => "Y",
					'!PARAMETERS' => null,
				],
				false,
				false,
				['ID', 'NAME', 'DESCRIPTION', 'PARAMETERS'],
			);
			while ($workflowTemplate = $workflowTemplateObject->getNext())
			{
				if (!empty($workflowTemplate['PARAMETERS']))
				{
					$this->arResult['BIZPROC_PARAMETERS'] = true;
					$this->arResult['WORKFLOW_TEMPLATES'][$workflowTemplate['ID']]['PARAMETERS'] = $workflowTemplate['PARAMETERS'];

					if ($nameModule === 'DISK')
					{
						$hasDiskTemplatesWithParams = true;
					}

					if ($nameModule === 'WEBDAV')
					{
						$hasWebDavTemplatesWithParams = true;
					}
				}
				$this->arResult['WORKFLOW_TEMPLATES'][$workflowTemplate['ID']]['ID'] = $workflowTemplate['ID'];
				$this->arResult['WORKFLOW_TEMPLATES'][$workflowTemplate['ID']]['NAME'] = $workflowTemplate['NAME'];
			}
		}

		// Cancel rendering of BP template parameters
		if (
			defined('CBPRuntime::ACTIVITY_API_VERSION')
			&& \CBPRuntime::ACTIVITY_API_VERSION >= 2
			&& !$hasWebDavTemplatesWithParams
			&& $hasDiskTemplatesWithParams
		)
		{
			$this->arResult['BIZPROC_PARAMETERS'] = false;
			$this->arResult['WORKFLOW_TEMPLATES'] = [];
		}
	}

	private function getTemplateBizProc($documentData)
	{
		$temporary = [];
		foreach ($documentData as $nameModule => $data)
		{
			$res = CBPWorkflowTemplateLoader::getList(
				[],
				['DOCUMENT_TYPE' => $data['DOCUMENT_TYPE']],
				false,
				false,
				["ID", "NAME", 'DOCUMENT_TYPE', 'ENTITY', 'PARAMETERS'],
			);
			while ($workflowTemplate = $res->getNext())
			{
				if ($nameModule == 'DISK')
				{
					$old = '';
					$templateName = $workflowTemplate["NAME"];
				}
				else
				{
					$old = '&old=1';
					$templateName = $workflowTemplate["NAME"] . " " . Loc::getMessage('DISK_FOLDER_LIST_ACT_BIZPROC_OLD_TEMPLATE');
				}
				$url = $this->arParams['PATH_TO_DISK_START_BIZPROC'];
				$url .= "?back_url=" . urlencode($this->application->getCurPageParam());
				$url .= (mb_strpos($url, "?") === false ? "?" : "&") . "workflow_template_id=" . $workflowTemplate["ID"] . $old . '&' . bitrix_sessid_get();
				$temporary[$workflowTemplate["ID"]] = $workflowTemplate;
				$temporary[$workflowTemplate["ID"]]['NAME'] = $templateName;
				$temporary[$workflowTemplate["ID"]]['URL'] = $url;
			}
		}

		return $temporary;
	}

	private function getBizProcData(
		File $object,
		SecurityContext $securityContext,
		array $actions,
		array $columnsBizProc,
		array $bizprocIcon,
		array $exportData,
		string $rowId,
		bool $menuOnly = false,
	)
	{
		$storageId = $this->storage->getId();
		$fileId = $object->getId();

		$webDavDocumentType = \Bitrix\Disk\BizProcDocumentCompatible::generateDocumentComplexType($storageId);

		$documentData = [
			'DISK' => [
				'DOCUMENT_TYPE' => \Bitrix\Disk\BizProcDocument::generateDocumentComplexType($storageId),
				'DOCUMENT_ID' => \Bitrix\Disk\BizProcDocument::getDocumentComplexId($fileId),
			],
			'WEBDAV' => [
				'DOCUMENT_TYPE' => $webDavDocumentType,
				'DOCUMENT_ID' => \Bitrix\Disk\BizProcDocumentCompatible::getDocumentComplexId($fileId),
			],
		];

		$isBpStarterExists = Loader::includeModule('bizproc') && class_exists(\Bitrix\Bizproc\Starter\Starter::class);
		if ($isBpStarterExists)
		{
			if ($object->canStartBizProc($securityContext) || $this->hasManualStartRightOnStorage())
			{
				$actions[] = $this->getStartBPActionForMenu($documentData, $rowId);
			}
		}
		else
		{
			if ($this->templateBizProc === null)
			{
				$this->templateBizProc = $this->getTemplateBizProc($documentData);
			}

			$listBpTemplates = [];
			foreach ($this->templateBizProc as $idTemplate => $valueTemplate)
			{
				$params = \Bitrix\Main\Web\Json::encode(
					[
						'moduleId' => $valueTemplate['DOCUMENT_TYPE'][0],
						'entity' => $valueTemplate['DOCUMENT_TYPE'][1],
						'documentType' => $valueTemplate['DOCUMENT_TYPE'][2],
						'documentId' => $object->getId(),
						'templateId' => $idTemplate,
						'templateName' => $valueTemplate['NAME'],
						'hasParameters' => !empty($valueTemplate['PARAMETERS']),
					],
				);

				$listBpTemplates[] = [
					'text' => $valueTemplate['NAME'],
					'onclick' => "BX.Bizproc.Starter.singleStart({$params}, function(){ BX.Disk.showModalWithStatusAction({status: 'success'}); });",
				];
			}

			if (
				!empty($listBpTemplates)
				&& ($object->canStartBizProc($securityContext) || $this->hasManualStartRightOnStorage())
			)
			{
				$actions[] = [
					'className' => 'disk-folder-list-context-menu-item',
					'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_START_BIZPROC'),
					'dataset' => ['preventCloseContextMenu' => true],
					'items' => $listBpTemplates,
				];
			}
		}

		// the tile shows only the start menu item, workflow states are not rendered there
		if ($menuOnly)
		{
			return [$actions, $columnsBizProc, $bizprocIcon];
		}

		$webdavFileId = $object->getXmlId();
		if (!empty($webdavFileId))
		{
			if (Loader::includeModule("iblock"))
			{
				if ($this->storage->getProxyType() instanceof ProxyType\Group)
				{
					$iblock = CIBlockElement::getList([], ["ID" => $webdavFileId, 'SHOW_NEW' => 'Y'], false, false, ['ID', 'IBLOCK_ID'])->fetch();
					$entity = 'CIBlockDocumentWebdavSocnet';
				}
				else
				{
					$iblock = CIBlockElement::getList([], ["ID" => $webdavFileId, 'SHOW_NEW' => 'Y'], false, false, ['ID', 'IBLOCK_ID'])->fetch();
					$entity = 'CIBlockDocumentWebdav';
				}
				if (!empty($iblock))
				{
					$documentData['OLD_FILE'] = [
						'DOCUMENT_TYPE' => ['webdav', $entity, "iblock_" . $iblock['IBLOCK_ID']],
						'DOCUMENT_ID'   => ['webdav', $entity, $iblock['ID']],
					];
				}
			}
		}

		foreach ($documentData as $nameModuleId => $data)
		{
			$temporary[$nameModuleId] = CBPDocument::getDocumentStates($data['DOCUMENT_TYPE'], $data['DOCUMENT_ID']);
		}
		if (isset($temporary['OLD_FILE']))
		{
			$documentStates = array_merge($temporary['DISK'], $temporary['WEBDAV'], $temporary['OLD_FILE']);
		}
		else
		{
			$documentStates = array_merge($temporary['DISK'], $temporary['WEBDAV']);
		}
		foreach ($documentStates as $key => $documentState)
		{
			if (empty($documentState['ID']))
			{
				unset($documentStates[$key]);
			}
		}
		$columnsBizProc['BIZPROC'] = "";
		$bizprocIcon['BIZPROC'] = "";
		if (!empty($documentStates))
		{
			if (count($documentStates) == 1)
			{
				$documentState = reset($documentStates);
				if ($documentState['WORKFLOW_STATUS'] > 0 || empty($documentState['WORKFLOW_STATUS']))
				{
					$tasksWorkflow = CBPDocument::getUserTasksForWorkflow($this->getUser()->GetID(), $documentState["ID"]);
					$columnsBizProc["BIZPROC"]
						= '<div class="bizproc-item-title">' . htmlspecialcharsbx($documentState["TEMPLATE_NAME"]) . ': '
						. '<span class="bizproc-item-title bizproc-state-title" style="">'
						. '<a href="' . $exportData["OPEN_URL"] . '?action=showBp">'
						. ($documentState["STATE_TITLE"] <> '' ? htmlspecialcharsbx($documentState["STATE_TITLE"]) : htmlspecialcharsbx($documentState["STATE_NAME"]))
						. '</a>'
						. '</span>'
						. '</div>';
					$columnsBizProc['BIZPROC'] = str_replace("'", "\"", $columnsBizProc['BIZPROC']);

					$bizprocIcon["BIZPROC"] = "<div class=\"element-bizproc-status bizproc-statuses "
						. (!($documentState["ID"] == '' || $documentState["WORKFLOW_STATUS"] == '')
							? 'bizproc-status-' . (empty($tasksWorkflow) ? "inprogress" : "attention") : '')
						. "\" onmouseover='BX.hint(this, \"" . addslashes($columnsBizProc["BIZPROC"]) . "\")'></div>";

					if (!empty($tasksWorkflow))
					{
						$tmp = [];
						foreach ($tasksWorkflow as $val)
						{
							$url = CComponentEngine::makePathFromTemplate($this->arParams["PATH_TO_DISK_TASK"], ["ID" => $val["ID"]]);
							$url .= "?back_url=" . urlencode($this->application->getCurPageParam());
							$tmp[] = '<a href="' . $url . '">' . $val["NAME"] . '</a>';
						}
						$columnsBizProc["BIZPROC"] .= '<div class="bizproc-tasks">' . implode(", ", $tmp) . '</div>';

						return [$actions, $columnsBizProc, $bizprocIcon];
					}

					return [$actions, $columnsBizProc, $bizprocIcon];
				}

				return [$actions, $columnsBizProc, $bizprocIcon];
			}
			else
			{
				$tasks = [];
				$inprogress = false;
				foreach ($documentStates as $key => $documentState)
				{
					if ($documentState['WORKFLOW_STATUS'] > 0 || empty($documentState['WORKFLOW_STATUS']))
					{
						$tasksWorkflow = CBPDocument::getUserTasksForWorkflow($this->getUser()->GetID(), $documentState["ID"]);
						if (!$inprogress)
							$inprogress = ($documentState['ID'] <> '' && $documentState['WORKFLOW_STATUS'] <> '');
						if (!empty($tasksWorkflow))
						{
							foreach ($tasksWorkflow as $val)
							{
								$tasks[] = $val;
							}
						}
					}
				}

				$columnsBizProc["BIZPROC"]
					= '<span class="bizproc-item-title">'
					. Loc::getMessage("DISK_FOLDER_LIST_GRID_BIZPROC") . ': <a href="' . $exportData["OPEN_URL"] . '?action=showBp" title="'
					. Loc::getMessage("DISK_FOLDER_LIST_GRID_BIZPROC_TITLE") . '">' . count($documentStates) . '</a></span>'
					. (!empty($tasks)
						? '<br /><span class="bizproc-item-title">'
						. Loc::getMessage("DISK_FOLDER_LIST_GRID_BIZPROC_TASKS") . ': <a href="' . $this->arParams["PATH_TO_DISK_TASK_LIST"] . '" title="'
						. Loc::getMessage("DISK_FOLDER_LIST_GRID_BIZPROC_TASKS_TITLE") . '">' . count($tasks) . '</a></span>' : '');
				$bizprocIcon["BIZPROC"] = "<div class=\"element-bizproc-status bizproc-statuses "
					. ($inprogress ? ' bizproc-status-' . (empty($tasks) ? "inprogress" : "attention") : '')
					. "\" onmouseover='BX.hint(this, \"" . addslashes($columnsBizProc['BIZPROC']) . "\")'></div>";

				return [$actions, $columnsBizProc, $bizprocIcon];
			}
		}

		return [$actions, $columnsBizProc, $bizprocIcon];
	}

	private function hasManualStartRightOnStorage(): bool
	{
		if ($this->hasManualStartRightOnStorage === null)
		{
			$this->hasManualStartRightOnStorage =
				Loader::includeModule('bizproc')
				&& method_exists(ManualStartPolicyService::class, 'hasAnyManualStartRight')
				&& (new ManualStartPolicyService())->hasAnyManualStartRight(
					(int)$this->getUser()->getId(),
					\Bitrix\Disk\BizProcDocument::generateDocumentComplexType($this->storage->getId()),
					ManualStartContext::webEntry(Driver::INTERNAL_MODULE_ID, ManualStartSurface::DiskFile),
				)
			;
		}

		return $this->hasManualStartRightOnStorage;
	}

	private function getStartBPActionForMenu(array $documentData, string $rowId): array
	{
		$diskParams = \Bitrix\Main\Web\Json::encode([
			'documentType' => CBPDocument::signDocumentType($documentData['DISK']['DOCUMENT_TYPE']),
			'documentId' => CBPDocument::signDocumentType($documentData['DISK']['DOCUMENT_ID']),
			'gridId' => $this->gridOptions->getGridId(),
			'rowId' => $rowId,
		]);

		$filter = ['DOCUMENT_TYPE' => $documentData['WEBDAV']['DOCUMENT_TYPE']];
		static $hasWebDavTemplates = null;
		if ($hasWebDavTemplates === null)
		{
			$hasWebDavTemplates = CBPWorkflowTemplateLoader::getList([], $filter, [], false, ['ID']) > 0;
		}

		if ($hasWebDavTemplates)
		{
			$webdavParams = \Bitrix\Main\Web\Json::encode([
				'documentType' => CBPDocument::signDocumentType($documentData['WEBDAV']['DOCUMENT_TYPE']),
				'documentId' => CBPDocument::signDocumentType($documentData['WEBDAV']['DOCUMENT_ID']),
				'gridId' => $this->gridOptions->getGridId(),
				'rowId' => $rowId,
			]);

			$items = [
				[
					'text' => Loc::getMessage('DISK_FOLDER_LIST_BIZPROC_START_NEW_TEMPLATES'),
					'onclick' => "BX.Disk.Folder.List.Bizproc.showTemplates($diskParams)",
				],
				[
					'text' => Loc::getMessage('DISK_FOLDER_LIST_BIZPROC_START_OLD_TEMPLATES'),
					'onclick' => "BX.Disk.Folder.List.Bizproc.showTemplates($webdavParams)",
				],
			];

			return [
				'className' => 'disk-folder-list-context-menu-item',
				'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_START_BIZPROC'),
				'items' => $items,
			];
		}

		return [
			'className' => 'disk-folder-list-context-menu-item',
			'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_START_BIZPROC'),
			'onclick' => "BX.Disk.Folder.List.Bizproc.showTemplates($diskParams)",
		];
	}

	private function getDocumentHandlersForEditingFile()
	{
		$handlers = [];
		foreach ($this->listCloudHandlersForCreatingFile() as $handler)
		{
			$handlers[] = [
				'code' => $handler::getCode(),
				'name' => $handler::getName(),
			];
		}

		return array_merge($handlers, [[
			'code' => LocalDocumentController::getCode(),
			'name' => LocalDocumentController::getName(),
		]]);
	}

	private function getDocumentHandlersForCreatingFile(): array
	{
		$handlers = [];
		foreach ($this->listCloudHandlersForCreatingFile() as $handler)
		{
			$handlers[] = [
				'code' => $handler::getCode(),
				'name' => $handler::getName(),
				'supportsUnifiedLink' => $handler->supportsUnifiedLink(),
			];
		}

		return array_merge($handlers, [[
			'code' => LocalDocumentController::getCode(),
			'name' => LocalDocumentController::getName(),
			'supportsUnifiedLink' => false,
		]]);
	}

	/**
	 * @return DocumentHandler[]
	 */
	private function listCloudHandlersForCreatingFile()
	{
		if (!Configuration::canCreateFileByCloud())
		{
			return [];
		}

		return array_values(Driver::getInstance()->getDocumentHandlersManager()->getHandlersForCreatingFile());
	}

	private function buildPathToDiskVolume()
	{
		$path = null;
		if (!empty($this->arParams["PATH_TO_USER_DISK_VOLUME"]))
		{
			$path = $this->arParams["PATH_TO_USER_DISK_VOLUME"];
		}
		elseif (!empty($this->arParams["PATH_TO_DISK_VOLUME"]))
		{
			$path = $this->arParams["PATH_TO_DISK_VOLUME"];
		}

		$proxyType = $this->storage->getProxyType();
		$isUserStorage = $proxyType instanceof ProxyType\User;
		if ($path && $isUserStorage)
		{
			return CComponentEngine::MakePathFromTemplate(
				$path,
				[
					'ACTION' => '',
					'user_id' => CurrentUser::get()->getId(),
				],
			);
		}

		return '';
	}

	/**
	 * Entry point of the Disk restrictions section for the settings menu: either an address
	 * to open the section, or a limit code to offer the tariff, or nothing at all.
	 *
	 * The administrator is checked the same way the API of the section checks it, so the menu
	 * never offers what the API refuses.
	 *
	 * The section holds a policy for every restriction, and each of them is switched on by a
	 * flag of its own, so the entry answers for the whole set: one applied policy opens the
	 * section, and a tariff standing in the way of one offers the purchase that would open it.
	 * A policy closed by its flag or by the edition brings nothing of its own to the menu.
	 *
	 * @param array<string, RestrictionsAvailabilityState> $states State by the wire value of the policy.
	 */
	private function buildRestrictionsMenuEntry(array $states): ?array
	{
		$path = $this->buildPathToDiskRestrictions();
		if ($path === '' || !CurrentUser::get()->isAdmin())
		{
			return null;
		}

		if (in_array(RestrictionsAvailabilityState::Applied, $states, true))
		{
			return [
				'URL' => $path,
				'LIMIT_CODE' => null,
			];
		}

		if (in_array(RestrictionsAvailabilityState::TariffRestricted, $states, true))
		{
			return [
				'URL' => null,
				'LIMIT_CODE' => Bitrix24Manager::getFeatureRestrictionMap()['disk_restrictions'],
			];
		}

		return null;
	}

	/**
	 * Whether the hint about the employee limits has already been shown to this administrator,
	 * or null where there is nothing for the hint to be about.
	 *
	 * The hint lives on this page, so whether to draw it is decided before the page is drawn and
	 * not by a request of its own on every load. The answer follows the entry of the menu, which
	 * has asked already both who is here and what the portal applies: an administrator offered no
	 * section is offered no hint about it either. The section opens on any applied policy, while
	 * the hint speaks of the limits alone - and the mark of a hint shown is kept by the quota api,
	 * which refuses everybody while the quotas are off.
	 *
	 * @param array<string, RestrictionsAvailabilityState> $states State by the wire value of the policy.
	 */
	private function isQuotaOnboardingShown(?array $restrictionsMenuEntry, array $states): ?bool
	{
		if (($restrictionsMenuEntry['URL'] ?? null) === null)
		{
			return null;
		}

		if (($states[RestrictionPolicy::Quota->value] ?? null) !== RestrictionsAvailabilityState::Applied)
		{
			return null;
		}

		return QuotaOnboarding::isShown((int)CurrentUser::get()->getId());
	}

	/**
	 * @return array<string, RestrictionsAvailabilityState> state of every restriction the section
	 * holds, by the wire value of its policy
	 */
	private function readRestrictionsAvailabilityStates(): array
	{
		$provider = ServiceLocator::getInstance()->get('disk.restrictionsAvailabilityProvider');

		$states = [];

		foreach (RestrictionPolicy::cases() as $policy)
		{
			$states[$policy->value] = $provider->getState($policy);
		}

		return $states;
	}

	/**
	 * Address of the section for the page the menu is drawn on. The section is portal-wide, but
	 * its address is not: it is registered by the complex component the page belongs to, and the
	 * personal Disk and the common one are two different ones. The route the page has is the one
	 * the menu offers.
	 */
	private function buildPathToDiskRestrictions(): string
	{
		$userPath = (string)($this->arParams['PATH_TO_USER_DISK_RESTRICTIONS'] ?? '');
		if ($userPath !== '')
		{
			return CComponentEngine::MakePathFromTemplate(
				$userPath,
				['user_id' => CurrentUser::get()->getId()]
			);
		}

		return (string)($this->arParams['PATH_TO_DISK_RESTRICTIONS'] ?? '');
	}

	private function getConnectedGroupObject()
	{
		$proxyType = $this->storage->getProxyType();
		$isGroupStorage = $proxyType instanceof ProxyType\Group;
		$groupSharingData = [];
		if (!$isGroupStorage)
		{
			return null;
		}

		$isConnectedGroupStorage = Sharing::isConnectedToUserStorage($this->getUser()->getId(), $this->storage->getRootObject(), $groupSharingData);
		if (!$isConnectedGroupStorage)
		{
			return null;
		}

		return $groupSharingData;
	}

	private function processGridActions()
	{
		$buttonName = "action_button_{$this->gridOptions->getGridId()}";

		if (
			!Bitrix\Main\Grid\Context::isInternalRequest()
			|| !$this->existActionButton($buttonName)
			|| !check_bitrix_sessid()
		)
		{
			return new \Bitrix\Disk\Internals\Error\ErrorCollection();
		}

		$userId = CurrentUser::get()->getId();
		$controlValues = $this->request->getPost('controls');
		$buttonValue = $this->getActionButtonValue($buttonName);

		$backupErrorCollection = $this->errorCollection;

		$this->errorCollection = new \Bitrix\Disk\Internals\Error\ErrorCollection();

		$this->applyGridAction($buttonValue, (array)$this->request->getPost('rows'), (array)$controlValues, $userId);

		$gridActionsErrorCollection = $this->errorCollection;
		$this->errorCollection = $backupErrorCollection;

		return $gridActionsErrorCollection;
	}

	private function applyGridAction($buttonValue, array $rows, array $controlValues, $userId): void
	{
		if ($buttonValue === 'copy')
		{
			$copiedCount = $this->copyObjects(array_keys($rows), (int)($controlValues['destinationFolderId'] ?? 0));
			if ($copiedCount > 0)
			{
				$this->information = Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_COPY');
			}

			return;
		}

		if ($buttonValue === 'edit')
		{
			foreach ($rows as $rowId => $sourceData)
			{
				if ($this->updateObject($rowId, $sourceData))
				{
					$this->information = Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_RENAME');
				}
			}

			return;
		}

		if ($buttonValue === 'destroy')
		{
			$deleted = (new AuditTrashcanEventProducer())->runBulkDeletion(
				$this->storage,
				(int)$userId,
				array_keys($rows),
				fn(int|string $rowId): bool => $this->destroyObject($rowId, $userId),
			);
			if ($deleted)
			{
				$this->information = Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_DELETE');
			}

			return;
		}

		$eventCode = match ($buttonValue)
		{
			'delete' => AuditEventCode::BulkMarkedDeleted,
			'restore' => AuditEventCode::BulkRestored,
			'move' => AuditEventCode::BulkMoved,
			default => null,
		};
		if ($eventCode === null)
		{
			return;
		}

		$targetFolder = $buttonValue === 'move'
			? Folder::loadById((int)($controlValues['destinationFolderId'] ?? 0), ['STORAGE'])
			: null
		;
		AuditBulkOperation::run(
			$eventCode,
			(int)$userId,
			function (AuditBulkOperation $audit) use ($rows, $buttonValue, $userId, $targetFolder): void {
				foreach (array_keys($rows) as $rowId)
				{
					if ($buttonValue === 'delete' && $this->deleteObject($rowId, $userId))
					{
						$audit->addCompletedObjects(storage: $this->storage);
						$this->information = Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_DELETE');
					}
					elseif ($buttonValue === 'restore')
					{
						$this->restoreObject($rowId, $userId, $audit);
					}
					elseif ($buttonValue === 'move' && $targetFolder && $this->moveObject($rowId, $targetFolder, $audit))
					{
						$this->information = Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_MOVE');
					}
				}
			},
			$targetFolder ? (int)$targetFolder->getRealObjectId() : null,
		);
	}

	/**
	 * Copies the selection of the user into the target folder. The quota is asked before the first
	 * object is copied, so a selection that does not fit leaves nothing copied at all.
	 *
	 * @param int[]|string[] $objectIds Objects the user selected.
	 * @param int $targetFolderId Folder the selection is copied into.
	 * @return int Objects the copy went through for.
	 */
	private function copyObjects(array $objectIds, int $targetFolderId): int
	{
		$quotaError = $this->findPersonalQuotaErrorForGroupCopy($objectIds, $targetFolderId);
		if ($quotaError)
		{
			$this->errorCollection->addOne($quotaError);

			return 0;
		}

		$targetFolder = Folder::loadById($targetFolderId, ['STORAGE']);
		$copiedCount = $targetFolder
			? AuditBulkOperation::run(
				AuditEventCode::BulkCopied,
				(int)$this->getUser()->getId(),
				function (AuditBulkOperation $audit) use ($objectIds, $targetFolder): int {
					$copiedCount = 0;
					foreach ($objectIds as $objectId)
					{
						$copy = $this->copyObject($objectId, $targetFolder);
						if ($copy !== null)
						{
							$audit->addCompletedObjects();
							$copiedCount++;
						}
					}

					return $copiedCount;
				},
				(int)$targetFolder->getRealObjectId(),
			)
			: 0
		;

		// the action answers with a success otherwise, though nothing of the selection was given to the user
		if ($copiedCount === 0 && $objectIds !== [] && !$this->errorCollection->hasErrors())
		{
			$this->errorCollection->addOne(
				new \Bitrix\Disk\Internals\Error\Error(Loc::getMessage('DISK_BASE_COMPONENT_ERROR_ACCESS_DENIED')),
			);
		}

		return $copiedCount;
	}

	/**
	 * A group copy answers for the whole selection: the quota of the target disk is asked once about
	 * everything being copied, so a selection that does not fit leaves nothing copied at all. Judging
	 * every object on its own would copy the small files of the selection and drop the large ones.
	 *
	 * The write node keeps its own check for every file: this point only decides the group action.
	 *
	 * @param int[]|string[] $objectIds Objects the user selected in the grid.
	 * @param int $targetFolderId Folder the selection is copied into.
	 * @return \Bitrix\Disk\Internals\Error\Error|null
	 */
	private function findPersonalQuotaErrorForGroupCopy(array $objectIds, int $targetFolderId)
	{
		$targetFolder = Folder::loadById($targetFolderId, ['STORAGE']);
		if (!$targetFolder)
		{
			return null;
		}

		$sizeToCopy = $this->calculateSizeOfCopiedObjects($objectIds);
		if ($sizeToCopy <= 0)
		{
			return null;
		}

		return File::findPersonalQuotaErrorForSize(
			$targetFolder->getStorage(),
			$sizeToCopy,
			[WriteOperationContext::OPTION_KEY => WriteOperationContext::UserUpload],
		);
	}

	/**
	 * Size the copy of this selection writes into the target storage. What the user cannot copy and
	 * what is not there at all is left out: the copy passes such an object by anyway.
	 *
	 * @param int[]|string[] $objectIds Objects the user selected in the grid.
	 * @return int
	 */
	private function calculateSizeOfCopiedObjects(array $objectIds): int
	{
		$sizeToCopy = 0;
		foreach ($objectIds as $objectId)
		{
			/** @var Folder|File $object */
			$object = BaseObject::loadById((int)$objectId, ['STORAGE']);
			if (!$object || !$this->canCopyObject($object))
			{
				continue;
			}

			// a link is copied by its real object, and it is the content of that object that is written
			$sizeToCopy += (int)$object->getRealObject()?->getSize();
		}

		return $sizeToCopy;
	}

	private function copyObject(int|string $objectId, Folder $targetFolder): ?BaseObject
	{
		/** @var Folder|File $object */
		$object = BaseObject::loadById((int)$objectId, ['STORAGE']);
		if (!$object)
		{
			return null;
		}

		if (!$this->canCopyObject($object))
		{
			return null;
		}

		if (!$targetFolder->canAdd($targetFolder->getStorage()->getCurrentUserSecurityContext()))
		{
			return null;
		}

		$copy = $object->copyTo($targetFolder, $this->getUser()->getId(), true);
		if (!$copy)
		{
			$this->errorCollection->add($object->getErrors());

			return null;
		}

		return $copy;
	}

	/**
	 * The copy is free to download, so the source must be downloadable and not only readable.
	 */
	private function canCopyObject(BaseObject $object): bool
	{
		$securityContext = $object->getStorage()->getCurrentUserSecurityContext();

		return $object->canRead($securityContext) && $object->canDownload($securityContext);
	}

	private function moveObject(int|string $objectId, Folder $targetFolder, AuditBulkOperation $audit): bool
	{
		/** @var Folder|File $object */
		$object = BaseObject::loadById((int)$objectId, ['STORAGE']);
		if (!$object)
		{
			return false;
		}

		if (!$object->canMove($object->getStorage()->getCurrentUserSecurityContext(), $targetFolder))
		{
			return false;
		}

		$sourceParentId = (int)$object->getParentId();
		$moved = $object->moveTo($targetFolder, $this->getUser()->getId(), true);
		if (!$moved)
		{
			$this->errorCollection->add($object->getErrors());

			return false;
		}

		if ($sourceParentId !== (int)$moved->getParentId())
		{
			$audit->addCompletedObjects();
		}

		return true;
	}

	private function updateObject($objectId, $sourceData)
	{
		if (empty($sourceData['NAME']))
		{
			return true;
		}
		/** @var Folder|File $object */
		$object = BaseObject::loadById($objectId);
		if (!$object)
		{
			return false;
		}

		if (
			$this->isViewByUnifiedLink
			&& (int)$object->getParentId() !== (int)$this->folder->getRealObjectId()
		)
		{
			return false;
		}

		if (!$object->canRename($object->getStorage()->getCurrentUserSecurityContext($this->isViewByUnifiedLink)))
		{
			return false;
		}

		if ($object instanceof Folder)
		{
			$sourceData['NAME'] = Text::correctFolderName($sourceData['NAME']);
		}
		if ($object instanceof File)
		{
			$sourceData['NAME'] = Text::correctFilename($sourceData['NAME']);
		}

		if (!$object->rename($sourceData['NAME']))
		{
			$this->errorCollection->add($object->getErrors());

			return false;
		}

		return true;
	}

	private function deleteObject($objectId, $userId)
	{
		/** @var Folder|File $object */
		$object = BaseObject::loadById($objectId);
		if (!$object || $object->isDeleted())
		{
			return false;
		}

		if (!$object->canMarkDeleted($object->getStorage()->getCurrentUserSecurityContext()))
		{
			return false;
		}

		return $object->markDeleted($userId);
	}

	private function restoreObject(int|string $objectId, int $userId, AuditBulkOperation $audit): void
	{
		/** @var Folder|File $object */
		$object = BaseObject::loadById($objectId);
		if (!$object)
		{
			return;
		}
		if (!$object->canRestore($object->getStorage()->getCurrentUserSecurityContext()))
		{
			return;
		}

		// a folder restored in part keeps the refusals of the files left in the trash can
		$original = $object->getRealObject();
		$wasDeleted = $original?->isDeleted();
		$isRestored = $object->restore($userId);
		$this->errorCollection->add($object->getErrors());

		if ($isRestored && $wasDeleted && !$original->isDeleted())
		{
			$audit->addCompletedObjects(storage: $this->storage);
		}
	}

	private function destroyObject($objectId, $userId)
	{
		/** @var Folder|File $object */
		$object = BaseObject::loadById($objectId);
		if (!$object)
		{
			return false;
		}

		if (!$object->canDelete($object->getStorage()->getCurrentUserSecurityContext()))
		{
			return false;
		}

		if ($object instanceof Folder)
		{
			if ($object->refuseStorageRootDeletion($userId, 'deleteTree'))
			{
				$this->errorCollection->add($object->getErrors());

				return false;
			}

			return $object->deleteTree($userId);
		}

		if ($object instanceof File)
		{
			return $object->delete($userId);
		}

		return false;
	}

	private function getRootBreadcrumb()
	{
		$proxyType = $this->storage->getProxyType();
		$rootObject = $this->storage->getRootObject();

		return [
			'NAME' => $proxyType->getTitleForCurrentUser(),
			'LINK' => $proxyType->getBaseUrlFolderList(),
			'ID' => $this->isTrashMode() ? null : $this->storage->getRootObjectId(),
			'ULS' => $this->isViewByUnifiedLink ? $this->getUlsForNavigation($this->storage->getRootObjectId()) : null,
			'UNIQUE_CODE' => $this->isViewByUnifiedLink ? $rootObject?->getUniqueCode() : null,
		];
	}

	private function getDestinationRootObject(): array
	{
		if (!$this->isViewByUnifiedLink || $this->isTrashMode())
		{
			$securityContext = $this->storage->getCurrentUserSecurityContext($this->isViewByUnifiedLink);

			return [
				'id' => $this->storage->getRootObjectId(),
				'canAdd' => $this->storage->canAdd($securityContext),
				'name' => $this->storage->getProxyType()->getTitleForCurrentUser(),
			];
		}

		$userStorage = Driver::getInstance()->getStorageByUserId($this->getUser()->getId());

		if (!$userStorage)
		{
			return [];
		}

		$securityContext = $userStorage->getCurrentUserSecurityContext();

		return [
			'id' => $userStorage->getRootObjectId(),
			'canAdd' => $userStorage->canAdd($securityContext),
			'name' => $userStorage->getProxyType()->getTitleForCurrentUser(),
		];
	}

	private function getBreadcrumbs()
	{
		$template = $this->isTrashMode() ? $this->arParams['PATH_TO_TRASHCAN_LIST'] : $this->arParams['PATH_TO_FOLDER_LIST'];

		$crumbs = [];
		$parts = explode('/', trim($this->arParams['RELATIVE_PATH'], '/'));
		$foldersById = $this->getBreadcrumbFoldersById($this->arParams['RELATIVE_ITEMS']);

		foreach ($this->arParams['RELATIVE_ITEMS'] as $i => $item)
		{
			if (empty($item))
			{
				continue;
			}

			$path = implode('/', (array_slice($parts, 0, $i + 1)));

			$link = rtrim(
				string: CComponentEngine::MakePathFromTemplate(
					template: $template,
					arParams: [
						'PATH' => $path,
						'TRASH_PATH' => $path,
					],
				),
				characters: '/',
			) . '/';

			$crumb = [
				'ID' => $item['ID'],
				'NAME' => Text::cleanTrashCanSuffix($item['NAME']),
			];

			if ($this->isViewByUnifiedLink)
			{
				$uls = $this->getUlsForNavigation($item['ID']);
				$link = $this->unifiedLinkUrl->addUlsToUrl($link, $uls);
				$crumb['ULS'] = $uls;
				$folder = $foldersById[$item['ID']] ?? null;
				$crumb['UNIQUE_CODE'] = $folder?->getUniqueCode();
				$crumb['IS_FOLDER_LINK'] = $folder?->isLink() ?? false;
			}

			$crumb['LINK'] = $link;

			$crumbs[] = $crumb;
		}

		if ($this->isTrashMode())
		{
			$trashcanCrumb = [
				'ID' => $this->storage->getRootObjectId(),
				'NAME' => Loc::getMessage('DISK_TRASHCAN_NAME'),
				'LINK' => $this->buildPathToUserTrashcanList(),
			];

			if ($this->isViewByUnifiedLink)
			{
				$trashcanCrumb['ULS'] = $this->getUlsForNavigation($this->storage->getRootObjectId());
				$trashcanCrumb['UNIQUE_CODE'] = $this->storage->getRootObject()?->getUniqueCode();
			}

			array_unshift(
				$crumbs,
				$trashcanCrumb,
			);
		}

		return $crumbs;
	}

	/** @return array<int, Folder> */
	private function getBreadcrumbFoldersById(array $relativeItems): array
	{
		if (!$this->isViewByUnifiedLink)
		{
			return [];
		}

		$folderIds = [];

		foreach ($relativeItems as $item)
		{
			if (!empty($item['ID']))
			{
				$folderIds[] = (int)$item['ID'];
			}
		}

		if (empty($folderIds))
		{
			return [];
		}

		$foldersById = [];

		$folders = Folder::getModelList([
			'filter' => [
				'@ID' => array_values(array_unique($folderIds)),
			],
		]);

		foreach ($folders as $folder)
		{
			$foldersById[$folder->getId()] = $folder;
		}

		return $foldersById;
	}

	private function getConfigurationOfCloudDocument()
	{
		static $conf = null;
		if ($conf !== null)
		{
			return $conf;
		}

		if (!Configuration::canCreateFileByCloud())
		{
			return [];
		}

		$documentHandlerName = $documentHandlerCode = null;

		$documentServiceCode = UserConfiguration::getDocumentServiceCode();
		if (!$documentServiceCode)
		{
			$documentServiceCode = 'l';
		}
		if (LocalDocumentController::isLocalService($documentServiceCode))
		{
			$documentHandlerName = LocalDocumentController::getName();
			$documentHandlerCode = LocalDocumentController::getCode();
		}
		else
		{
			$defaultDocumentHandler = Driver::getInstance()->getDocumentHandlersManager()->getDefaultServiceForCurrentUser();
			if ($defaultDocumentHandler)
			{
				$documentHandlerName = $defaultDocumentHandler::getName();
				$documentHandlerCode = $defaultDocumentHandler::getCode();
			}
		}

		if (!$documentHandlerCode)
		{
			return [];
		}

		$urlManager = Driver::getInstance()->getUrlManager();

		$conf = [
			'DEFAULT_SERVICE' => $documentHandlerCode,
			'DEFAULT_SERVICE_LABEL' => $documentHandlerName,
			'CREATE_BLANK_FILE_URL' => $urlManager::getUrlForStartCreateFile('docx', $documentHandlerCode),
			'RENAME_BLANK_FILE_URL' => $urlManager::getUrlDocumentController(
				'rename',
				['document_action' => 'rename'],
			),
		];

		return $conf;
	}

	protected function getGridHeaders()
	{
		$possibleColumnForSorting = $this->gridOptions->getPossibleColumnForSorting();
		$defaultColumns = array_combine(
			$this->gridOptions->getDefaultColumns(),
			$this->gridOptions->getDefaultColumns(),
		);

		$headers = [
			[
				'id' => 'ID',
				'name' => 'ID',
				'sort' => isset($possibleColumnForSorting['ID']) ? 'ID' : false,
				'default' => isset($defaultColumns['ID']),
			],
			[
				'id' => 'NAME',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_NAME'),
				'sort' => isset($possibleColumnForSorting['NAME']) ? 'NAME' : false,
				'default' => isset($defaultColumns['NAME']),
				'editable' => [
					'size' => 45,
				],
			],
			[
				'id' => 'CREATE_TIME',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_CREATE_TIME'),
				'sort' => isset($possibleColumnForSorting['CREATE_TIME']) ? 'CREATE_TIME' : false,
				'default' => isset($defaultColumns['CREATE_TIME']),
			],
			[
				'id' => 'UPDATE_TIME',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_UPDATE_TIME'),
				'sort' => isset($possibleColumnForSorting['UPDATE_TIME']) ? 'UPDATE_TIME' : false,
				'first_order' => $this->isTrashMode() ? null : 'desc',
				'default' => isset($defaultColumns['UPDATE_TIME']),
			],
			($this->isTrashMode() ? [
				'id' => 'DELETE_TIME',
				'name' => Loc::getMessage('DISK_TRASHCAN_COLUMN_DELETE_TIME'),
				'sort' => isset($possibleColumnForSorting['DELETE_TIME']) ? 'DELETE_TIME' : false,
				'first_order' => $this->isTrashMode() ? 'desc' : null,
				'default' => isset($defaultColumns['DELETE_TIME']),
			] : null),
			[
				'id' => 'CREATE_USER',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_CREATE_USER'),
				'sort' => isset($possibleColumnForSorting['CREATE_USER']) ? 'CREATE_USER' : false,
				'default' => isset($defaultColumns['CREATE_USER']),
			],
			[
				'id' => 'UPDATE_USER',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_UPDATE_USER'),
				'sort' => isset($possibleColumnForSorting['UPDATE_USER']) ? 'UPDATE_USER' : false,
				'default' => isset($defaultColumns['UPDATE_USER']),
			],
			($this->isTrashMode() ? [
				'id' => 'DELETE_USER',
				'name' => Loc::getMessage('DISK_TRASHCAN_COLUMN_DELETE_USER'),
				'default' => isset($defaultColumns['DELETE_USER']),
			] : null),
			[
				'id' => 'FORMATTED_SIZE',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_FORMATTED_SIZE'),
				'sort' => isset($possibleColumnForSorting['FORMATTED_SIZE']) ? 'FORMATTED_SIZE' : false,
				'first_order' => 'desc',
				'default' => isset($defaultColumns['FORMATTED_SIZE']),
			],
		];

		if ($this->isItTimeToShowBizProc())
		{
			$headers[] = [
				'id' => 'BIZPROC',
				'name' => Loc::getMessage('DISK_FOLDER_LIST_COLUMN_BIZPROC'),
				'default' => isset($defaultColumns['BIZPROC']),
			];
		}

		return array_filter($headers);
	}

	private function isTrashMode()
	{
		return (bool)$this->trashMode;
	}

	/**
	 * @return array
	 */
	public function configureActions()
	{
		return [];
	}

	/**
	 * Returns the steppers of the list; the trash can asks with trashMode for the state of its own cleaning too.
	 * @param Storage|null $storage Storage of the trash can.
	 * @param bool $trashMode Whether the trash can asks.
	 * @return array
	 */
	public function getSteppersAction(?Storage $storage = null, bool $trashMode = false): array
	{
		if (!$trashMode)
		{
			return [
				'html' => Ui\Stepper::getHtml(),
			];
		}

		if (!$storage)
		{
			$this->errorCollection->addOne(new \Bitrix\Disk\Internals\Error\Error(
				Loc::getMessage('DISK_BASE_COMPONENT_ERROR_REQUIRED_PARAMETER', ['#PARAM#' => 'storageId']),
				self::ERROR_REQUIRED_PARAMETER,
			));

			return [];
		}

		$securityContext = $storage->getSecurityContext((int)CurrentUser::get()->getId());
		if (!$storage->getRootObject()?->canDelete($securityContext))
		{
			$this->errorCollection->addOne(new \Bitrix\Disk\Internals\Error\Error(
				Loc::getMessage('DISK_BASE_COMPONENT_ERROR_ACCESS_DENIED'),
				self::ERROR_TRASHCAN_ACCESS_DENIED,
			));

			return [];
		}

		return [
			'html' => Ui\Stepper::getHtml(false),
			'cleaner' => $this->getTrashCanCleanerState($storage),
		];
	}

	/**
	 * The start of the cleaner of the trash can for the script of the page: only a user who may empty it watches it.
	 * @param bool $canEmptyTrash Whether the user may empty the trash can.
	 * @return array{enabled: bool, cleaner: array|null}
	 */
	private function getTrashCanCleanerBootstrap(bool $canEmptyTrash): array
	{
		if (!$this->isTrashMode() || !$canEmptyTrash)
		{
			return [
				'enabled' => false,
				'cleaner' => null,
			];
		}

		return [
			'enabled' => true,
			'cleaner' => $this->getTrashCanCleanerState($this->storage),
		];
	}

	/**
	 * The cleaning of the trash can of the storage by the current user, only read. The progress is the one the cleaner
	 * keeps for all tasks of the owner, so it is given only while a task of this trash can waits or runs.
	 * @param Storage $storage Storage of the trash can.
	 * @return array{storageId: int, active: bool, progress: array{steps: int, count: int}|null}
	 */
	private function getTrashCanCleanerState(Storage $storage): array
	{
		$ownerId = (int)CurrentUser::get()->getId();
		$storageId = (int)$storage->getId();
		$isActive = \Bitrix\Disk\Internals\VolumeTable::hasActiveTrashCanTask($ownerId, $storageId);

		$progress = null;
		$progressInfo = $isActive ? \Bitrix\Disk\Volume\Cleaner::getProgressInfo($ownerId) : null;
		if (is_array($progressInfo) && isset($progressInfo['steps'], $progressInfo['count']))
		{
			$progress = [
				'steps' => (int)$progressInfo['steps'],
				'count' => (int)$progressInfo['count'],
			];
		}

		return [
			'storageId' => $storageId,
			'active' => $isActive,
			'progress' => $progress,
		];
	}

	public function saveViewOptionsAction(\Bitrix\Disk\Storage $storage, $viewMode = null, $viewSize = null)
	{
		if ($this->isTrashMode())
		{
			$gridOptions = new Bitrix\Disk\Internals\Grid\TrashCanOptions($storage);
		}
		else
		{
			$gridOptions = new Bitrix\Disk\Internals\Grid\FolderListOptions($storage);
		}

		if ($viewMode)
		{
			$gridOptions->storeViewMode($viewMode);
		}
		if ($viewSize)
		{
			$gridOptions->storeViewSize($viewSize);
		}
	}

	/**
	 * The page went to another folder without a reload. The tile gets only its items from the server then,
	 * so the page asks here what to listen to for the thumbnails of that folder.
	 *
	 * @param int $folderId Folder the page shows now.
	 * @return array{tag: string|null}|null
	 */
	public function subscribeToThumbnailsAction(int $folderId): ?array
	{
		$folder = Folder::loadById($folderId);
		$storage = $folder?->getStorage();
		if (
			!$folder instanceof Folder
			|| !$storage instanceof Storage
			|| !$folder->canRead($storage->getCurrentUserSecurityContext())
		)
		{
			$this->errorCollection->addOne(new Bitrix\Disk\Internals\Error\Error('Could not find folder.'));

			return null;
		}

		return [
			'tag' => $this->subscribeToThumbnails($folder),
		];
	}

	/**
	 * Copies the objects the user selected into the folder they chose. A group copy answers over an
	 * action of its own instead of a reload of the grid: in the tile view - the one the disk opens
	 * in - the reload carries no place for a message, and the refusal of the quota was lost with it.
	 * Here the user is told the same way a copy of a single object tells them.
	 *
	 * @param int[]|string[] $objectIds Objects the user selected.
	 * @param int $destinationFolderId Folder the selection is copied into.
	 * @return array|null
	 */
	public function copyObjectsAction(array $objectIds, int $destinationFolderId): ?array
	{
		$copiedCount = $this->copyObjects($this->filterObjectIds($objectIds), $destinationFolderId);
		if ($this->errorCollection->hasErrors())
		{
			return null;
		}

		return [
			'copied' => $copiedCount,
			'message' => Loc::getMessage('DISK_FOLDER_LIST_INF_AFTER_ACTION_COPY'),
		];
	}

	/**
	 * @param int[]|string[] $objectIds Ids as the client sent them.
	 * @return int[]
	 */
	private function filterObjectIds(array $objectIds): array
	{
		$filtered = [];
		foreach ($objectIds as $objectId)
		{
			if (is_numeric($objectId) && (int)$objectId > 0)
			{
				$filtered[] = (int)$objectId;
			}
		}

		return array_values(array_unique($filtered));
	}

	private function isCollaber(): bool
	{
		$user = $this->getUser();
		if ($user instanceof CUser)
		{
			return $this->collabService->isCollaberUserById($user->getId());
		}

		return false;
	}

	private function isDockedUploaderOwner(): bool
	{
		if (!$this->isTrashMode())
		{
			// A page opts in: a shell that does not know the docked uploader keeps the legacy one on the same drop zone.
			return $this->arParams['DOCKED_UPLOADER_SUPPORTED'] === 'Y'
				&& $this->uploadOwner->isDockedOwner($this->folder, $this->request)
			;
		}

		// Trash mounts the widget only to show the queues, and a trash unified link keeps it out
		// the same way a folder one does.
		return Configuration::isEnabledDockedUploader() && !$this->isViewByUnifiedLink;
	}

	private function isDestinationPickerAvailable(): bool
	{
		// A view by unified link stays on the old modal tree: the picker takes no unified link token and
		// resolves rights by the security context of the user, not of the link.
		return Configuration::isDestinationPickerEnabled() && !$this->isViewByUnifiedLink;
	}

	private function isViewByUnifiedLink(): bool
	{
		if (!$this->isTrashMode())
		{
			return $this->uploadOwner->isViewByUnifiedLink($this->folder, $this->request);
		}

		$uls = $this->unifiedLinkUrl->getUlsFromRequest($this->request);

		if (!is_string($uls))
		{
			return false;
		}

		return $this->unifiedLinkAccessService->validateTrashUlsForObjectId(
			objectId: $this->storage->getRootObjectId(),
			uls: $uls,
		);
	}

	private function buildPathToUserTrashcanList(): string
	{
		$url = $this->storage->getProxyType()->getBaseUrlTashcanList();

		if (!$this->isViewByUnifiedLink)
		{
			return $url;
		}

		$uri = new Uri($url);

		$this->unifiedLinkUrl->addUlsToUri(
			uri: $uri,
			uls: $this->unifiedLinkAccessService->getTrashUlsForObjectId($this->storage->getRootObjectId()),
		);

		return (string)$uri;
	}

	private function getUlsForNavigation(mixed $objectId): string
	{
		if ($this->isTrashMode())
		{
			return $this->unifiedLinkAccessService->getTrashUlsForObjectId($this->storage->getRootObjectId());
		}

		return $this->unifiedLinkAccessService->getUlsForObjectId($objectId);
	}

	private function shouldUseUnifiedLinkForObject(BaseObject $object, bool $isStorageCurrentUser): bool
	{
		return $this->isViewByUnifiedLink
			|| ($isStorageCurrentUser && $object->isLink() && $object->supportsUnifiedLink())
		;
	}

	private function isCollaberTourOnAddButtonViewed(): bool
	{
		$user = $this->getUser();
		if ($user instanceof CUser)
		{
			return (new UiTour(self::COLLABER_TOUR_ON_ADD_BUTTON_ID))->isViewed($this->getUser()->getId());
		}

		return false;
	}

	private function buildShareSectionItems(
		BaseObject $object,
		SecurityContext $securityContext,
		string $internalLink,
		string $closeActionsMenu,
		int $objectId,
		string $objectName,
		bool $isFolder,
		bool $supportsUnifiedLink,
		bool $supportsSharingAccessPopup,
	): array
	{
		if ($supportsUnifiedLink)
		{
			return $this->buildUnifiedShareMenuItems(
				$object,
				$securityContext,
				$internalLink,
				$closeActionsMenu,
				$objectId,
				$objectName,
				$isFolder,
				$supportsSharingAccessPopup,
			);
		}

		return $this->buildLegacyShareMenuItems(
			$object,
			$securityContext,
			$internalLink,
			$closeActionsMenu,
			$objectId,
			$objectName,
			$isFolder,
		);
	}

	private function buildUnifiedShareMenuItems(
		BaseObject $object,
		SecurityContext $securityContext,
		string $internalLink,
		string $closeActionsMenu,
		int $objectId,
		string $objectName,
		bool $isFolder,
		bool $supportsSharingAccessPopup,
	): array
	{
		$items = [];

		if (!$object->isDeleted())
		{
			$items[] = [
				'id' => 'copy-buffer',
				'className' => 'disk-folder-list-context-menu-item',
				'dataset' => [
					'preventCloseContextMenu' => true,
				],
				'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_COPY_LINK'),
				'onclick' => "BX.Disk['FolderListClass_{$this->componentId}'].copyLinkInternalLink('{$internalLink}', this);",
			];
		}

		$sharingItem = $this->buildSharingMenuItem(
			$object,
			$securityContext,
			$closeActionsMenu,
			$objectId,
			$objectName,
			$isFolder,
			$supportsSharingAccessPopup,
			Loc::getMessage('DISK_FOLDER_LIST_ACCESS_BY_LINK'),
		);

		if ($sharingItem !== null)
		{
			$items[] = $sharingItem;
		}

		return $items;
	}

	private function buildLegacyShareMenuItems(
		BaseObject $object,
		SecurityContext $securityContext,
		string $internalLink,
		string $closeActionsMenu,
		int $objectId,
		string $objectName,
		bool $isFolder,
	): array
	{
		$items = [];

		if (Configuration::isEnabledExternalLink() && !$object->isDeleted())
		{
			$externalLinkOnClick = "BX.Disk['FolderListClass_{$this->componentId}'].openExternalLinkDetailSettingsWithEditing({$objectId});";

			$items[] = [
				'id' => 'ext-link',
				'className' => 'disk-folder-list-context-menu-item',
				'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_GET_EXT_LINK'),
				'onclick' => $this->filterB24Feature(
					$this->getExternalLinkFeature($object),
					$closeActionsMenu . $externalLinkOnClick,
				),
			];
		}

		if (!$object->isDeleted())
		{
			$items[] = [
				'id' => 'copy-buffer',
				'className' => 'disk-folder-list-context-menu-item',
				'dataset' => [
					'preventCloseContextMenu' => true,
				],
				'text' => Loc::getMessage('DISK_FOLDER_LIST_ACT_COPY_INTERNAL_LINK'),
				'onclick' => "BX.Disk['FolderListClass_{$this->componentId}'].copyLinkInternalLink('{$internalLink}', this);",
			];
		}

		$sharingItem = $this->buildSharingMenuItem(
			$object,
			$securityContext,
			$closeActionsMenu,
			$objectId,
			$objectName,
			$isFolder,
			false,
			Loc::getMessage('DISK_FOLDER_LIST_ACT_SHOW_SHARING_DETAIL_2'),
		);

		if ($sharingItem !== null)
		{
			$items[] = $sharingItem;
		}

		return $items;
	}

	private function buildSharingMenuItem(
		BaseObject $object,
		SecurityContext $securityContext,
		string $closeActionsMenu,
		int $objectId,
		string $objectName,
		bool $isFolder,
		bool $supportsSharingAccessPopup,
		string $text,
	): ?array
	{
		if ($object->isDeleted())
		{
			return null;
		}

		if (!$object->canChangeRights($securityContext) && !$object->canShare($securityContext))
		{
			$mode = 'without-edit';
		}
		elseif ($object->canChangeRights($securityContext))
		{
			$mode = 'with-change-rights';
		}
		elseif ($object->canShare($securityContext))
		{
			$mode = 'with-sharing';
		}
		else
		{
			return null;
		}

		$uniqueCode = null;
		if ($supportsSharingAccessPopup)
		{
			$uniqueCode = $object->getUniqueCode();
		}

		$clickJsHandler = $this->getSharingPopupOnClick(
			$closeActionsMenu,
			$objectId,
			$objectName,
			$supportsSharingAccessPopup,
			$mode,
			$uniqueCode,
		);

		if (!$supportsSharingAccessPopup)
		{
			$clickJsHandler = $this->filterB24Feature(
				feature: $isFolder ? 'disk_folder_sharing' : 'disk_file_sharing',
				js: $clickJsHandler,
			);
		}

		return [
			'id' => 'share',
			'className' => 'disk-folder-list-context-menu-item',
			'attrs' => [
				'data-testid' => 'disk-folder-list-sharing-access-menu-item',
			],
			'dataset' => [
				'testid' => 'disk-folder-list-menu-sharing',
			],
			'text' => $text,
			'onclick' => $clickJsHandler,
		];
	}

	private function getExternalLinkFeature(BaseObject $object): string
	{
		$isFolder = $object instanceof Folder;

		if ($isFolder)
		{
			return 'disk_manual_external_folder';
		}

		$isBoard = ($object instanceof File) && ((int)$object->getTypeFile() === TypeFile::FLIPCHART);
		if ($isBoard)
		{
			return 'disk_board_external_link';
		}

		return 'disk_manual_external_link';
	}

	private function getSharingPopupOnClick(
		string $closeActionsMenu,
		int $objectId,
		string $objectName,
		bool $supportsSharingAccessPopup,
		string $mode,
		?string $uniqueCode = null,
	): string
	{
		$escapedObjectName = CUtil::JSEscape($objectName);
		$escapedMode = CUtil::JSEscape($mode);
		$escapedUniqueCode = ($uniqueCode === null || $uniqueCode === '')
			? 'null'
			: "'" . CUtil::JSEscape($uniqueCode) . "'";

		if (!$supportsSharingAccessPopup)
		{
			return <<<JS
{$closeActionsMenu}
BX.Runtime.loadExtension('disk.sharing-members-popup').then((exports) => {
	const popup = new exports.SharingMembersPopup();
	popup.open({
		objectId: {$objectId},
		objectName: '{$escapedObjectName}',
		mode: '{$escapedMode}'
	});
});
JS;
		}

		return <<<JS
{$closeActionsMenu}
BX.Runtime.loadExtension('disk.sharing-access-popup').then((exports) => {
	const popup = new exports.SharingPopupDialog();
	popup.open({
		objectId: {$objectId},
		uniqueCode: {$escapedUniqueCode}
	});
});
JS;
	}

	private function isInCollabFolder(): bool
	{
		$firstRelativeItemId = (int)($this->arParams['RELATIVE_ITEMS'][0]['ID'] ?? null);

		if ($firstRelativeItemId === 0)
		{
			return false;
		}

		if ($firstRelativeItemId === (int)$this->folder->getId())
		{
			$firstFolder = $this->folder->getRealObject();
		}
		else
		{
			$firstFolder = Folder::getById($firstRelativeItemId)?->getRealObject();
		}

		if ($firstFolder === null)
		{
			return false;
		}

		return $this->collabService->isCollabStorage($firstFolder->getStorage());
	}

	private function setUiFlagForReadonlyCollabFolderState(bool $canAddInCurrentFolder): void
	{
		if ($this->isUserCollaber)
		{
			$isReadonlyCollabFolder = !$canAddInCurrentFolder && $this->isInCollabFolder();

			$cookie = $this->getReadOnlyCollabFolderStateCookie();
			$cookieName = $cookie->getName();
			$cookieValue = $isReadonlyCollabFolder ? '1' : '0';
			$cookieOptions = [
				'path' => $cookie->getPath(),
				'domain' => $cookie->getDomain(),
				'expires' => $cookie->getExpires(),
				'httponly' => $cookie->getHttponly(),
				'samesite' => $cookie->getSamesite(),
				'secure' => $cookie->getSecure(),
			];

			/*
			you cannot set cookies here via \Bitrix\Main\HttpResponse::addCookie,
			since the response object is replaced by the bitrix:main.ui.grid component when the tiled view is used.
			*/
			setcookie($cookieName, $cookieValue, $cookieOptions);
		}
	}

	private function getReadOnlyCollabFolderStateCookie(): Cookie
	{
		if ($this->readOnlyCollabFolderStateCookie === null)
		{
			$this->readOnlyCollabFolderStateCookie = new Cookie(self::READONLY_COLLAB_FOLDER_STATE_COOKIE_NAME, '0');
			$this->readOnlyCollabFolderStateCookie->setHttpOnly(false);
		}

		return $this->readOnlyCollabFolderStateCookie;
	}
}
