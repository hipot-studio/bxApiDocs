<?php

namespace Bitrix\Disk\Controller\Integration;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Controller\OnlyOffice;
use Bitrix\Disk\Controller\Vibeoffice;
use Bitrix\Disk\Document;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Document\DocumentResolveContext;
use Bitrix\Disk\Document\Vibeoffice\VibeofficeHandler;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\FileLink;
use Bitrix\Disk\Infrastructure\Controller\DocumentCreationErrorPage;
use Bitrix\Disk\Internal\Service\Document\OfficeEditorAvailability;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\RightsManager;
use Bitrix\Disk\Sharing;
use Bitrix\Call\Call;
use Bitrix\Im\Disk\Sender;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\Router;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Response;
use Bitrix\Main\Web\Uri;

final class MessengerCall extends Engine\Controller
{
	/** @var Vibeoffice[] */
	private array $forwardedVibeofficeControllers = [];

	public function configureActions()
	{
		return [
			'createResumeByTemplate' => [
				'+prefilters' => [
					new Engine\ActionFilter\B24Feature("disk_im_call_resume"),
					new HttpMethod([HttpMethod::METHOD_GET, HttpMethod::METHOD_POST]),
				]
			],
			'selectTemplateOrOpenExisting' => [
				'+prefilters' => [
					new Engine\ActionFilter\B24Feature("disk_im_call_resume"),
				]
			],
			'createDocumentInCall' => [
				'-prefilters' => [Csrf::class],
				'+prefilters' => [
					new HttpMethod([HttpMethod::METHOD_GET, HttpMethod::METHOD_POST])
				],
			],
			'selectTemplate' => ['-prefilters' => [Csrf::class]],
		];
	}

	public function forward($controller, string $actionName, ?array $parameters = null)
	{
		if ($controller === Vibeoffice::class)
		{
			$controller = new Vibeoffice();
		}
		if ($controller instanceof Vibeoffice)
		{
			$this->forwardedVibeofficeControllers[spl_object_id($controller)] = $controller;
		}

		return parent::forward($controller, $actionName, $parameters);
	}

	public function finalizeResponse(Response $response)
	{
		parent::finalizeResponse($response);
		$controllers = $this->forwardedVibeofficeControllers;
		$this->forwardedVibeofficeControllers = [];
		foreach ($controllers as $controller)
		{
			$controller->finalizeResponse($response);
		}
	}

	public function getAutoWiredParameters()
	{
		$autoWiredParameters = parent::getAutoWiredParameters();
		$autoWiredParameters[] = new ExactParameter(
			Call::class,
			'call',
			function ($className, $callUuid = '')
			{
				if ($this->getRequest()->isPost())
				{
					$sourceParametersList = $this->getSourceParametersList()[0];
				}
				else
				{
					$sourceParametersList = $this->getSourceParametersList()[1];
				}

				$call = null;
				if (!empty($sourceParametersList['callUuid']))
				{
					$call = Call::loadWithUuid((string)$sourceParametersList['callUuid']);
				}
				elseif (!empty($sourceParametersList['callId']))
				{
					$call = Call::loadWithId((int)$sourceParametersList['callId']);
				}
				if (!$call)
				{
					return null;
				}

				$associatedEntity = $call->getAssociatedEntity();
				if (!$associatedEntity?->checkAccess($this->getCurrentUser()->getId()))
				{
					return null;
				}

				return $call;
			}
		);

		return $autoWiredParameters;
	}

	protected function processBeforeAction(Action $action)
	{
		if (!OfficeEditorAvailability::isAvailable())
		{
			$this->addError(new Error('Document editing service is not configured.'));

			return false;
		}

		if (
			!Document\Vibeoffice\Feature::servesPortalEditing()
			&& !(new Document\OnlyOffice\Bitrix24Scenario())->canUseView()
		)
		{
			$this->addError(new Error('Feature is not available.'));

			return false;
		}

		if (!Loader::includeModule('im'))
		{
			$this->addError(new Error("Required module 'im' was not found"));

			return false;
		}

		if (!Loader::includeModule('call'))
		{
			$this->addError(new Error("Required module 'call' was not found"));

			return false;
		}

		return parent::processBeforeAction($action);
	}

	public function listResumesInChatByCallAction(Call $call): array
	{
		return $this->listResumesInChatAction($call->getChatId());
	}

	public function listResumesInChatAction(int $chatId): array
	{
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		[$className, $moduleId] = $userFieldManager->getConnectorDataByEntityType('im_call');

		$filter = [
			'=OBJECT.DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
			'=OBJECT.CODE' => Document\OnlyOffice\Templates\CreateDocumentByCallTemplateScenario::CODE_RESUME,
			'=ENTITY_TYPE' => $className,
			'=MODULE_ID' => $moduleId,
			'=CALL.CHAT_ID' => $chatId,
		];
		$attachedObjects = AttachedObject::getModelList(
			[
				'filter' => $filter,
				'runtime' => [
					new Reference('CALL',
						\Bitrix\Call\Model\CallTable::class,
						Join::on('this.ENTITY_ID', 'ref.ID'),
					),
				],
				'with' => [
					'OBJECT',
				],
				'limit' => 5,
				'order' => [
					'ID' => 'DESC',
				],
			]
		);

		$resumes = [];
		$culture = Context::getCurrent()->getCulture();
		$currentUserId = $this->getCurrentUser()->getId();
		foreach ($attachedObjects as $attachedObject)
		{
			if ($attachedObject->canRead($currentUserId))
			{
				$resumes[] = [
					'id' => $attachedObject->getId(),
					'object' => [
						'id' => $attachedObject->getObjectId(),
						'name' => $attachedObject->getName(),
						'createDate' => $attachedObject->getCreateTime()->toUserTime()->format($culture->getShortDateFormat()),
					],
					'links' => [
						'edit' => $this->getUrlToEditAttachedObject($attachedObject),
						'view' => $this->getUrlToViewAttachedObject($attachedObject),
					],
				];
			}
		}

		return [
			'resumes' => $resumes,
		];
	}

	public function selectTemplateOrOpenExistingAction(Call $call): array
	{
		$attachedObject = $this->findResumeInCall($call);
		if ($attachedObject)
		{
			return [
				'document' => [
					'urlToEdit' => $this->getUrlToEditAttachedObject($attachedObject),
				]
			];
		}
		else
		{
			/** @see \DiskFileEditorTemplatesController::getSliderContentAction */
			$url = UrlManager::getInstance()->create('getSliderContent', [
				'c' => 'bitrix:disk.file.editor-templates',
				'mode' => Router::COMPONENT_MODE_AJAX,
				'callId' => $call->getId(),
			]);

			return [
				'template' => [
					'urlToSelect' => $url,
				]
			];
		}
	}

	/**
	 * Single engine-selection seam (the same one controller-dispatch #1 / unified-link #2 use):
	 * an office open arrives under the 'onlyoffice' code and, with vibeoffice enabled on the portal,
	 * is translated to the {@see VibeofficeHandler}; otherwise the OnlyOffice handler is returned as
	 * is (zero regression). The object context is a no-op here (it does not affect the choice) but is
	 * passed to honour the single resolver signature. {@see AttachedObject::getObjectId()} / getId()
	 * return ORM ids as strings, so the null-safe (int) cast is required for the ?int context params.
	 */
	protected function resolveDocumentHandler(AttachedObject $attachedObject): ?DocumentHandler
	{
		return Driver::getInstance()->getDocumentHandlersManager()->resolveEffectiveHandler(
			'onlyoffice',
			DocumentResolveContext::forObject(
				(int)$attachedObject->getObjectId(),
				(int)$attachedObject->getId(),
			),
		);
	}

	protected function getUrlToEditAttachedObject(AttachedObject $attachedObject): Uri
	{
		if ($this->resolveDocumentHandler($attachedObject) instanceof VibeofficeHandler)
		{
			/** @see Vibeoffice::loadDocumentEditorAction() */
			return UrlManager::getInstance()->createByController(new Vibeoffice(), 'loadDocumentEditor', [
				'attachedObjectId' => $attachedObject->getId(),
				'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
			]);
		}

		/** @see OnlyOffice::loadDocumentEditorAction() */
		return UrlManager::getInstance()->createByController(new OnlyOffice(), 'loadDocumentEditor', [
			'attachedObjectId' => $attachedObject->getId(),
			'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
		]);
	}

	protected function getUrlToViewAttachedObject(AttachedObject $attachedObject): Uri
	{
		if ($this->resolveDocumentHandler($attachedObject) instanceof VibeofficeHandler)
		{
			/** @see Vibeoffice::loadDocumentViewerAction() */
			return UrlManager::getInstance()->createByController(new Vibeoffice(), 'loadDocumentViewer', [
				'attachedObjectId' => $attachedObject->getId(),
				'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
			]);
		}

		/** @see OnlyOffice::loadDocumentViewerAction() */
		return UrlManager::getInstance()->createByController(new OnlyOffice(), 'loadDocumentViewer', [
			'attachedObjectId' => $attachedObject->getId(),
			'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
		]);
	}

	protected function forwardToEditAttachedObject(AttachedObject $attachedObject)
	{
		if ($this->resolveDocumentHandler($attachedObject) instanceof VibeofficeHandler)
		{
			/** @see Vibeoffice::loadDocumentEditorAction() */
			return $this->forward(Vibeoffice::class, 'loadDocumentEditor', [
				'attachedObjectId' => $attachedObject->getId(),
				'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
			]);
		}

		/** @see OnlyOffice::loadDocumentEditorAction() */
		return $this->forward(OnlyOffice::class, 'loadDocumentEditor', [
			'attachedObjectId' => $attachedObject->getId(),
			'editorMode' => Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT,
		]);
	}

	protected function findResumeInCall(Call $call): ?AttachedObject
	{
		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		[$className, $moduleId] = $userFieldManager->getConnectorDataByEntityType('im_call');

		$attachedObject = AttachedObject::load(
			[
				'=MODULE_ID' => $moduleId,
				'=ENTITY_TYPE' => $className,
				'=ENTITY_ID' => $call->getId(),
				'=OBJECT.CODE' => Document\OnlyOffice\Templates\CreateDocumentByCallTemplateScenario::CODE_RESUME,
			],
			['OBJECT']
		);

		if (!$attachedObject || !$attachedObject->getFile())
		{
			return null;
		}

		return $attachedObject;
	}

	public function createResumeByTemplateAction(Call $call, int $templateId)
	{
		$attachedObject = $this->findResumeInCall($call);
		if ($attachedObject)
		{
			return $this->forwardToEditAttachedObject($attachedObject);
		}

		$documentByCallTemplateScenario = new Document\OnlyOffice\Templates\CreateDocumentByCallTemplateScenario(
			$this->getCurrentUser()->getId(),
			$call,
			Context::getCurrent()->getLanguage()
		);

		$result = $documentByCallTemplateScenario->create($templateId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		/** @var File $newFile */
		$newFile = $result->getData()['file'];

		$attachedObject = $this->attachFileToCall($call, $newFile);
		if (!$attachedObject)
		{
			return null;
		}

		return [
			'document' => [
				'urlToEdit' => $this->getUrlToEditAttachedObject($attachedObject),
			],
		];
	}

	public function createDocumentInCallAction(Call $call, string $typeFile)
	{
		//create document and attach to call
		$createBlankDocumentScenario = new Document\OnlyOffice\CreateBlankDocumentScenario(
			$this->getCurrentUser()->getId(),
			Context::getCurrent()->getLanguage()
		);

		$result = $createBlankDocumentScenario->createBlankInDefaultFolder($typeFile);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return DocumentCreationErrorPage::forRequest(
				$this->getRequest(),
				$result->getErrorCollection()->getErrorByCode(
					Document\OnlyOffice\CreateBlankDocumentScenario::ERROR_ACCESS_DENIED,
				),
			);
		}

		/** @var File $newFile */
		$newFile = $result->getData()['file'];

		$attachedObject = $this->attachFileToCall($call, $newFile);
		if (!$attachedObject)
		{
			return null;
		}

		return $this->forwardToEditAttachedObject($attachedObject);
	}

	protected function attachFileToCall(Call $call, File $newFile): ?AttachedObject
	{
		$userId = $this->getCurrentUser()->getId();
		$chatId = $call->getAssociatedEntity()->getChatId();

		$text = Loc::getMessage("DISK_INTEGRATION_IM_CALL_CALL_DOCUMENT_CREATED");
		if ($newFile->getCode() === Document\OnlyOffice\Templates\CreateDocumentByCallTemplateScenario::CODE_RESUME)
		{
			$text = Loc::getMessage("DISK_INTEGRATION_IM_CALL_CALL_RESUME_CREATED_MSGVER_1");
		}

		$result = Sender::sendFileToChat(
			$newFile,
			$chatId,
			$text,
			['CALL_ID' => $call->getId()],
			$userId
		);
		if (!$result->isSuccess())
		{
			return null;
		}

		/** @var FileLink $fileInChat */
		$fileInChat = $result->getData()['IM_FILE'];
		$errorCollection = new ErrorCollection();
		$sharing = Sharing::add(
			[
				'FROM_ENTITY' => Sharing::CODE_USER . $userId,
				'REAL_OBJECT' => $newFile,
				'CREATED_BY' => $userId,
				'CAN_FORWARD' => false,
				'LINK_OBJECT_ID' => $fileInChat->getId(),
				'LINK_STORAGE_ID' => $fileInChat->getStorageId(),
				'TO_ENTITY' => Sharing::CODE_CHAT . $chatId,
				'TASK_NAME' => RightsManager::TASK_EDIT,
			],
			$errorCollection
		);
		// (new ChatAuthProvider())->updateChatCodesByRelations($chatId);

		if ($newFile->getCode() === Document\OnlyOffice\Templates\CreateDocumentByCallTemplateScenario::CODE_RESUME)
		{
			$fileInChat->changeCode($newFile->getCode());
		}

		return $newFile->attachToEntity(
			[
				'id' => $call->getId(),
				'type' => 'im_call',
			],
			[
				'allowEdit' => true,
				'isEditable' => true,
				'createdBy' => $newFile->getCreatedBy(),
			]
		);
	}
}
