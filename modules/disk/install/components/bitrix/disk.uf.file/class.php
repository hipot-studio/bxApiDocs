<?php

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\GoogleHandler;
use Bitrix\Disk\Document\LocalDocumentController;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailKindResolver;
use Bitrix\Disk\Internal\Service\Thumbnail\ThumbnailQueueService;
use Bitrix\Disk\Internals\BaseComponent;
use Bitrix\Disk\Public\Provider\Thumbnail\ThumbnailProvider;
use Bitrix\Disk\QuickAccess\ScopeTokenService;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Disk\Uf\UserFieldManager;
use Bitrix\Disk\Ui\FileAttributes;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;

if(!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED!==true)die();

\Bitrix\Main\Loader::includeModule('disk');

class CDiskUfFileComponent extends BaseComponent implements \Bitrix\Main\Engine\Contract\Controllerable
{
	const VIEW_TYPE_WEB			= '';
	const VIEW_TYPE_WEB_GRID	= 'grid';
	const VIEW_TYPE_MOBILE		= 'mobile';
	const VIEW_TYPE_MOBILE_GRID	= 'mobile_grid';

	protected $editMode = false;

	/** @var int[] Ids of attached objects saved in the field which the viewer cannot read. */
	private array $hiddenForeignIds = [];

	public function configureActions()
	{
		return [];
	}

	public function getThumbnailStatusAction(array $items): array
	{
		if (count($items) > 100)
		{
			throw new \Bitrix\Main\ArgumentException('Too many thumbnail items.');
		}

		$requested = [];
		foreach ($items as $item)
		{
			if (!is_array($item))
			{
				continue;
			}
			$identity = [];
			foreach (['attachedId', 'objectId', 'contentId'] as $key)
			{
				$value = $item[$key] ?? null;
				if ((!is_int($value) && !is_string($value))
					|| preg_match('/^[1-9][0-9]*$/D', (string)$value) !== 1
					|| (string)(int)$value !== (string)$value)
				{
					continue 2;
				}
				$identity[$key] = (int)$value;
			}
			$requested[implode(':', $identity)] = $identity;
		}
		if ($requested === [])
		{
			return ['ready' => []];
		}

		$attachments = [];
		foreach (AttachedObject::loadBatchById(array_column($requested, 'attachedId'), ['OBJECT', 'VERSION']) as $attachment)
		{
			$attachments[(int)$attachment->getId()] = $attachment;
		}
		$userId = (int)$this->getUser()->getId();
		$access = [];
		$candidates = [];
		$kindResolver = new ThumbnailKindResolver();
		foreach ($requested as $identity)
		{
			$attachment = $attachments[$identity['attachedId']] ?? null;
			$file = $attachment?->getFile();
			if (!$file instanceof File || $file->isDeleted()
				|| (Configuration::isEnabledObjectLock() && $file->getLock())
				|| (int)$file->getRealObjectId() !== $identity['objectId'])
			{
				continue;
			}
			$shown = $attachment->isSpecificVersion() ? $attachment->getVersion() : $file;
			if ($shown === null || (int)$shown->getFileId() !== $identity['contentId']
				|| $kindResolver->resolve((string)$shown->getName())?->value !== 'document')
			{
				continue;
			}

			$connector = $attachment->getConnector();
			$accessKey = 'attachment:' . $identity['attachedId'];
			if (get_class($connector) === \Bitrix\Disk\Uf\BlogPostCommentConnector::class
				&& !$attachment->hasOwnerParameters())
			{
				$accessKey = serialize([
					$attachment->getModuleId(), $attachment->getEntityType(), $attachment->getEntityId(), $userId,
				]);
			}
			if (!array_key_exists($accessKey, $access))
			{
				$access[$accessKey] = $attachment->canRead($userId);
			}
			if ($access[$accessKey])
			{
				$candidates[] = $identity;
			}
		}

		$previews = (new ThumbnailProvider())->getPreviewImageIds(array_column($candidates, 'contentId'));
		$ready = [];
		foreach ($candidates as $identity)
		{
			if (isset($previews[$identity['contentId']]))
			{
				$ready[] = $identity;
			}
		}

		return ['ready' => $ready];
	}

	protected function getViewTypesList()
	{
		return [
			self::VIEW_TYPE_WEB,
			self::VIEW_TYPE_WEB_GRID,
			self::VIEW_TYPE_MOBILE,
			self::VIEW_TYPE_MOBILE_GRID,
		];
	}

	protected function getGridViewTypesList()
	{
		return [
			self::VIEW_TYPE_WEB_GRID,
			self::VIEW_TYPE_MOBILE_GRID,
		];
	}

	protected function prepareParams()
	{
		if (!isset($this->arParams['INLINE']))
		{
			$this->arParams['INLINE'] = 'N';
		}

		if(($this->arParams['EDIT'] ?? null) === 'Y')
		{
			$this->editMode = true;
		}

		if(!empty($this->arParams['DISABLE_CREATING_FILE_BY_CLOUD']))
		{
			$this->arParams['DISABLE_CREATING_FILE_BY_CLOUD'] = true;
		}
		else
		{
			$this->arParams['DISABLE_CREATING_FILE_BY_CLOUD'] = null;
		}

		if(!empty($this->arParams['DISABLE_LOCAL_EDIT']))
		{
			$this->arParams['DISABLE_LOCAL_EDIT'] = true;
		}
		else
		{
			$this->arParams['DISABLE_LOCAL_EDIT'] = null;
		}

		if(isset($this->arParams['ENABLE_AUTO_BINDING_VIEWER']))
		{
			$this->arParams['ENABLE_AUTO_BINDING_VIEWER'] = (bool)$this->arParams['ENABLE_AUTO_BINDING_VIEWER'];
		}
		else
		{
			$this->arParams['ENABLE_AUTO_BINDING_VIEWER'] = null;
		}

		$this->arParams['USE_TOGGLE_VIEW'] = (isset($this->arParams['USE_TOGGLE_VIEW']) && ($this->arParams['USE_TOGGLE_VIEW'] == 'Y' || $this->arParams['USE_TOGGLE_VIEW'] === true));
		if (isset($this->arParams['PARAMS']['USE_TOGGLE_VIEW']))
		{
			$this->arParams['PARAMS']['USE_TOGGLE_VIEW'] = $this->arParams['USE_TOGGLE_VIEW'];
		}

		return $this;
	}

	protected function getComponentSignedParameters()
	{
		$result = [];

		if ($this->arParams['USE_TOGGLE_VIEW'])
		{
			$result = [
				'MOBILE' => $this->arParams['MOBILE'] ?? null,
				'PARAMS' => [],
				'EXTENDED_PREVIEW' => $this->arParams['EXTENDED_PREVIEW'] ?? null,
				'INLINE' => $this->arParams['INLINE'],
				'USE_TOGGLE_VIEW' => $this->arParams['USE_TOGGLE_VIEW'],
			];

			foreach($this->arParams['PARAMS'] as $key => $value)
			{
				$allowedKeysList = [
					'arUserField',
					'INLINE',
					'DISABLE_MOD_ZIP',
					'DISABLE_LOCAL_EDIT',
					'MAX_SIZE',
					'THUMB_SIZE',
					'HTML_SIZE',
					'SIZE'
				];

				if (!in_array($key, $allowedKeysList))
				{
					continue;
				}

				if (
					$key == 'arUserField'
					&& is_array($value)
				)
				{
					$defaults = [
						'ENTITY_ID',
						'FIELD_NAME',
						'USER_TYPE_ID',
						'ENTITY_VALUE_ID',
						'VALUE',
						'VALUE_INLINE'
					];

					$value = array_intersect_key(
						$value, array_flip($defaults)
					);
				}

				$result['PARAMS'][$key] = $value;
			}
		}

		return $result;
	}

	protected function processActionDefault()
	{
		$this->arResult = [
			'DISABLE_LOCAL_EDIT' => $this->arParams['DISABLE_LOCAL_EDIT'],
			'FILES' => $this->loadFilesData(),
			'UID' => $this->getComponentId(),
		];

		if ($this->editMode)
		{
			// The edit form sends these ids back as they are, so saving the form keeps them in the field.
			$this->arResult['HIDDEN_FOREIGN_IDS'] = $this->hiddenForeignIds;
		}

		$this->arResult['SIGNED_PARAMS'] = $this->getComponentSignedParameters();;

		$driver = Driver::getInstance();

		$this->arResult['CLOUD_DOCUMENT'] = array();
		if($this->arParams['DISABLE_CREATING_FILE_BY_CLOUD'])
		{
			$this->arResult['CAN_CREATE_FILE_BY_CLOUD'] = false;
		}
		else
		{
			$this->arResult['CAN_CREATE_FILE_BY_CLOUD'] = Configuration::canCreateFileByCloud();
		}

		[$documentHandlerName, $documentHandlerCode, $isLocal] = $this->getConfigurationOfCloudDocument();
		if($documentHandlerCode)
		{
			$this->arResult['CLOUD_DOCUMENT'] = array(
				'DEFAULT_SERVICE' => $documentHandlerCode,
				'DEFAULT_SERVICE_LABEL' => $documentHandlerName,
				'IS_LOCAL' => $isLocal,
			);
			$this->arResult['DEFAULT_DOCUMENT_SERVICE_EDIT_NAME'] = $documentHandlerName;
			$this->arResult['DEFAULT_DOCUMENT_SERVICE_EDIT_CODE'] = $documentHandlerCode;
		}
		else
		{
			$documentHandlerCode = 'l';
		}

		$urlManager = $driver->getUrlManager();
		if($this->editMode)
		{
			$this->arResult['controlName'] = $this->arParams['PARAMS']['arUserField']['FIELD_NAME'];
			$this->arResult['SHARE_EDIT_ON_OBJECT_UF'] = Configuration::isEnabledDefaultEditInUf();

			$this->arResult['CREATE_BLANK_URL'] = $urlManager::getUrlToStartCreateUfFileByService('docx', $documentHandlerCode);
			$this->arResult['RENAME_FILE_URL'] = $urlManager::getUrlDocumentController('rename', array('document_action' => 'rename'));
			$this->arResult['UPLOAD_FILE_URL'] = $urlManager::getUrlToUploadUfFile();

			//now we show checkbox only if it's create post, etc.
			$this->arResult['DISK_ATTACHED_OBJECT_ALLOW_EDIT'] = empty($this->arResult['FILES']);
			$userFieldManager = Driver::getInstance()->getUserFieldManager();
			$this->arResult['INPUT_NAME_OBJECT_ALLOW_EDIT'] = $userFieldManager->getInputNameForAllowEditByEntityType($this->arParams['PARAMS']['arUserField']['ENTITY_ID']);
			$this->arResult['INPUT_NAME_TEMPLATE_VIEW'] = $userFieldManager->getInputNameForTemplateView($this->arParams['PARAMS']['arUserField']['ENTITY_ID']);


			$this->arResult['DOCUMENT_HANDLERS'] = [];
			if ($this->arResult['CAN_CREATE_FILE_BY_CLOUD'])
			{
				foreach ($this->getDocumentHandlersForEditingFile() as $handlerData)
				{
					$this->arResult['DOCUMENT_HANDLERS'][] = [
						'name' => $handlerData['name'],
						'code' => $handlerData['code'],
					];
				}
			}
		}

		foreach (GetModuleEvents("main", $this->arParams['PARAMS']['arUserField']["USER_TYPE_ID"], true) as $arEvent)
		{
			if (!ExecuteModuleEventEx($arEvent, array($this->arResult, $this->arParams)))
				return;
		}
		if(is_array($this->arParams['PARAMS']))
		{
			$this->arParams = array_merge($this->arParams, $this->arParams['PARAMS']);
		}

		if ($this->arParams['INLINE'] === 'Y' && !$this->editMode)
		{
			//we have to regenerate id, because it will be inline in the post and it's another group.
			foreach ($this->arResult['FILES'] as $file)
			{
				/** @var \Bitrix\Main\UI\Viewer\ItemAttributes $attr */
				$attr = $file['ATTRIBUTES_FOR_VIEWER'];
				$attr->setGroupBy(
					$attr->getGroupBy() . 'inline'
				);
			}
		}

		$this->arResult['ENABLED_MOD_ZIP'] = \Bitrix\Disk\ZipNginx\Configuration::isEnabled();
		if (!empty($this->arParams['DISABLE_MOD_ZIP']) && $this->arParams['DISABLE_MOD_ZIP'] === 'Y')
		{
			$this->arResult['ENABLED_MOD_ZIP'] = false;
		}
		if($this->arResult['ENABLED_MOD_ZIP'] && !$this->editMode)
		{
			$this->arResult['ATTACHED_IDS'] = array();
			$this->arResult['COMMON_SIZE'] = 0;
			$this->arResult['CAN_DOWNLOAD_ARCHIVE'] = true;

			foreach($this->arResult['FILES'] as $fileData)
			{
				if ($fileData['IS_MARK_DELETED'])
				{
					continue;
				}

				if (!$fileData['CAN_DOWNLOAD'])
				{
					$this->arResult['CAN_DOWNLOAD_ARCHIVE'] = false;
				}

				$this->arResult['ATTACHED_IDS'][] = $fileData['ID'];
				$this->arResult['COMMON_SIZE'] += $fileData['SIZE_BYTES'];
			}

			if ($this->arResult['CAN_DOWNLOAD_ARCHIVE'])
			{
				$this->arResult['DOWNLOAD_ARCHIVE_URL'] = $urlManager->getUrlUfController('downloadArchiveByEntity', array(
					'entity' => $this->arParams['PARAMS']['arUserField']['ENTITY_ID'],
					'entityId' => $this->arParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'],
					'fieldName' => $this->arParams['PARAMS']['arUserField']['FIELD_NAME'],
					'signature' => \Bitrix\Disk\Security\ParameterSigner::getEntityArchiveSignature(
						$this->arParams['PARAMS']['arUserField']['ENTITY_ID'],
						$this->arParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'],
						$this->arParams['PARAMS']['arUserField']['FIELD_NAME']
					),
				));
			}
		}

		$this->includeComponentTemplate($this->editMode ? 'edit' : 'show'.($this->arParams['INLINE'] === 'Y' ? '_inline' : ''));
	}

	private function loadFilesData()
	{
		if(empty($this->arParams['PARAMS']['arUserField']))
		{
			return array();
		}

		$userId = $this->getUser() instanceof \CUser? $this->getUser()->getId() : \Bitrix\Disk\Security\SecurityContext::GUEST_USER;

		$values = $this->arParams['PARAMS']['arUserField']['VALUE'];
		if(!is_array($this->arParams['PARAMS']['arUserField']['VALUE']))
		{
			$values = array($values);
		}
		$files = array();
		$driver = $this->getDriver();
		$urlManager = $driver->getUrlManager();
		$userFieldManager = $driver->getUserFieldManager();
		$isEnabledObjectLock = Configuration::isEnabledObjectLock();

		$scopeTokenService = $this->getScopeTokenService();

		$preparedFileItems = $this->prepareFileItems($values, $userFieldManager);
		$fileItems = $this->filterReadableFileItems(
			$preparedFileItems,
			$userFieldManager,
			$this->getForeignCheckUserId((int)$userId),
		);
		$this->hiddenForeignIds = $this->collectHiddenForeignIds($preparedFileItems, $fileItems);
		$securityContextsByFile = $this->preloadFileItemsDownloadAccess($fileItems, (int)$userId);
		$quickAccessByFile = $this->grantFileItemsQuickAccess(
			$fileItems,
			$securityContextsByFile,
			$scopeTokenService,
			(int)$userId,
		);
		$thumbnailUrls = $this->editMode ? [] : $this->loadThumbnailUrls($fileItems);

		foreach($values as $id)
		{
			[$type, $realValue] = FileUserType::detectType($id);
			if (empty($realValue) || $realValue <= 0)
			{
				continue;
			}

			if (empty($fileItems[$id]))
			{
				continue;
			}

			$attachedModel = $fileItems[$id]['attachedModel'];
			/** @var File $fileModel */
			$fileModel = $fileItems[$id]['fileModel'];

			$securityContext = $securityContextsByFile[spl_object_id($fileModel)] ?? null;

			if (!$securityContext)
			{
				continue;
			}

			if ($type == FileUserType::TYPE_NEW_OBJECT && !$fileModel->canRead($securityContext))
			{
				continue;
			}

			if ($attachedModel)
			{
				if(!$this->editMode)
				{
					$attachedModel->setOperableEntity(array(
						'ENTITY_ID' => $this->arParams['PARAMS']['arUserField']['ENTITY_ID'],
						'ENTITY_VALUE_ID' => $this->arParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'],
					));
				}

				$canDownload = $attachedModel->canDownload($userId);
			}
			else
			{
				$canDownload = $fileModel->canDownload($securityContext);
			}

			$name = $fileModel->getName();

			$quickAccessGetParam = [];
			$quickAccess = $quickAccessByFile[$id] ?? null;
			if ($quickAccess !== null)
			{
				$quickAccessGetParam['_esd'] = $quickAccess['encryptedScope'];
			}

			$downloadUrl = $canDownload
				? $urlManager->getUrlUfController('download', ['attachedId' => $id, ...$quickAccessGetParam])
				: null
			;

			$data = [
				'ID' => $id,
				'NAME' => $name,
				'CONVERT_EXTENSION' => DocumentHandler::isNeedConvertExtension($fileModel->getExtension()),
				'EDITABLE' => DocumentHandler::isEditable($fileModel->getExtension()),
				'CAN_UPDATE' => ($attachedModel ? $attachedModel->canUpdate($userId) : $fileModel->canUpdate($securityContext)),
				'IS_LOCKED' => false,
				'IS_MARK_DELETED' => $fileModel->isDeleted(),
				'CAN_RESTORE' => $fileModel->canRestore($securityContext),

				'FROM_EXTERNAL_SYSTEM' => $fileModel->getContentProvider() && $fileModel->getCreatedBy() == $userId,

				'EXTENSION' => $fileModel->getExtension(),
				'SIZE' => \CFile::formatSize($fileModel->getSize()),
				'SIZE_BYTES' => $fileModel->getSize(),
				'XML_ID' => $fileModel->getXmlId(),
				'FILE_ID' => $fileModel->getId(),

				'VIEW_URL' => $urlManager->getUrlToShowAttachedFileByService($id, 'gvdrive'),
				'EDIT_URL' => $urlManager->getUrlToStartEditUfFileByService($id, 'gdrive'),
				'DOWNLOAD_URL' => $downloadUrl,
				'CAN_DOWNLOAD' => $canDownload,
				'COPY_TO_ME_URL' => $canDownload
					? $urlManager->getUrlUfController('copyToMe', ['attachedId' => $id])
					: null,

				'DELETE_URL' => ''
			];

			if (\Bitrix\Disk\TypeFile::isImage($fileModel))
			{
				$data['PREVIEW_URL'] = (
					$attachedModel === null ?
						$urlManager->getUrlForShowFile($fileModel) :
						$urlManager->getUrlUfController('show', ['attachedId' => $id, ...$quickAccessGetParam])
				);

				$data['IMAGE'] = $fileModel->getFile();
			}
			elseif (isset($thumbnailUrls[$id]))
			{
				if ($thumbnailUrls[$id]['ready'])
				{
					$data['THUMBNAIL_URL'] = $thumbnailUrls[$id]['url'];
					$data['THUMBNAIL_KIND'] = $thumbnailUrls[$id]['kind'];
				}
				elseif (isset($thumbnailUrls[$id]['live']))
				{
					$data['THUMBNAIL_LIVE'] = $thumbnailUrls[$id]['live'];
				}
			}

			$sources = [];
			$videoSizes = [];
			if(!$this->editMode && \Bitrix\Disk\TypeFile::isVideo($fileModel))
			{
				if($fileModel->getView()->isHtmlAvailable())
				{
					$maxWidth = 560;
					$maxHeight = 480;
					if($fileModel->getView()->getId() > 0)
					{
						$previewPath = '';
						if($attachedModel === null)
						{
							$viewPath = array(
								$urlManager->getUrlForShowView($fileModel),
								$urlManager->getUrlForShowFile($fileModel)
							);
							if($fileModel->getPreviewId())
							{
								$previewPath = $urlManager->getUrlForShowPreview($fileModel);
							}
						}
						else
						{
							$videoParams = [
								'attachedId' => $id,
								'filename' => $fileModel->getName(),
								'viewId' => $fileModel->getView()->getId(),
								...$quickAccessGetParam,
							];

							$viewPath = [
								$urlManager->getUrlUfController('showView', $videoParams),
								$urlManager->getUrlUfController('show', $videoParams),
							];
							if($fileModel->getPreviewId())
							{
								$previewPath = $urlManager->getUrlUfController('showPreview', array('attachedId' => $id, 'viewId' => $fileModel->getView()->getId()));
							}
						}

						$sources = $fileModel->getView()->getSources($viewPath);
						$videoSizes = $fileModel->getView()->getSizes($maxWidth, $maxHeight);

						$data["VIDEO"] = $fileModel->getView()->render(array(
							'IS_MOBILE_APP' => ($this->getTemplateName() == 'mobile'),
							'PATH' => $viewPath,
							'AUTOSTART' => 'N',
							'AUTOSTART_ON_SCROLL' => 'Y',
							'IFRAME' => 'N',
							'LAZYLOAD' => 'Y',
							'PREVIEW' => $previewPath,
							'WIDTH' => $maxWidth,
							'HEIGHT' => $maxHeight,
						));
						$data["VIDEO"] = str_replace("\n", "", $data["VIDEO"]);
					}
					elseif($fileModel->getView()->isShowTransformationInfo())
					{
						$data['VIDEO'] = $fileModel
							->getView()
							->renderTransformationInProcessMessage([
								'ATTACHED_OBJECT' => $attachedModel,
								'FILE' => $fileModel,
							])
						;
						$data['VIDEO'] = str_replace("\n", '', $data['VIDEO']);
					}
				}
			}

			if(TypeFile::isVideo($fileModel) && $fileModel->getView()->getEditorTypeFile())
			{
				$data['TYPE_FILE'] = $fileModel->getView()->getEditorTypeFile();
			}

			if ($data['IS_MARK_DELETED'] && $data['CAN_RESTORE'])
			{
				$data['TRASHCAN_URL'] = $urlManager->getUrlFocusController('showObjectInTrashCanGrid', array(
					'objectId' => $fileModel->getId(),
				));
			}

			if($this->editMode)
			{
				$data['STORAGE'] = $fileModel->getStorage()->getProxyType()->getTitleForCurrentUser() . ' / ' . $fileModel->getParent()->getName();
			}
			elseif(!$this->editMode && $attachedModel)
			{
				$data['CURRENT_USER_IS_OWNER'] = $attachedModel->getCreatedBy() == $userId;
				$data['ALLOW_AUTO_COMMENT'] = $attachedModel->getAllowAutoComment();

				if($isEnabledObjectLock && $fileModel->getLock())
				{
					$data['CREATED_BY'] = $fileModel->getLock()->getCreatedBy();
					$data['IS_LOCKED'] = true;
					$data['IS_LOCKED_BY_SELF'] = $userId == $fileModel->getLock()->getCreatedBy();

				}

				$sourceUrl = $downloadUrl ?? $urlManager->getUrlUfController('show', [
					'attachedId' => $attachedModel->getId(),
					...$quickAccessGetParam,
				]);

				$sourceUri = new Uri($sourceUrl);

				$groupId = $this->componentId;
				if (!$this->editMode)
				{
					$groupId = $this->arParams['PARAMS']['arUserField']['ENTITY_ID'] . $this->arParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'];
				}

				$attr = $this->buildItemAttributes($attachedModel, $sourceUri)
					->setTitle($attachedModel->getName())
					->setGroupBy($groupId)
					->setDownloadDisabled(!$canDownload)
				;

				if ($canDownload)
				{
					$attr->addAction([
						'type' => 'download',
					]);
				}

				if (!empty($sources) && method_exists($attr, 'setSources'))
				{
					$attr->setSources($sources);
					if (!empty($videoSizes))
					{
						$attr->setWidth($videoSizes['WIDTH']);
						$attr->setHeight($videoSizes['HEIGHT']);
					}
				}

				if (!$this->arParams['DISABLE_LOCAL_EDIT'] && $canDownload)
				{
					$attr->addAction([
						'type' => 'copyToMe',
						'text' => Loc::getMessage('DISK_UF_ACTION_SAVE_TO_OWN_FILES'),
						'action' => 'BX.Disk.Viewer.Actions.runActionCopyToMe',
						'params' => [
							'attachedObjectId' => $attachedModel->getId(),
						],
						'extension' => 'disk.viewer.actions',
						'buttonIconClass' => 'ui-btn-icon-cloud',
						'attrs' => [
							'data-testid' => 'disk-uf-file-copy-to-me-viewer-action',
						],
					]);
				}

				$file = $attachedModel->getObject();
				$isBoard = $file && (int)$file->getTypeFile() === TypeFile::FLIPCHART;
				$supportsUnifiedLink = $file && $file->supportsUnifiedLink();
				$canUpdate = $data['CAN_UPDATE'] && !$this->arParams['DISABLE_LOCAL_EDIT'];

				if ($supportsUnifiedLink)
				{
					$unifiedLinkOptions = [];

					if ($isBoard)
					{
						$unifiedLinkOptions['additionalQueryParams'] = ['c_element' => 'docs_attach'];
					}

					$attr->setUnifiedLinkOptions($unifiedLinkOptions);

					if ($isBoard && $canUpdate)
					{
						$openUrl = $this->getUrlManager()->getUrlForViewAttachedBoard(
							file: $file,
							attachedFileId: (int)$attachedModel->getId(),
							c_element: 'docs_attach',
						);

						$attr->addAction([
							'type' => 'edit',
							'buttonIconClass' => ' ',
							'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
							'params' => [
								'attachedObjectId' => $attachedModel->getId(),
								'url' => $openUrl,
							],
						]);
					}
					elseif ($canUpdate && $data['EDITABLE'])
					{
						$editUnifiedLink = $urlManager->getUnifiedEditLink($file, [
							'attachedId' => $attachedModel->getId(),
						]);
						$attr
							->addAction([
								'type' => 'edit',
								'buttonIconClass' => ' ',
								'action' => "BX.Disk.Viewer.Actions.openUnifiedLink",
								'params' => [
									'unifiedLinkToOpen' => $editUnifiedLink,
								],
							])
						;
					}
				}
				else
				{
					if ($isBoard)
					{
						$openUrl = $this->getUrlManager()->getUrlForViewAttachedBoard($file, (int)$attachedModel->getId(), false, 'docs_attach');

						$attr->addAction([
							'type' => 'open',
							'buttonIconClass' => ' ',
							'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
							'params' => [
								'attachedObjectId' => $attachedModel->getId(),
								'url' => $openUrl,
							],
						]);

						$attr->addAction([
							'type' => 'edit',
							'buttonIconClass' => ' ',
							'action' => 'BX.Disk.Viewer.Actions.openInNewTab',
							'params' => [
								'attachedObjectId' => $attachedModel->getId(),
								'url' => $openUrl,
							],
						]);
					}

					if ($canUpdate)
					{
						$documentName = \CUtil::JSEscape($attachedModel->getName());
						$items = [];
						if ($data['EDITABLE'])
						{
							foreach ($this->getDocumentHandlersForEditingFile() as $handlerData)
							{
								$items[] = [
									'text' => $handlerData['name'],
									'onclick' => "BX.Disk.Viewer.Actions.runActionEdit({name: '{$documentName}', attachedObjectId: {$attachedModel->getId()}, serviceCode: '{$handlerData['code']}'})",
								];
							}
						}

						$attr->addAction([
							'type' => 'edit',
							'buttonIconClass' => ' ',
							'action' => 'BX.Disk.Viewer.Actions.runActionDefaultEdit',
							'params' => [
								'attachedObjectId' => $attachedModel->getId(),
								'name' => $documentName,
								'dependsOnService' => $items ? null : LocalDocumentController::getCode(),
							],
							'items' => $items,
						]);
					}
				}

				$data['ATTRIBUTES_FOR_VIEWER'] = $attr;
			}
			$files[] = $data;
		}
		unset($id);

		return $files;
	}

	protected function getDriver()
	{
		return Driver::getInstance();
	}

	protected function getScopeTokenService()
	{
		return ServiceLocator::getInstance()->get('disk.scopeTokenService');
	}

	protected function prepareFileItems(array $values, $userFieldManager): array
	{
		$newObjectIds = [];
		$attachedObjectIds = [];
		$normalizedValues = [];

		foreach ($values as $id)
		{
			[$type, $realValue] = FileUserType::detectType($id);
			$realValue = (int)$realValue;

			if ($realValue <= 0)
			{
				continue;
			}

			$normalizedValues[$id] = [
				'type' => $type,
				'realValue' => $realValue,
			];

			if ($type == FileUserType::TYPE_NEW_OBJECT)
			{
				$newObjectIds[] = $realValue;
			}
			else
			{
				$attachedObjectIds[] = $realValue;
			}
		}

		$userFieldManager->loadBatchAttachedObject($attachedObjectIds);
		$newFileModels = $this->loadNewFileModels($newObjectIds);
		$fileItems = [];

		foreach ($normalizedValues as $id => $value)
		{
			if ($value['type'] == FileUserType::TYPE_NEW_OBJECT)
			{
				$fileModel = $newFileModels[$value['realValue']] ?? null;
				if ($fileModel instanceof File)
				{
					$fileItems[$id] = [
						'attachedModel' => null,
						'fileModel' => $fileModel,
					];
				}

				continue;
			}

			$attachedModel = $userFieldManager->getAttachedObjectById($value['realValue']);
			if (!$attachedModel instanceof AttachedObject)
			{
				continue;
			}

			$fileModel = $attachedModel->getFile();
			if (!$fileModel instanceof File)
			{
				continue;
			}

			$fileItems[$id] = [
				'attachedModel' => $attachedModel,
				'fileModel' => $fileModel,
			];
		}

		return $fileItems;
	}

	/**
	 * Thumbnails of the attached videos, documents and svg by item id: the thumbnail of the b_file of the version
	 * the attachment shows. The attachments still without a thumbnail are queued.
	 *
	 * @return array<array-key, array> thumbnail URL, readiness and optional live identity by item id
	 */
	protected function loadThumbnailUrls(array $fileItems): array
	{
		try
		{
			$kindResolver = new ThumbnailKindResolver();
			$sources = [];
			foreach ($fileItems as $id => $fileItem)
			{
				$attachedModel = $fileItem['attachedModel'] ?? null;
				$fileModel = $fileItem['fileModel'] ?? null;
				if (!$attachedModel instanceof AttachedObject || !$fileModel instanceof File)
				{
					continue;
				}

				$version = $attachedModel->isSpecificVersion() ? $attachedModel->getVersion() : null;
				if ($attachedModel->isSpecificVersion() && $version === null)
				{
					continue;
				}

				$shown = $version ?? $fileModel;
				$name = (string)$shown->getName();
				$kind = $kindResolver->resolve($name);
				if ($kind === null)
				{
					continue;
				}

				$sources[$id] = [
					'fileId' => (int)$shown->getFileId(),
					'objectId' => (int)$fileModel->getRealObjectId(),
					'name' => $name,
					'size' => (int)$shown->getSize(),
					'isDeleted' => $fileModel->isDeleted(),
					'kind' => $kind->value,
				];
			}

			if (empty($sources))
			{
				return [];
			}

			$provider = new ThumbnailProvider();
			$previewImageIds = $provider->getPreviewImageIds(array_column($sources, 'fileId'));
			$pending = [];
			$tags = [];
			foreach ($sources as $id => $source)
			{
				if (isset($previewImageIds[$source['fileId']]) || $source['kind'] !== 'document')
				{
					continue;
				}

				$attachedModel = $fileItems[$id]['attachedModel'];
				$fileModel = $fileItems[$id]['fileModel'];
				if ($source['isDeleted'] || (Configuration::isEnabledObjectLock() && $fileModel->getLock()))
				{
					continue;
				}

				if (!$attachedModel->hasOwnerParameters())
				{
					$attachedModel->setOperableEntity([
						'ENTITY_ID' => $this->arParams['PARAMS']['arUserField']['ENTITY_ID'] ?? '',
						'ENTITY_VALUE_ID' => $this->arParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'] ?? 0,
					]);
				}
				if (!$attachedModel->canRead((int)$this->getUser()->getId()))
				{
					continue;
				}

				$tags[] = new \Bitrix\Disk\Realtime\Tags\FileThumbnailTag($source['objectId'], $source['fileId']);
				$pending[] = $source['fileId'];
				$sources[$id]['live'] = true;
			}
			if ($tags !== [])
			{
				\Bitrix\Disk\Realtime\Tags\FileThumbnailTag::subscribeMulti((int)$this->getUser()->getId(), $tags);
				// Recheck after subscription to cover a callback between the first read and the watch.
				$previewImageIds += $provider->getPreviewImageIds($pending);
			}
			$urlManager = $this->getDriver()->getUrlManager();
			$urls = [];
			$lazyCandidates = [];
			foreach ($sources as $id => $source)
			{
				$url = $urlManager->getUrlUfController(
					'showPreview',
					['attachedId' => $id, 'contentId' => $source['fileId']],
				);
				if (isset($previewImageIds[$source['fileId']]))
				{
					$urls[$id] = [
						// the content of the shown version in the url: the browser keeps a thumbnail for a day
						'url' => $url,
						'kind' => $source['kind'],
						'ready' => true,
					];
				}
				elseif (!$source['isDeleted'])
				{
					$lazyCandidates[] = $source;
					if (!empty($source['live']))
					{
						$urls[$id] = [
							'url' => $url,
							'kind' => $source['kind'],
							'ready' => false,
							'live' => [
								'attachedId' => (int)$fileItems[$id]['attachedModel']->getId(),
								'objectId' => $source['objectId'],
								'contentId' => $source['fileId'],
								'url' => $url,
							],
						];
					}
				}
			}

			if (!empty($lazyCandidates))
			{
				ServiceLocator::getInstance()->get(ThumbnailQueueService::class)->enqueueLazy($lazyCandidates);
			}

			return $urls;
		}
		catch (\Throwable $exception)
		{
			LoggerFactory::create('thumbnail', feature: 'thumbnail')->error(
				'Thumbnails of the attachments could not be read: {message}',
				['message' => $exception->getMessage()],
			);

			return [];
		}
	}

	/**
	 * Drops attached objects of other entities which the viewer cannot read, so that neither their data
	 * nor quick access to them gets to the template. New objects are checked later by their own rights.
	 * Only fields whose connector supports foreign connectors may hold such objects, others are kept as is.
	 *
	 * @param array $fileItems Items by value of the field, see prepareFileItems().
	 * @param UserFieldManager $userFieldManager User field manager.
	 * @param int $viewerId Id of user whose rights are checked.
	 * @return array
	 */
	protected function filterReadableFileItems(
		array $fileItems,
		UserFieldManager $userFieldManager,
		int $viewerId,
	): array
	{
		$userField = $this->arParams['PARAMS']['arUserField'];
		$entityType = (string)($userField['ENTITY_ID'] ?? '');
		if (!$userFieldManager->supportsForeignAttachedObjects($entityType))
		{
			return $fileItems;
		}

		$entityId = (int)($userField['ENTITY_VALUE_ID'] ?? 0);
		foreach ($fileItems as $id => $fileItem)
		{
			$attachedModel = $fileItem['attachedModel'] ?? null;
			if (
				$attachedModel instanceof AttachedObject
				&& !$userFieldManager->canUseAttachedObject($attachedModel, $entityType, $entityId, $viewerId)
			)
			{
				unset($fileItems[$id]);
			}
		}

		return $fileItems;
	}

	/**
	 * Ids of attached objects of the field which filterReadableFileItems() dropped. Only bare ids are returned:
	 * nothing about the files themselves goes to the template.
	 *
	 * @param array $fileItems Items before the filter.
	 * @param array $readableFileItems Items after the filter.
	 * @return int[]
	 */
	protected function collectHiddenForeignIds(array $fileItems, array $readableFileItems): array
	{
		$ids = [];
		foreach (array_diff_key($fileItems, $readableFileItems) as $fileItem)
		{
			$attachedModel = $fileItem['attachedModel'] ?? null;
			if ($attachedModel instanceof AttachedObject)
			{
				$ids[] = (int)$attachedModel->getId();
			}
		}

		return array_values(array_unique(array_filter($ids)));
	}

	/**
	 * The mail template shows files to its recipient, so the rights of the recipient are checked there.
	 */
	protected function getForeignCheckUserId(int $currentUserId): int
	{
		return UserFieldManager::resolveViewerId((string)$this->getTemplateName(), $this->arParams, $currentUserId);
	}

	protected function loadNewFileModels(array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(array_map('intval', $objectIds))));

		if (empty($objectIds))
		{
			return [];
		}

		$fileModels = [];

		foreach (File::loadBatchById($objectIds, ['STORAGE']) as $fileModel)
		{
			if ($fileModel instanceof File)
			{
				$fileModels[(int)$fileModel->getId()] = $fileModel;
			}
		}

		return $fileModels;
	}

	protected function preloadFileItemsDownloadAccess(array $fileItems, int $userId): array
	{
		$fileModels = [];

		foreach ($fileItems as $fileItem)
		{
			$fileModel = $fileItem['fileModel'] ?? null;

			if ($fileModel instanceof File)
			{
				$fileModels[] = $fileModel;
			}
		}

		if (empty($fileModels))
		{
			return [];
		}

		/** @var DownloadAccess $downloadAccess */
		$downloadAccess = ServiceLocator::getInstance()->get(DownloadAccess::class);
		$downloadAccess->preload($fileModels);

		return DownloadAccess::preloadForFilesBySecurityContext($fileModels, $userId);
	}

	/**
	 * Grants quick access to the attached files in one batch, so that their metadata goes to the storage
	 * in one round trip instead of one per file. Only files the listing goes on to show are granted.
	 * An attachment with owner parameters is granted only when its provider lets the user read it:
	 * the user field accepts any attachment of the same connector class and entity id, whatever its parameters.
	 *
	 * @return array<array-key, array|null> Result of ScopeTokenService::grantAccessWithScope() by item id
	 */
	protected function grantFileItemsQuickAccess(
		array $fileItems,
		array $securityContextsByFile,
		ScopeTokenService $scopeTokenService,
		int $userId,
	): array
	{
		$objectsWithScopes = [];

		foreach ($fileItems as $id => $fileItem)
		{
			$attachedModel = $fileItem['attachedModel'] ?? null;
			$fileModel = $fileItem['fileModel'] ?? null;

			if (
				$attachedModel instanceof AttachedObject
				&& $fileModel instanceof File
				&& isset($securityContextsByFile[spl_object_id($fileModel)])
			)
			{
				$scope = $scopeTokenService->getTokenScopeByAttachedObject($attachedModel);
				if ($scope === null)
				{
					continue;
				}

				if ($attachedModel->hasOwnerParameters() && !$attachedModel->canRead($userId))
				{
					continue;
				}

				$objectsWithScopes[$id] = [$attachedModel, $scope];
			}
		}

		if (empty($objectsWithScopes))
		{
			return [];
		}

		return $scopeTokenService->grantAccessWithScopes($objectsWithScopes);
	}

	private function buildItemAttributes(\Bitrix\Disk\AttachedObject $attachedObject, Uri $sourceUri)
	{
		if ($attachedObject->getExtra()->get('FILE_CONTENT_TYPE'))
		{
			$attributes = FileAttributes::buildByFileData(
				[
					'ID' => $attachedObject->getFileId(),
					'CONTENT_TYPE' => $attachedObject->getExtra()->get('FILE_CONTENT_TYPE'),
					'WIDTH' => (int)$attachedObject->getExtra()->get('FILE_WIDTH'),
					'HEIGHT' => (int)$attachedObject->getExtra()->get('FILE_HEIGHT'),
					'ORIGINAL_NAME' => $attachedObject->getName(),
					'FILE_SIZE' => (int)$attachedObject->getExtra()->get('FILE_SIZE'),
					FileAttributes::KEY_FILE_OBJECT => $attachedObject->getFile(),
				],
				$sourceUri,
			);

			$attributes
				->setObjectId($attachedObject->getObjectId())
				->setAttachedObjectId($attachedObject->getId())
			;

			return $attributes;
		}

		return FileAttributes::tryBuildByFileId($attachedObject->getFileId(), $sourceUri, $attachedObject->getFile())
			->setObjectId($attachedObject->getObjectId())
			->setAttachedObjectId($attachedObject->getId())
		;
	}

	/**
	 * @return \Bitrix\Disk\Document\DocumentHandler[]
	 */
	private function listCloudHandlersForCreatingFile()
	{
		if (!\Bitrix\Disk\Configuration::canCreateFileByCloud())
		{
			return array();
		}

		return array_values(Driver::getInstance()->getDocumentHandlersManager()->getHandlersForCreatingFile());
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

	/**
	 * @return array
	 * @throws \Bitrix\Main\NotImplementedException
	 * @throws \Bitrix\Main\SystemException
	 */
	protected function getConfigurationOfCloudDocument()
	{
		static $documentHandlerName = null;
		static $documentHandlerCode = null;
		static $isLocal = null;

		if ($documentHandlerName === null && Configuration::canCreateFileByCloud())
		{
			$documentServiceCode = \Bitrix\Disk\UserConfiguration::getDocumentServiceCode();
			if (!$documentServiceCode)
			{
				$documentServiceCode = LocalDocumentController::getCode();
			}
			if ($this->arParams['DISABLE_LOCAL_EDIT'] && LocalDocumentController::isLocalService($documentServiceCode))
			{
				$documentServiceCode = GoogleHandler::getCode();
			}
			if (LocalDocumentController::isLocalService($documentServiceCode))
			{
				$documentHandlerName = LocalDocumentController::getName();
				$documentHandlerCode = LocalDocumentController::getCode();
				$isLocal = true;
			}
			else
			{
				$defaultDocumentHandler = Driver::getInstance()->getDocumentHandlersManager()->getDefaultServiceForCurrentUser();
				if ($defaultDocumentHandler)
				{
					$documentHandlerName = $defaultDocumentHandler::getName();
					$documentHandlerCode = $defaultDocumentHandler::getCode();
					$isLocal = false;
				}
			}
		}

		return [$documentHandlerName, $documentHandlerCode, $isLocal];
	}

	public function toggleViewTypeAction(array $params = [])
	{

		$viewType = (isset($params['viewType']) ? $params['viewType'] : '');
		if (!in_array($viewType, $this->getViewTypesList()))
		{
			$viewType = self::VIEW_TYPE_WEB;
		}

		$componentParams = $this->arParams;
		$componentParams['CONTROLLER_HIT'] = 'Y';
		$componentParams['PARAMS']['LAZYLOAD'] = 'N';

		if (
			isset($componentParams['PARAMS'])
			&& isset($componentParams['PARAMS']['MOBILE'])
			&& $componentParams['PARAMS']['MOBILE'] == 'Y'
			&& !defined('BX_MOBILE')
		)
		{
			define('BX_MOBILE', true);
		}

		if (
			isset($componentParams['PARAMS'])
			&& isset($componentParams['PARAMS']['arUserField'])
			&& !empty($componentParams['PARAMS']['arUserField']['ENTITY_ID'])
			&& !empty($componentParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'])
		)
		{
			\Bitrix\Disk\Uf\FileUserType::setTemplateType([
				'ENTITY_ID' => $componentParams['PARAMS']['arUserField']['ENTITY_ID'],
				'ENTITY_VALUE_ID' => $componentParams['PARAMS']['arUserField']['ENTITY_VALUE_ID'],
				'VALUE' =>  (in_array($viewType, $this->getGridViewTypesList()) ? $viewType : 'gallery')
			]);
		}

		return new \Bitrix\Main\Engine\Response\Component('bitrix:disk.uf.file', $viewType, $componentParams);
	}
}
