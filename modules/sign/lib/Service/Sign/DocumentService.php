<?php

namespace Bitrix\Sign\Service\Sign;

use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Access\Permission\PermissionDictionary;
use Bitrix\Sign\Document;
use Bitrix\Sign\Integration\CRM\Model\EventData;
use Bitrix\Sign\Internal\DocumentTable;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Document\BindingCollection;
use Bitrix\Sign\Item\Document\Template\TemplateFolderRelation;
use Bitrix\Sign\Main\User;
use Bitrix\Sign\Operation\ChangeDocumentStatus;
use Bitrix\Sign\Operation\CheckDocumentAccess;
use Bitrix\Sign\Operation\ConfigureFillAndStart;
use Bitrix\Sign\Operation\SigningStart;
use Bitrix\Sign\Operation\Document\RestoreState;
use Bitrix\Sign\Operation\Document\Validation;
use Bitrix\Sign\Operation\Document\Blank\Delete;
use Bitrix\Sign\Operation\Kanban\B2e\SendDeleteEntityPullEvent;
use Bitrix\Sign\Operation\Result\ConfigureResult;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\Document\TemplateFolderRelationRepository;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\Service\Sign\Template\CreateTemplateFolderRelationResult;
use Bitrix\Sign\Result\CreateDocumentResult;
use Bitrix\Sign\Result\Service\Sign\Document\CreateTemplateResult;
use Bitrix\Sign\Service;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\Document\EntityType;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\ProviderCode;
use Bitrix\Sign\Type\Template;
use Bitrix\Sign\Type\Template\Visibility;
use Bitrix\Sign\Type\Document\Version;
use Bitrix\Sign\Service\Sign\Document\SourceMutationLock;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Bitrix\Sign\Service\Sign\Wizard\ManualDocumentMutationService;

class DocumentService
{
	/**
	 * The local write of a change failed. Whether the change stays applied anyway is not told by
	 * the code: a change the signing service has taken is marked on the result itself.
	 *
	 * @see \Bitrix\Sign\Item\Document\Configure\Step::markExternalApplied()
	 */
	public const ERROR_DOCUMENT_SAVE_FAILED = 'DOCUMENT_SAVE_FAILED';

	private const DOCUMENT_NAME_LENGTH_LIMIT = 100;
	private const WIZARD_STATUS_EFFECT_BITS = [
		'module_event' => 1,
		'legal_log' => 2,
		'hr_message' => 4,
		'crm_status' => 8,
		'invite_cards' => 16,
		'pull' => 32,
		'chat' => 64,
		'analytics' => 128,
	];
	public const ERROR_CODE_DOCUMENT_IN_FINAL_STATUS = 'DOCUMENT_IN_FINAL_STATUS';
	public const ERROR_CODE_DOCUMENT_NOT_INITIATED_BY_COMPANY = 'DOCUMENT_NOT_INITIATED_BY_COMPANY';
	public const ERROR_CODE_DOCUMENT_NOT_B2E = 'DOCUMENT_NOT_B2E';

	private DocumentRepository $documentRepository;
	private BlankRepository $blankRepository;
	private BlankService $blankService;
	private Service\Integration\Crm\EventHandlerService $eventHandlerService;
	private Document\Entity\Factory $documentEntityFactory;
	private readonly Service\Sign\Document\ProviderCodeService $providerCodeService;
	private readonly TemplateRepository $documentTemplateRepository;
	private readonly Service\Sign\Document\TemplateService $documentTemplateService;
	private readonly Service\Sign\Document\SignUntilService $signUntilService;
	private readonly MemberRepository $memberRepository;
	private readonly TemplateFolderRelationRepository $templateFolderRelationRepository;
	private readonly BlockRepository $blockRepository;
	private readonly Service\Integration\HumanResources\StructureNodeService $structureNodeService;
	private readonly Service\Integration\Disk\DiskService $diskService;
	private readonly Service\HandOut\HandOutDocumentService $handOutDocumentService;
	private AcceptedDocumentGuard $acceptedDocumentGuard;
	private readonly SourceMutationLock $sourceMutationLock;
	private int $acceptedDocumentGuardDepth = 0;
	/** @var array<int, string> */
	private array $activeMutationTokens = [];
	/** @var array<int, DocumentMutationContext> */
	private array $activeMutationContexts = [];
	private ?DocumentMutationContext $activeConfigureMutationContext = null;
	private readonly ?\Closure $profileFieldUpdater;

	public function __construct(
		?DocumentRepository $documentRepository = null,
		?BlankService $blankService = null,
		?BlankRepository $blankRepository = null,
		?Service\Integration\Crm\EventHandlerService $eventHandlerService = null,
		private bool $checkPermission = true,
		?Service\Sign\Document\ProviderCodeService $providerCodeService = null,
		?TemplateRepository $documentTemplateRepository = null,
		?Service\Sign\Document\TemplateService $documentTemplateService = null,
		?Service\Sign\Document\SignUntilService $signUntilService = null,
		?MemberRepository $memberRepository = null,
		?TemplateFolderRelationRepository $templateFolderRelationRepository = null,
		?Service\Integration\Disk\DiskService $diskService = null,
		?Document\Entity\Factory $documentEntityFactory = null,
		?Service\HandOut\HandOutDocumentService $handOutDocumentService = null,
		?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		?callable $profileFieldUpdater = null,
		?SourceMutationLock $sourceMutationLock = null,
	)
	{
		$container = Container::instance();

		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->blankService = $blankService ?? $container->getSignBlankService();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->eventHandlerService = $eventHandlerService ?? $container->getEventHandlerService();
		$this->documentEntityFactory = $documentEntityFactory ?? new Document\Entity\Factory();
		$this->providerCodeService = $providerCodeService ?? $container->getProviderCodeService();
		$this->documentTemplateRepository = $documentTemplateRepository ?? $container->getDocumentTemplateRepository();
		$this->documentTemplateService = $documentTemplateService ?? $container->getDocumentTemplateService();
		$this->signUntilService = $signUntilService ?? $container->getSignUntilService();
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
		$this->templateFolderRelationRepository = $templateFolderRelationRepository ?? $container->getTemplateFolderRelationRepository();
		$this->blockRepository = $container->getBlockRepository();
		$this->structureNodeService = Service\Container::instance()->getHumanResourcesStructureNodeService();
		$this->diskService = $diskService ?? $container->getDiskService();
		$this->handOutDocumentService = $handOutDocumentService ?? $container->getHandOutDocumentService();
		$this->acceptedDocumentGuard = $acceptedDocumentGuard ?? new AcceptedDocumentGuard();
		$this->sourceMutationLock = $sourceMutationLock ?? new SourceMutationLock();
		$this->profileFieldUpdater = $profileFieldUpdater === null
			? null
			: \Closure::fromCallable($profileFieldUpdater);
	}

	/**
	 * @param bool $checkPermission
	 *
	 * @return \Bitrix\Sign\Service\Sign\DocumentService
	 */
	public function setCheckPermission(bool $checkPermission): static
	{
		$this->checkPermission = $checkPermission;

		return $this;
	}

	/**
	 * @param int $blankId
	 * @param string $title
	 * @param bool|null $checkPermission null keeps the permission check configured for the service
	 * @param bool $appendDate
	 *
	 * @return \Bitrix\Main\Result
	 */
	public function register(
		int $blankId,
		int $createdById,
		string $title = '',
		?int $entityId = null,
		?string $entityType = null,
		bool $asTemplate = false,
		InitiatedByType $initiatedByType = InitiatedByType::COMPANY,
		int $chatId = 0,
		?int $templateId = null,
		?BindingCollection $bindings = null,
		?Item\Document\CreationSource $creationSource = null,
		?bool $checkPermission = null,
		bool $appendDate = true,
	): Main\Result
	{
		$result = new Main\Result();
		if ($createdById < 1)
		{
			return $result->addError(new Main\Error(Loc::getMessage('SIGN_SERVICE_DOCUMENT_USER_NOT_FOUND')));
		}

		try
		{
			$blank = $this->blankRepository->getById($blankId);
		}
		catch (Main\ObjectPropertyException|Main\ArgumentException|Main\SystemException $e)
		{
			$blank = null;
		}

		if (!$blank)
		{
			return $result->addError(new Main\Error(Loc::getMessage('SIGN_SERVICE_DOCUMENT_BLANK_NOT_FOUND')));
		}

		if (
			$blank->scenario === Type\BlankScenario::B2B && $entityType === Type\Document\EntityType::SMART_B2E
			|| $blank->scenario === Type\BlankScenario::B2E && $entityType === Type\Document\EntityType::SMART
		)
		{
			return (new Main\Result())->addError(new Main\Error('Wrong blank scenario for current document'));
		}

		$documentItem = new Item\Document(entityType: $entityType, entityId: $entityId, templateId: $templateId);
		$documentItem->initiatedByType = $initiatedByType;
		$this->applyCreationSource($documentItem, $creationSource);

		$documentItem->dateSignUntil = $blank->scenario === Type\BlankScenario::B2B
			? null
			: $this->signUntilService->calcDefaultSignUntilDate(new DateTime());

		if ($blank->scenario === Type\BlankScenario::B2B && $chatId)
		{
			$chatService = Service\Container::instance()->getImService();
			$chat = $chatService->getCollabById($chatId);

			if ($chat && $chatService->isUserHaveAccessToChat($chat, $createdById))
			{
				$documentItem->chatId = $chatId;
			}
		}

		$template = null;
		if ($result->isSuccess() && $asTemplate)
		{
			$createTemplateResult = $this->makeTemplateForDocument(
				$documentItem,
				$title,
				Main\Engine\CurrentUser::get()->getId(),
			);

			if (!$createTemplateResult instanceof CreateTemplateResult)
			{
				return $createTemplateResult;
			}

			$createTemplateFolderRelationResult = $this->makeTemplateFolderRelation($createTemplateResult->template);
			if (!$createTemplateFolderRelationResult instanceof CreateTemplateFolderRelationResult)
			{
				return $createTemplateFolderRelationResult;
			}

			$template = $createTemplateResult->template;
		}

		$result = $this->insertToDB(
			$title,
			$blank,
			$documentItem,
			$createdById,
			$bindings,
			$checkPermission,
			$appendDate,
		);

		if (!$result->isSuccess())
		{
			return $result;
		}

		$apiDocument = Service\Container::instance()
			->getApiDocumentService()
		;

		$documentRegisterRequest = new Item\Api\Document\RegisterRequest(
			lang: $documentItem->langId,
			scenario: $documentItem->scenario,
			title: $documentItem->title,
			version: $documentItem->version,
			hasPlaceholders: $blank->hasPlaceholders,
			creationSourceType: ($documentItem->creationSourceType ?? CreationSourceType::UNKNOWN)->value,
			// Read here and nowhere else: copying a template registers a carrier with asTemplate
			// false, and Operation\Document\Copy clears templateId right after this call.
			isTemplate: $documentItem->isTemplated(),
		);
		$documentRegisterResponse = $apiDocument->register($documentRegisterRequest);

		if (!$documentRegisterResponse->isSuccess())
		{
			return $result
				->addErrors($documentRegisterResponse->getErrors())
				->setData(['documentId' => $documentItem->id])
			;
		}

		$documentItem->uid = $documentRegisterResponse->uid;

		$result = $this->documentRepository->update($documentItem);

		return $result->setData([...$result->getData(),
			'template' => $template,
			'documentId' => $documentItem->id,
		]);
	}

	private function applyCreationSource(Item\Document $documentItem, ?Item\Document\CreationSource $source): void
	{
		if ($source === null)
		{
			return;
		}

		$documentItem->creationSourceType = $source->type;
		$documentItem->creationSourceId = $source->id;
		$documentItem->creationSourceEntityTypeId = $source->entityTypeId;
		$documentItem->creationSourceEntityId = $source->entityId;
		$documentItem->creationSourceSpecifics = $source->specifics;
	}

	/**
	 * @param string $uid
	 * @param string $title
	 *
	 * @return \Bitrix\Main\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function modifyTitle(string $uid, string $title): Main\Result
	{
		$result = new Main\Result();
		if ($title === '')
		{
			return $result->addError(new Main\Error('Title is empty'));
		}

		$document = $this->documentRepository->getByUid($uid);
		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		if ($this->shouldGuardDocumentWrite($document->id))
		{
			$result = $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->saveTitle($uid, $title),
			);
		}
		else
		{
			$result = $this->saveTitle($uid, $title);
		}
		if (!$result->isSuccess())
		{
			return $result;
		}

		$currentDocument = $this->documentRepository->getByUid($uid);
		if ($currentDocument !== null)
		{
			$this->refreshSmartDocumentTitle($currentDocument);
		}

		return $result;
	}

	private function saveTitle(string $uid, string $title): Main\Result
	{
		$result = new Main\Result();
		$document = $this->documentRepository->getByUid($uid);
		if ($document === null)
		{
			return $result->addError(new Main\Error('Document not found'));
		}

		$document->title = $title;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return $result->addError(new Main\Error('Error when trying to save document'));
		}

		if (
			Type\DocumentScenario::isB2EScenario($document->scenario)
			&& $this->documentRepository->getCountByBlankId($document->blankId) === 1
		)
		{
			$this->blankService->changeBlankTitleByDocument($document, $document->title);
			$result->setData(['blankTitle' => $document->title]);
		}
		if (
			Type\DocumentScenario::isB2EScenario($document->scenario)
			&& $document->isTemplated()
		)
		{
			$updateResult = $this->documentTemplateService->updateTitle($document->templateId, $title);
			if (!$updateResult->isSuccess())
			{
				return $updateResult;
			}
		}

		return $result;
	}

	private function composeSmartDocumentTitle(
		Item\Document $item,
		?\Bitrix\Sign\Document\Entity\Dummy $smartDocument,
	): string
	{
		if (!Type\DocumentScenario::isB2EScenario($item->scenario))
		{
			return (string)$item->title;
		}

		$number
			= Application::getInstance()->getLicense()->getRegion() !== 'ru'
			&& (string)$smartDocument?->getNumber() !== ''
				? $smartDocument->getNumber()
				: $item->externalId;

		return match (Application::getInstance()->getLicense()->getRegion())
		{
			'ru' => trim($number ? Loc::getMessage('SIGN_SERVICE_DOCUMENT_TITLE_FORMAT', [
				'#TITLE#' => $item->title,
				'#NUM#' => $number,
			]) : $item->title) ,
			default => trim($item->title),
		};
	}

	/**
	 * Recomposes the title of the linked smart process card.
	 * The card title is derived from the document title and the external id, but is not updated
	 * together with them. A card that refuses the write is worth an error: for a caller recomposing
	 * the title of its own accord, that error is the only sign the card kept the title it had. A
	 * document with no card in crm behind it has no title to recompose and reports nothing, and so
	 * does a card already carrying the composed title: saving a crm item runs every field of it.
	 *
	 * @see self::readMyCompanyId() reads the card of the document the same way
	 */
	public function refreshSmartDocumentTitle(Item\Document $document): Main\Result
	{
		$result = new Main\Result();
		$smartDocument = $this->documentEntityFactory->getByDocument($document);
		if ($smartDocument === null || $smartDocument->getId() < 1)
		{
			return $result;
		}

		$title = $this->composeSmartDocumentTitle($document, $smartDocument);
		if ($title === $smartDocument->getTitle())
		{
			return $result;
		}

		return $smartDocument->setTitle($title)
			? $result
			: $result->addError(new Main\Error('Error when trying to save smart document title'));
	}

	public function getComposedTitleByDocument(Item\Document $item): string
	{
		if (!Type\DocumentScenario::isB2EScenario($item->scenario) || $item->externalId === null)
		{
			return (string)$item->title;
		}

		return match (Application::getInstance()->getLicense()->getRegion())
		{
			'ru' => trim(Loc::getMessage('SIGN_SERVICE_DOCUMENT_TITLE_FORMAT', [
				'#TITLE#' => $item->title,
				'#NUM#' => $item->externalId,
			])),
			default => (string)$item->title,
		};
	}

	public function getTitleWithAutoNumber(Item\Document $item): string
	{
		if (!Type\DocumentScenario::isB2EScenario($item->scenario))
		{
			return (string)$item->title;
		}

		$number = (string)$item->externalId;
		if (Application::getInstance()->getLicense()->getRegion() !== 'ru')
		{
			$smartDocument = $this->documentEntityFactory->getByDocument($item);
			$smartDocumentNumber = (string)$smartDocument?->getNumber();
			if ($smartDocumentNumber !== '')
			{
				$number = "#$smartDocumentNumber";
			}
		}

		return trim("$item->title $number");
	}

	/**
	 * @param string $uid
	 * @param string $title
	 *
	 * @return \Bitrix\Main\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function modifyLangId(string $uid, string $langId): Main\Result
	{
		$result = new Main\Result();
		if ($langId === '')
		{
			return $result->addError(new Main\Error('Lang id is empty'));
		}

		$document = $this->documentRepository->getByUid($uid);
		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite($document, fn(): Main\Result => $this->modifyLangId($uid, $langId));
		}

		$document->langId = $langId;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return $result->addError(new Main\Error('Error when trying to save document'));
		}

		return $result;
	}

	/**
	 * @param string $uid
	 * @param string $initiator
	 *
	 * @return \Bitrix\Main\Result
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function modifyInitiator(string $uid, string $initiator): Main\Result
	{
		$result = new Main\Result();
		if ($initiator === '')
		{
			return $result->addError(new Main\Error('Initiator is empty'));
		}

		$document = $this->documentRepository->getByUid($uid);
		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite($document, fn(): Main\Result => $this->modifyInitiator($uid, $initiator));
		}

		$document->initiator = $initiator;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return $result->addError(new Main\Error('Error when trying to save document'));
		}

		return $result;
	}

	/**
	 * @param string $uid
	 * @param InitiatedByType $initiatedByType
	 */
	public function modifyInitiatedByType(string $uid, InitiatedByType $initiatedByType): Main\Result|CreateDocumentResult
	{
		$result = new Main\Result();

		$document = $this->documentRepository->getByUid($uid);

		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result|CreateDocumentResult => $this->modifyInitiatedByType($uid, $initiatedByType),
			);
		}
		if ($document->initiatedByType === $initiatedByType)
		{
			return $result;
		}

		$document->initiatedByType = $initiatedByType;
		if ($initiatedByType === InitiatedByType::EMPLOYEE)
		{
			// Employee mirrors company here: any stale external registration number and creation date
			// inherited from the company/HCM configuration are cleared (anti-leak), while
			// the source types are kept MANUAL. The actual values are filled in later on the document
			// creation step (see Operation\Document\Template\Send), which stores them as MANUAL so that
			// FieldValue::getB2eRegionalFieldValue returns a trusted value and the placeholder is filled.
			$document->externalId = null;
			$document->externalDateCreate = null;
			$document->externalDateCreateSourceType = Type\Document\ExternalDateCreateSourceType::MANUAL;
			$document->externalIdSourceType = Type\Document\ExternalIdSourceType::MANUAL;
			$document->hcmLinkDateSettingId = 0;
			$document->hcmLinkExternalIdSettingId = 0;
		}
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return $result->addError(new Main\Error('Error when trying to save document'));
		}

		$successResult = new CreateDocumentResult($document);
		if (!$document->isTemplated())
		{
			return $successResult;
		}
		$template = $this->documentTemplateRepository->getById($document->templateId);
		if ($template === null)
		{
			return $successResult;
		}
		if ($template->status === Type\Template\Status::NEW && $template->visibility === Visibility::INVISIBLE)
		{
			return $successResult;
		}

		// When the initiator type is changed, user should complete the template creation process again because some data may be outdated. ticket: 0213028
		$template->status = Type\Template\Status::NEW;
		$template->visibility = Visibility::INVISIBLE;

		$result = $this->documentTemplateRepository->update($template);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $successResult;
	}

	public function setResultFileId(Item\Document $document, int $resultFileId): Main\Result
	{
		$document->resultFileId = $resultFileId;

		return DocumentTable::update($document->id, ['RESULT_FILE_ID' => $resultFileId]);
	}

	public function modifyRepresentativeId(
		string $documentUid,
		int $representativeId,
		string $entityType,
	): Main\Result
	{
		$result = new Main\Result();

		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation($document, fn(): Main\Result => $this->modifyRepresentativeId(
				$documentUid,
				$representativeId,
				$entityType,
			));
		}

		if (Main\UserTable::getCount(['=ID' => $representativeId]) < 1 && $entityType === Type\Member\EntityType::COMPANY)
		{
			return $result->addError(new Main\Error("User with id $representativeId does not exist"));
		}

		if (
			$entityType === Type\Member\EntityType::ROLE
			&& $this->structureNodeService->getRoleNameById($representativeId) === null
		)
		{
			return $result->addError(new Main\Error("Role with id $representativeId does not exist"));
		}

		$document->representativeId = $representativeId;

		return $this->updateDocumentWithMutationFence($document, $ordinaryB2B);
	}

	public function modifyCompany(string $documentUid, string $companyUid, int $companyEntityId): Main\Result
	{
		$result = new Main\Result();

		if ($companyUid === '' || $companyEntityId < 1)
		{
			return $result->addError(new Main\Error('Company is empty'));
		}

		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite($document, fn(): Main\Result => $this->modifyCompany(
				$documentUid,
				$companyUid,
				$companyEntityId,
			));
		}

		$document->companyUid = $companyUid;
		$document->companyEntityId = $companyEntityId;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return $result->addError(new Main\Error('Error when trying to save document'));
		}

		return $result;
	}

	public function modifyProviderCode(Item\Document $document, string $providerCode): Main\Result
	{
		if ($document->companyUid === null && $this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->modifyProviderCode($document, $providerCode),
			);
		}

		$result = new Main\Result();
		if (!Type\ProviderCode::isValid($providerCode))
		{
			return $result->addError(new Main\Error("Invalid provider code. `$providerCode`"));
		}

		if (!$this->canBeChanged($document))
		{
			return $result->addError(new Main\Error('Document cannot be changed'));
		}

		return $this->providerCodeService->updateProviderCode($document, $providerCode);
	}

	/**
	 * Sets the provider code of exactly one document.
	 *
	 * @see self::modifyProviderCode() spreads the code over the company documents instead.
	 */
	public function modifyProviderCodeForSingleDocument(Item\Document $document, string $providerCode): Main\Result
	{
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->modifyProviderCodeForSingleDocument($document, $providerCode),
			);
		}

		if (!$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document cannot be changed'));
		}

		return $this->providerCodeService->updateProviderCodeToDocument($document, $providerCode);
	}

	/**
	 * Saves the message attached to the invitation to sign on a single document; a whole batch of one
	 * send goes through modifyInviteMessageForDocuments(). Outside of these two the attribute is only
	 * written by the operations that create the document.
	 *
	 * The status is checked twice, and both checks are needed: the guard below refuses with the error
	 * code of the reason, while the write itself repeats the status condition in its `WHERE` clause.
	 * Without the second check the document read before the write and the document written to are not
	 * the same state — `ConfigureDocument` of a neighbouring document of the batch runs in parallel and
	 * moves this one to `ready`, and the text would land on a document whose invitations are already
	 * being formed.
	 *
	 * @param string|null $message null, an empty string or whitespace only clears the previously saved message
	 */
	public function modifyInviteMessage(Item\Document $document, ?string $message): Main\Result
	{
		$validationResult = (new Validation\ValidateInviteMessage($message))->launch();
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}
		if ($document->id !== null && $this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->modifyInviteMessage($document, $message),
			);
		}

		$guardResult = $this->checkInviteMessageCanBeStored($document);
		if (!$guardResult->isSuccess())
		{
			return $guardResult;
		}

		$result = new Main\Result();
		if (!$document->id)
		{
			return $result->addError(new Main\Error('Document not found'));
		}

		$normalizedMessage = self::normalizeInviteMessage($message);
		if (!$this->documentRepository->updateInviteMessageIfEditable($document->id, $normalizedMessage))
		{
			return $result->addError($this->createInviteMessageStatusError());
		}

		$document->inviteMessage = $normalizedMessage;

		return $result;
	}

	/**
	 * Saves one message on every document of a send batch. The batch of the group wizard carries a
	 * single text, so the whole batch is written by one conditional statement instead of one statement
	 * per document: the statement runs inside the transaction of the caller and every statement saved
	 * there is lock time saved on documents the wizard is about to configure.
	 *
	 * The guards of the single write run over the whole batch before that statement, so a refused
	 * document gives its own error code and nothing is written. The statement itself takes either all
	 * the documents or none of them: a document whose status changed after the guard is refused by the
	 * status condition of the write, and then the batch has to be taken back — that is the business of
	 * the caller, which owns the transaction.
	 *
	 * @param string|null $message null, an empty string or whitespace only clears the previously saved message
	 */
	public function modifyInviteMessageForDocuments(Item\DocumentCollection $documents, ?string $message): Main\Result
	{
		$validationResult = (new Validation\ValidateInviteMessage($message))->launch();
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			$documentIds = $documents->listIdsWithoutNull();
			if ($documentIds !== [])
			{
				return $this->acceptedDocumentGuard->withDocumentLocks(
					$documentIds,
					fn(): Main\Result => $this->runGuardedWrite(
						fn(): Main\Result => $this->modifyInviteMessageForDocuments($documents, $message),
					),
				);
			}
		}

		$guardResult = $this->checkInviteMessageCanBeStoredForDocuments($documents);
		if (!$guardResult->isSuccess())
		{
			return $guardResult;
		}

		$result = new Main\Result();
		$documentIds = [];
		foreach ($documents as $document)
		{
			if (!$document->id)
			{
				return $result->addError(new Main\Error('Document not found'));
			}

			$documentIds[] = $document->id;
		}

		if ($documentIds === [])
		{
			return $result;
		}

		$normalizedMessage = self::normalizeInviteMessage($message);
		if (!$this->documentRepository->updateInviteMessageForEditableDocuments($documentIds, $normalizedMessage))
		{
			return $result->addError($this->createInviteMessageStatusError());
		}

		foreach ($documents as $document)
		{
			$document->inviteMessage = $normalizedMessage;
		}

		return $result;
	}

	/**
	 * The same guards over a whole batch: one rejected document rejects the batch, and its own error
	 * code says why. The batch entry point calls this before it opens its transaction — a refusal
	 * costs no transaction — and the batch write repeats the check, so the guards cannot be skipped.
	 */
	public function checkInviteMessageCanBeStoredForDocuments(Item\DocumentCollection $documents): Main\Result
	{
		foreach ($documents as $document)
		{
			$guardResult = $this->checkInviteMessageCanBeStored($document);
			if (!$guardResult->isSuccess())
			{
				return $guardResult;
			}
		}

		return new Main\Result();
	}

	private function createInviteMessageStatusError(): Main\Error
	{
		return new Main\Error(
			Loc::getMessage('SIGN_SERVICE_DOCUMENT_INVITE_MESSAGE_DOCUMENT_IN_FINAL_STATUS'),
			self::ERROR_CODE_DOCUMENT_IN_FINAL_STATUS,
		);
	}

	/**
	 * Every reason to refuse the write in one place: the batch entry point checks the whole batch
	 * before its first write and has to refuse for the same reasons and with the same error codes.
	 *
	 * Only a B2E invitation sent by the company carries the message: HrBotMessageService passes the
	 * text on to the employee signer and no other invitation reads it. Both conditions are required
	 * explicitly, so a document that carries neither sign is refused instead of storing a value that
	 * would be silently undeliverable. The client hides the field in the same cases.
	 *
	 * The status window is narrower than the one of canBeChanged(): the text is read when the
	 * invitation is formed, and that happens on the callback of a document already sent, so `ready` is
	 * too late to change it. A batch of a group wizard makes it visible — configure walks the batch
	 * document by document, so a write allowed in `ready` would give the invitations of one send
	 * different versions of the same message.
	 */
	public function checkInviteMessageCanBeStored(Item\Document $document): Main\Result
	{
		$result = new Main\Result();

		if (!Type\DocumentScenario::isB2eScenarioByDocument($document))
		{
			return $result->addError(new Main\Error(
				Loc::getMessage('SIGN_SERVICE_DOCUMENT_INVITE_MESSAGE_DOCUMENT_NOT_B2E'),
				self::ERROR_CODE_DOCUMENT_NOT_B2E,
			));
		}

		if ($document->initiatedByType !== InitiatedByType::COMPANY)
		{
			return $result->addError(new Main\Error(
				Loc::getMessage('SIGN_SERVICE_DOCUMENT_INVITE_MESSAGE_NOT_INITIATED_BY_COMPANY'),
				self::ERROR_CODE_DOCUMENT_NOT_INITIATED_BY_COMPANY,
			));
		}

		if (!Type\DocumentStatus::isEditableByDocument($document))
		{
			return $result->addError(new Main\Error(
				Loc::getMessage('SIGN_SERVICE_DOCUMENT_INVITE_MESSAGE_DOCUMENT_IN_FINAL_STATUS'),
				self::ERROR_CODE_DOCUMENT_IN_FINAL_STATUS,
			));
		}

		return $result;
	}

	/**
	 * A message made of whitespace only means no message. Without this the three delivery channels
	 * disagree on the same value: the invitation body gets a block with a blank line under its title,
	 * the mobile card gets an empty gap, and the web card shows nothing because it trims on render.
	 * Every entry point that stores the attribute normalizes through here.
	 */
	public static function normalizeInviteMessage(?string $message): ?string
	{
		if ($message === null)
		{
			return null;
		}

		// The character class the browser trims by, so the value the client counts and the value the
		// server stores stay the same; on broken UTF-8 the pattern returns null and the ASCII trim of
		// the fallback still keeps a blank message out of the delivery channels.
		$trimmed = preg_replace('~^[\s\pZ\x{FEFF}]+|[\s\pZ\x{FEFF}]+$~u', '', $message);
		$message = trim($trimmed ?? $message);

		return $message === '' ? null : $message;
	}

	public function update(Item\Document $document): Main\Result
	{
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite($document, fn(): Main\Result => $this->update($document));
		}

		return $this->updateDocumentWithMutationFence($document);
	}

	private function insertToDB(
		string $title,
		Item\Blank $blank,
		Item\Document $documentItem,
		int $createdById = 0,
		?BindingCollection $bindings = null,
		?bool $checkPermission = null,
		bool $appendDate = true,
	): Main\Result
	{
		// backward compatibility
		if ($documentItem->entityType === null)
		{
			$documentItem->entityType = EntityType::SMART;
		}

		if ($createdById)
		{
			$documentItem->createdById = $createdById;
		}

		// A hand-out document only carries a filled copy to its recipients and is never signed, so it
		// gets neither a CRM element nor a registration event on its timeline. The templated branch
		// cannot stand in for it: being a template changes the permission model of the document.
		$isHandOutDocument = $this->handOutDocumentService->isHandOutDocument($documentItem);
		$withCrmElement = !$documentItem->isTemplated() && !$isHandOutDocument;

		if ((int)$documentItem->entityId === 0 && $withCrmElement)
		{
			$result = $this->documentEntityFactory->createNewEntity(
				$documentItem,
				$checkPermission ?? $this->checkPermission,
			);
			if (!$result->isSuccess())
			{
				return $result;
			}

			$documentItem->entityId = $result->getId();
		}

		$entity = null;
		if ($withCrmElement)
		{
			$entity = $this->documentEntityFactory->getByDocument($documentItem);
			if ($entity === null && $documentItem->entityType)
			{
				return (new Main\Result())->addError(new Main\Error("Document doesnt contains linked entity"));
			}
		}

		$documentTitle = $this->makeDocumentTitle($title, $blank, $entity, $appendDate);

		// linked smart-document also needs to be renamed
		if ($documentTitle !== $entity?->getTitle())
		{
			$entity?->setTitle($documentTitle);
		}

		$notB2e = $documentItem->entityType !== Type\Document\EntityType::SMART_B2E;

		$documentItem->title = $documentTitle;
		$documentItem->langId = Context::getCurrent()->getLanguage();
		$documentItem->status = DocumentStatus::NEW;
		$documentItem->blankId = $blank->id;
		$documentItem->initiator = $this->createInitiatorName($notB2e);

		if ($isHandOutDocument)
		{
			// One party holding every recipient is the shape of a hand-out, and the signing service
			// checks the scenario against it. The scenario derived from the entity type gives the
			// opposite shape - one member per party - and the configuration would be refused.
			$documentItem->scenario = Type\DocumentScenario::SIMPLE_SIGN_ONE_PARTY_MANY_MEMBERS;
			$documentItem->parties = 1;
		}
		else
		{
			/* @todo Default scenarios for these type of scenarios, change logic when other scenarios are going to be implemented */
			$documentItem->scenario = match ($documentItem->entityType) {
				Type\Document\EntityType::SMART_B2E => Type\DocumentScenario::DSS_SECOND_PARTY_MANY_MEMBERS,
				default => Type\DocumentScenario::SIMPLE_SIGN_MANY_PARTIES_ONE_MEMBERS,
			};
		}
		$documentItem->version = Version::CURRENT;

		$documentItem->entityTypeId = EntityType::getEntityTypeIdByType($documentItem->entityType);
		$addResult = Service\Container::instance()
			->getDocumentRepository()
			->add($documentItem)
		;

		if (!$addResult->isSuccess())
		{
			return $addResult;
		}

		if ($bindings !== null)
		{
			$addBindingsResult = $this->addBindings($documentItem, $bindings);

			if (!$addBindingsResult->isSuccess())
			{
				return $addBindingsResult;
			}
		}

		if ($withCrmElement)
		{
			$eventData = new EventData();
			$eventData
				->setEventType(EventData::TYPE_ON_REGISTER)
				->setDocumentItem($documentItem)
			;

			try
			{
				$this->eventHandlerService->createTimelineEvent($eventData);
			}
			catch (ArgumentException|Main\ArgumentOutOfRangeException $e)
			{
			}
		}

		return $addResult;
	}

	private function addBindings(Item\Document $document, BindingCollection $bindings): Result
	{
		$result = new Result();
		if ((int)$document->entityId < 1)
		{
			return $result->addError(new Main\Error('Invalid document entity id'));
		}

		foreach ($bindings as $binding)
		{
			if ($binding->entityId < 1)
			{
				continue;
			}

			if ($binding->entityType < 1)
			{
				continue;
			}

			$addResult = Container::instance()
				->getCrmEntityRelationService()
				->addRelationToSmartB2eDocument($document, $binding->entityId, $binding->entityType)
			;

			$result->addErrors($addResult->getErrors());
		}

		return $result;
	}

	/**
	 * @return string
	 * @see \SignMasterComponent::getResponsibleName
	 */
	private function createInitiatorName(bool $fromPrevious = true): string
	{
		if ($fromPrevious)
		{
			$previousInitiator = $this->getPreviousDocumentInitiatorName();
			if ($previousInitiator !== null)
			{
				return $previousInitiator;
			}
		}

		// the last resort reads the user of the request, and a pass of an agent has none: the name is
		// left empty there rather than the registration of the document dying on a user that is absent
		if (Main\Engine\CurrentUser::get()->getId() === null)
		{
			return '';
		}

		return User::getCurrentUserName();
	}

	private function getPreviousDocumentInitiatorName(): ?string
	{
		$currentUserId = Main\Engine\CurrentUser::get()->getId();

		if ($currentUserId === null)
		{
			return null;
		}

		$lastUserDocuments = $this->getUserLastDocuments(
			(int)$currentUserId,
			5,
		);

		foreach ($lastUserDocuments as $userDocument)
		{
			$initiatorName = $userDocument->initiator;
			if ($initiatorName !== null)
			{
				return $initiatorName;
			}
		}

		return null;
	}

	public function changeBlank(
		string $uid,
		int $blankId,
		bool $copyBlocksFromPreviousBlank = false,
		bool $deleteOldBlank = true,
		bool $autoDetectType = false,
	): Main\Result
	{
		$document = isset($this->documentRepository) ? $this->documentRepository->getByUid($uid) : null;
		if ($document !== null && $this->isOrdinaryB2BMutation($document))
		{
			return $this->sourceMutationLock->run(
				(string)$document->uid,
				fn(): Main\Result => $this->changeBlankInternal(
					$uid, $blankId, $copyBlocksFromPreviousBlank, $deleteOldBlank, $autoDetectType,
				),
			);
		}

		return $this->changeBlankInternal($uid, $blankId, $copyBlocksFromPreviousBlank, $deleteOldBlank, $autoDetectType);
	}

	private function changeBlankInternal(
		string $uid,
		int $blankId,
		bool $copyBlocksFromPreviousBlank = false,
		bool $deleteOldBlank = true,
		bool $autoDetectType = false,
	): Main\Result
	{
		['document' => $document, 'blank' => $blank, 'result' => $extractionResult] = $this->extractDocumentAndBlank($uid, $blankId);

		if (!$extractionResult->isSuccess())
		{
			return $extractionResult;
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			$result = $this->guardDocumentWrite($document, fn(): Main\Result => $this->changeBlankInternal(
				$uid,
				$blankId,
				$copyBlocksFromPreviousBlank,
				$deleteOldBlank,
				$autoDetectType,
			), $ordinaryB2B);
			$blankToDelete = $result->getData()['blankToDelete'] ?? null;
			if ($result->isSuccess() && $blankToDelete instanceof Item\Blank)
			{
				$deleteResult = $this->deleteBlankWithFencedDatabaseRecords(
					$document,
					$blankToDelete,
					$autoDetectType,
				);
				if (!$deleteResult->isSuccess())
				{
					$result->addErrors($deleteResult->getErrors());
				}
			}

			return $result;
		}

		if (
			$blank->scenario === Type\BlankScenario::B2B && in_array($document->scenario, Type\DocumentScenario::getB2EScenarios(), true)
			|| $blank->scenario === Type\BlankScenario::B2E && in_array($document->scenario, Type\DocumentScenario::getB2BScenarios(), true)
		)
		{
			return (new Main\Result())->addError(new Main\Error('Wrong blank scenario for current document'));
		}

		if (
			!$autoDetectType
			&& Type\DocumentScenario::isB2EScenario($document->scenario)
			&& $this->documentRepository->getCountByBlankId($blankId) === 0
		)
		{
			$this->blankService->changeBlankTitleByDocument($document, $document->title);
		}

		$oldBlankId = $document->blankId;
		$oldBlank = $oldBlankId === null ? null : $this->blankRepository->getById($oldBlankId);
		if ($autoDetectType)
		{
			if (
				!Type\DocumentScenario::isB2EScenario($document->scenario)
				|| !Type\DocumentStatus::isEditableByDocument($document)
				|| $oldBlank === null
				|| $this->documentRepository->getCountByBlankId($blankId) > 0
			)
			{
				return (new Main\Result())->addError(new Main\Error('Cannot replace document blank'));
			}

			$files = new Item\Fs\FileCollection();
			foreach ($blank->fileCollection ?? [] as $file)
			{
				$validationFile = clone $file;
				$validationFile->type = pathinfo($file->name, PATHINFO_EXTENSION);
				$files->addItem($validationFile);
			}
			$validation = $this->blankService->validateAutoDetectionFiles($files, $blank->scenario);
			if (!$validation->isSuccess())
			{
				return $validation;
			}

			$blank->hasPlaceholders = mb_strtolower((string)$files->first()->type) === 'docx';
			$result = $this->blankRepository->updateHasPlaceholders($blankId, $blank->hasPlaceholders);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$copyBlocksFromPreviousBlank = !$oldBlank->hasPlaceholders && !$blank->hasPlaceholders;
		}

		if ($copyBlocksFromPreviousBlank && $oldBlank !== null && $oldBlankId !== $blankId)
		{
			try
			{
				$this->blockRepository->loadBlocks($oldBlank);
				$newBlocks = $oldBlank->blockCollection->copyWithBlackId($blankId);
				$result = $this->blockRepository->addCollection($newBlocks);
			}
			catch (\Throwable $exception)
			{
				$result = (new Main\Result())->addError(Main\Error::createFromThrowable($exception));
			}
			if (!$result->isSuccess())
			{
				return $result->setData(['oldBlankId' => $oldBlankId]);
			}
		}

		$document->blankId = $blankId;
		try
		{
			$result = $this->updateDocumentWithMutationFence($document);
		}
		catch (\Throwable $exception)
		{
			$result = (new Main\Result())->addError(Main\Error::createFromThrowable($exception));
		}
		if (!$result->isSuccess())
		{
			$rollbackResult = $this->rollbackBlankChange($document, $oldBlankId, $ordinaryB2B);
			$result->addErrors($rollbackResult->getErrors());

			return $result->setData([
				'preserveNewBlank' => !$rollbackResult->isSuccess(),
				'oldBlankId' => $oldBlankId,
			]);
		}

		return \Bitrix\Sign\Result\Result::createByData([
			'document' => $document,
			'oldBlankId' => $oldBlankId,
			'blankToDelete' => $deleteOldBlank ? $oldBlank : null,
		]);
	}

	private function deleteBlankWithFencedDatabaseRecords(
		Item\Document $document,
		Item\Blank $blank,
		bool $skipForTemplateCheck,
	): Main\Result
	{
		$operation = new Delete($blank, $skipForTemplateCheck);
		$result = $this->guardDocumentWrite($document, fn(): Main\Result => $operation->deleteDatabaseRecords());
		$skippableErrors = [Delete::ERROR_BLANK_USED_IN_DOCUMENTS, Delete::ERROR_BLANK_USED_FOR_RESENT_DOCUMENTS];
		if (!$result->isSuccess() && in_array($result->getError()?->getCode(), $skippableErrors, true))
		{
			return new Main\Result();
		}
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $operation->cleanupFiles($result->getData()['fileIds'] ?? []);
	}

	/**
	 * Replace the document blank on the portal and in the signing service when necessary
	 */
	public function changeBlankAndUpload(
		string $documentUid,
		int $newBlankId,
		bool $copyBlocksFromPreviousBlank = false,
		bool $autoDetectType = false,
	): Main\Result
	{
		$document = isset($this->documentRepository) ? $this->documentRepository->getByUid($documentUid) : null;
		if ($document !== null && $this->isOrdinaryB2BMutation($document))
		{
			return $this->sourceMutationLock->run(
				(string)$document->uid,
				fn(): Main\Result => $this->changeBlankAndUploadInternal(
					$documentUid, $newBlankId, $copyBlocksFromPreviousBlank, $autoDetectType,
				),
			);
		}

		return $this->changeBlankAndUploadInternal($documentUid, $newBlankId, $copyBlocksFromPreviousBlank, $autoDetectType);
	}

	private function changeBlankAndUploadInternal(
		string $documentUid,
		int $newBlankId,
		bool $copyBlocksFromPreviousBlank = false,
		bool $autoDetectType = false,
	): Main\Result
	{
		$ordinaryB2B = false;
		if (isset($this->documentRepository))
		{
			$document = $this->documentRepository->getByUid($documentUid);
			$ordinaryB2B = $document !== null && $this->isOrdinaryB2BMutation($document);
			if (
				$document?->id !== null
				&& !isset($this->activeMutationTokens[$document->id])
				&& !isset($this->activeMutationContexts[$document->id])
				&& !$ordinaryB2B
			)
			{
				return $this->runWithDocumentMutation(
					$document,
					fn(): Main\Result => $this->changeBlankAndUploadInternal(
						$documentUid,
						$newBlankId,
						$copyBlocksFromPreviousBlank,
						$autoDetectType,
					),
					DocumentMutationContext::KIND_CHANGE_BLANK,
					[
						'documentUid' => $documentUid,
						'oldBlankId' => $document->blankId,
						'newBlankId' => $newBlankId,
						'copyBlocksFromPreviousBlank' => $copyBlocksFromPreviousBlank ? 1 : 0,
						'autoDetectType' => $autoDetectType ? 1 : 0,
					],
				);
			}
			$resolvedContext = $document?->id === null
				? null
				: ($this->activeMutationContexts[$document->id] ?? null);
			if ($resolvedContext?->phase === DocumentMutationContext::PHASE_EXTERNAL_APPLIED)
			{
				$expectedBlankId = (int)($resolvedContext->details['newBlankId'] ?? 0);
				if ($expectedBlankId > 0 && $document->blankId !== $expectedBlankId)
				{
					$attach = $this->changeBlankInternal(
						$documentUid,
						$expectedBlankId,
						(bool)($resolvedContext->details['copyBlocksFromPreviousBlank'] ?? false),
						deleteOldBlank: false,
						autoDetectType: (bool)($resolvedContext->details['autoDetectType'] ?? false),
					);
					if (!$attach->isSuccess())
					{
						return $attach;
					}
				}

				return $this->uploadInternal($documentUid, true);
			}
		}

		try
		{
			$changeBlank = fn(): Main\Result => $this->changeBlankInternal(
				$documentUid,
				$newBlankId,
				$copyBlocksFromPreviousBlank,
				deleteOldBlank: false,
				autoDetectType: $autoDetectType,
			);
			$changeBlankResult = $ordinaryB2B
				? $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks($document->id, $changeBlank)
				: $changeBlank();
		}
		catch (\Throwable $exception)
		{
			return (new Main\Result())->addError(Main\Error::createFromThrowable($exception));
		}
		if (!$changeBlankResult->isSuccess())
		{
			if (!($changeBlankResult->getData()['preserveNewBlank'] ?? false))
			{
				if ($ordinaryB2B)
				{
					$checkpoint = $this->checkActiveMutationLease($document, true);
					if (!$checkpoint->isSuccess())
					{
						return $changeBlankResult->addErrors($checkpoint->getErrors())->setData(
							array_replace($changeBlankResult->getData(), ['preserveNewBlank' => true]),
						);
					}
				}
				$this->tryDeleteBlank(
					$newBlankId,
					skipForTemplateCheck: true,
					preserveFilesFromBlankId: $changeBlankResult->getData()['oldBlankId'] ?? null,
				);
			}

			return $changeBlankResult;
		}

		$result = new Main\Result();
		$document = $changeBlankResult->getData()['document'] ?? null;
		$oldBlankId = $changeBlankResult->getData()['oldBlankId'] ?? null;

		if (!$document instanceof Item\Document)
		{
			return $result->addError(new Main\Error('Cannot change document blank'));
		}

		if (!$document->uid || $document->uid !== $documentUid)
		{
			$uploadResult = (new Main\Result())->addError(new Main\Error('Invalid document uid after blank change'));
		}
		else
		{
			try
			{
				$checkpoint = $this->checkActiveMutationLease($document, $ordinaryB2B);
				$uploadResult = $checkpoint->isSuccess() ? $this->uploadInternal($document->uid) : $checkpoint;
			}
			catch (\Throwable $exception)
			{
				$uploadResult = (new Main\Result())
					->addError(Main\Error::createFromThrowable($exception))
					->setData(['mutationOutcomeUnknown' => true])
				;
			}
		}

		if (!$uploadResult->isSuccess())
		{
			if (($uploadResult->getData()['mutationOutcomeUnknown'] ?? false) === true)
			{
				return $uploadResult;
			}
			$rollbackResult = $this->rollbackBlankChange($document, $oldBlankId, $ordinaryB2B);
			if ($rollbackResult->isSuccess() && $newBlankId !== $oldBlankId)
			{
				if ($ordinaryB2B)
				{
					$checkpoint = $this->checkActiveMutationLease($document, true);
					if (!$checkpoint->isSuccess())
					{
						return $result->addErrors($uploadResult->getErrors())->addErrors($checkpoint->getErrors());
					}
				}
				$this->tryDeleteBlank($newBlankId, skipForTemplateCheck: true, preserveFilesFromBlankId: $oldBlankId);
			}

			return $result->addErrors($uploadResult->getErrors())->addErrors($rollbackResult->getErrors());
		}

		if ($oldBlankId !== null && $oldBlankId !== $document->blankId)
		{
			$checkpoint = $this->checkActiveMutationLease($document, $ordinaryB2B);
			if (!$checkpoint->isSuccess())
			{
				return $checkpoint;
			}
			try
			{
				if ($document->id !== null)
				{
					Container::instance()
						->getDocumentPlaceholderCacheService()
						->deleteRawPlaceholders($document->id, $oldBlankId)
					;
				}

				$this->tryDeleteBlank(
					$oldBlankId,
					skipForTemplateCheck: $autoDetectType,
					preserveFilesFromBlankId: $document->blankId,
				);
			}
			catch (\Throwable $exception)
			{
				Container::instance()->getLogger()->error('Cannot clean up replaced document blank', [
					'documentId' => $document->id,
					'blankId' => $oldBlankId,
					'exception' => $exception,
				]);
			}
		}

		return \Bitrix\Sign\Result\Result::createByData(['document' => $document]);
	}

	private function rollbackBlankChange(
		Item\Document $document,
		?int $oldBlankId,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		if ($oldBlankId === null)
		{
			return (new Main\Result())->addError(new Main\Error('Cannot restore document blank', 'BLANK_RESTORE_FAILED'));
		}

		$newBlankId = $document->blankId;
		$document->initOriginal();
		$document->blankId = $oldBlankId;
		try
		{
			$result = $requireOrdinaryB2B
				? $this->guardDocumentWrite(
					$document,
					fn(): Main\Result => $this->documentRepository->update($document),
					true,
				)
				: $this->updateDocumentWithMutationFence($document);
		}
		catch (\Throwable $exception)
		{
			$result = (new Main\Result())->addError(Main\Error::createFromThrowable($exception));
		}
		if (!$result->isSuccess())
		{
			$document->blankId = $newBlankId;
			$result->addError(new Main\Error('Cannot restore document blank', 'BLANK_RESTORE_FAILED'));
		}

		return $result;
	}

	private function tryDeleteBlank(
		?int $blankId,
		bool $skipForTemplateCheck = false,
		?int $preserveFilesFromBlankId = null,
	): void
	{
		if ($blankId === null)
		{
			return;
		}

		$blank = $this->blankRepository->getById($blankId);
		if ($blank !== null)
		{
			if ($preserveFilesFromBlankId !== null)
			{
				$retainedFileIds = [];
				foreach ($this->blockRepository->getCollectionByBlankId($preserveFilesFromBlankId) as $block)
				{
					$fileId = $block->data['fileId'] ?? null;
					if (is_numeric($fileId))
					{
						$retainedFileIds[(int)$fileId] = true;
					}
				}
				$this->blockRepository->loadBlocks($blank);
				foreach ($blank->blockCollection ?? new Item\BlockCollection() as $block)
				{
					if (isset($retainedFileIds[(int)($block->data['fileId'] ?? 0)]))
					{
						// The surviving blank still references this file.
						unset($block->data['fileId']);
					}
				}
			}
			$result = (new Delete($blank, $skipForTemplateCheck))->launch();
			if (
				!$result->isSuccess()
				&& !in_array($result->getError()?->getCode(), [
					Delete::ERROR_BLANK_USED_IN_DOCUMENTS,
					Delete::ERROR_BLANK_USED_FOR_RESENT_DOCUMENTS,
				], true)
			)
			{
				Container::instance()->getLogger()->error('Cannot delete document blank', [
					'blankId' => $blankId,
					'errors' => $result->getErrorMessages(),
				]);
			}
		}
	}

	/**
	 * Change "sign until" date for document
	 *
	 * @param string $uid
	 * @param Main\Type\DateTime|null $dateSignUntil
	 *
	 * @return \Bitrix\Main\Result
	 */
	public function modifyDateSignUntil(string $uid, ?Main\Type\DateTime $dateSignUntil): Main\Result
	{
		$result = new Main\Result();
		$document = $this->documentRepository->getByUid($uid);

		if (!$document)
		{
			return $result->addError(new Main\Error('Document not found'));
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation(
				$document,
				fn(): Main\Result => $this->modifyDateSignUntil($uid, $dateSignUntil),
				DocumentMutationContext::KIND_DATE_SIGN_UNTIL,
				[
					'documentUid' => $uid,
					'dateSignUntilTimestamp' => $dateSignUntil?->getTimestamp(),
				],
			);
		}

		$document->dateSignUntil = $dateSignUntil;

		$validationResult = (new Validation\ValidateDateSignUntil($document))->launch();
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		$externalAlreadyApplied = $document->id !== null
			&& ($this->activeMutationContexts[$document->id] ?? null)?->phase
				=== DocumentMutationContext::PHASE_EXTERNAL_APPLIED;
		if (!$externalAlreadyApplied)
		{
			$api = Service\Container::instance()->getApiDocumentService();
			$request = new Item\Api\Document\ModifyDateSignUntilRequest($document->uid, $document->dateSignUntil->getTimestamp());
			$lease = $this->checkActiveMutationLease($document, $ordinaryB2B);
			if (!$lease->isSuccess())
			{
				return $lease;
			}
			$response = $api->modifyDateSignUntil($request);
			if (!$response->isSuccess())
			{
				return (new Main\Result())->addErrors($response->getErrors());
			}
		}

		$saveResult = $this->guardDocumentWrite(
			$document,
			function() use ($document): Main\Result {
				$current = $document->id === null ? null : $this->documentRepository->getById($document->id);
				if ($current === null)
				{
					return self::makeDateSignUntilNotSavedResult();
				}
				$current->dateSignUntil = $document->dateSignUntil;

				return $this->saveDateSignUntilTakenByService($current);
			},
			$ordinaryB2B,
		);
		if (!$saveResult->isSuccess())
		{
			if (Item\Document\Configure\Step::isExternalApplied($saveResult))
			{
				$saveResult->setData($saveResult->getData() + ['mutationOutcomeUnknown' => true]);
			}

			return $saveResult;
		}

		$checkpoint = $this->checkActiveMutationLease($document, $ordinaryB2B);
		if (!$checkpoint->isSuccess())
		{
			return $checkpoint;
		}
		try
		{
			$this->fireDocumentUpdatedTimelineEvent($document);
		}
		catch (\Throwable $exception)
		{
			$this->logDocumentFailure(
				'Failed to emit the update event of {documentUid}: {errorsText}',
				$document,
				$exception,
			);
		}

		return $saveResult;
	}

	/**
	 * The signing service has taken the date already, so whatever the local write of it fails with,
	 * a refused write or a query that threw, the caller is told the change stays applied. The
	 * timeline event is a side effect of the write and not the write itself: it is logged where it
	 * fails and does not make a saved date unsaved.
	 *
	 * @see \Bitrix\Sign\Item\Document\Configure\Step::isExternalApplied() reads the mark of the result
	 */
	private function saveDateSignUntilTakenByService(Item\Document $document): Main\Result
	{
		try
		{
			$updateResult = $this->updateDocumentWithMutationFence($document);
		}
		catch (\Throwable $exception)
		{
			$this->logDocumentFailure(
				'Failed to save the sign until date of {documentUid}: {errorsText}',
				$document,
				$exception,
			);

			return self::makeDateSignUntilNotSavedResult();
		}

		if (!$updateResult->isSuccess())
		{
			return self::makeDateSignUntilNotSavedResult();
		}

		return $updateResult;
	}

	/**
	 * The date the signing service has taken and the document could not keep: the mark tells the
	 * caller the change stays applied and no local compensation can take it back.
	 */
	private static function makeDateSignUntilNotSavedResult(): Main\Result
	{
		return Item\Document\Configure\Step::markExternalApplied(
			(new Main\Result())->addError(
				new Main\Error('Error when trying to save document', self::ERROR_DOCUMENT_SAVE_FAILED),
			),
		);
	}

	private function logDocumentFailure(string $message, Item\Document $document, \Throwable $exception): void
	{
		Container::instance()->getLogger('Service')->error(
			$message,
			[
				'documentUid' => $document->uid,
				'errorsText' => $exception->getMessage(),
			],
		);
	}

	/**
	 * Upload document file to signing server
	 *
	 * @param string $uid
	 *
	 * @return \Bitrix\Main\Result
	 */
	public function upload(
		string $uid,
		bool $skipReuse = false,
	): Main\Result
	{
		$document = isset($this->documentRepository) ? $this->documentRepository->getByUid($uid) : null;
		if ($document !== null && $this->isOrdinaryB2BMutation($document))
		{
			return $this->sourceMutationLock->run(
				(string)$document->uid,
				fn(): Main\Result => $this->uploadInternal($uid, $skipReuse),
			);
		}

		return $this->uploadInternal($uid, $skipReuse);
	}

	private function uploadInternal(string $uid, bool $skipReuse = false): Main\Result
	{
		['document' => $document, 'blank' => $blank, 'result' => $extractionResult] = $this->extractDocumentAndBlank(
			$uid,
		);
		if (!$extractionResult->isSuccess())
		{
			return $extractionResult;
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation(
				$document,
				fn(): Main\Result => $this->uploadInternal($uid, $skipReuse),
				DocumentMutationContext::KIND_UPLOAD,
				[
					'documentUid' => $uid,
					'newBlankId' => $document->blankId,
					'skipReuse' => $skipReuse ? 1 : 0,
				],
			);
		}
		if (
			$document->id !== null
			&& ($this->activeMutationContexts[$document->id] ?? null)?->phase
				=== DocumentMutationContext::PHASE_EXTERNAL_APPLIED
		)
		{
			return $this->saveUploadedStatus($document, $ordinaryB2B);
		}

		if (!$skipReuse)
		{
			$reuseResult = $this->reuse(
				$document->uid,
				$blank->getId(),
				$this->activeMutationContexts[$document->id] ?? null,
				$ordinaryB2B ? $document->id : null,
			);
			if (
				!$reuseResult->isSuccess()
				&& $reuseResult->getError()?->getCode() === AcceptedDocumentGuard::ERROR_OPERATION_MISMATCH
			)
			{
				return $reuseResult;
			}
			if ($reuseResult->isSuccess())
			{
				$saveResult = $this->saveUploadedStatus($document, $ordinaryB2B);
				if (
					!$saveResult->isSuccess()
					&& $document->id !== null
					&& isset($this->activeMutationContexts[$document->id])
				)
				{
					$saveResult->setData(array_replace(
						$saveResult->getData(),
						['mutationOutcomeUnknown' => true],
					));
				}

				return $saveResult;
			}
		}

		$fileCollection = new Item\Api\Property\Request\Document\Upload\FileCollection();

		foreach ($blank->fileCollection->toArray() as $file)
		{
			if (empty($file->content->data))
			{
				return (new Main\Result())->addError(
					new Main\Error(Loc::getMessage('SIGN_SERVICE_DOCUMENT_FILE_EMPTY'), 'FILE_EMPTY'),
				);
			}

			$fileCollection->addItem(
				new Item\Api\Property\Request\Document\Upload\File(
					$file->name, $file->type, base64_encode($file->content->data),
				),
			);
		}
		$documentUploadRequest = new Item\Api\Document\UploadRequest($uid, $fileCollection);
		$apiDocument = Service\Container::instance()
			->getApiDocumentService()
		;
		$lease = $this->checkActiveMutationLease($document, $ordinaryB2B);
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$documentUploadResponse = $apiDocument->upload($documentUploadRequest);

		if (!$documentUploadResponse->isSuccess())
		{
			return (new Main\Result())->addErrors($documentUploadResponse->getErrors());
		}

		$saveResult = $this->saveUploadedStatus($document, $ordinaryB2B);
		if (
			!$saveResult->isSuccess()
			&& $document->id !== null
			&& isset($this->activeMutationContexts[$document->id])
		)
		{
			$saveResult->setData(array_replace(
				$saveResult->getData(),
				['mutationOutcomeUnknown' => true],
			));
		}

		return $saveResult;
	}

	private function saveUploadedStatus(Item\Document $document, bool $ordinaryB2B = false): Main\Result
	{
		if ($document->id === null || (!$ordinaryB2B && !isset($this->activeMutationContexts[$document->id])))
		{
			$operation = new ChangeDocumentStatus($document, Type\DocumentStatus::UPLOADED);

			return $operation->launch()->setData(['document' => $operation->getDocument()]);
		}

		$result = $this->guardDocumentWrite(
			$document,
			function() use ($document): Main\Result {
				$current = $document->id === null ? null : $this->documentRepository->getById($document->id);
				if ($current === null)
				{
					return (new Main\Result())->addError(new Main\Error('Document not found'));
				}

				if (!in_array($current->status, Type\DocumentStatus::getAll(), true))
				{
					return (new Main\Result())->addError(new Main\Error('Unknown document status'));
				}
				$oldStatus = $current->status;
				$current->status = Type\DocumentStatus::UPLOADED;
				$current->dateStatusChanged = new Main\Type\DateTime();
				$update = $this->documentRepository->update($current);
				if (!$update->isSuccess())
				{
					return $update;
				}

				return (new Main\Result())->setData(['document' => $current, 'oldStatus' => $oldStatus]);
			},
			$ordinaryB2B,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$checkpoint = $this->checkActiveMutationLease($document, $ordinaryB2B);
		if (!$checkpoint->isSuccess())
		{
			return $checkpoint;
		}
		$current = $result->getData()['document'];
		$effects = (new ChangeDocumentStatus(
			$current,
			Type\DocumentStatus::UPLOADED,
			persistedOldStatus: $result->getData()['oldStatus'],
		))->launch();
		if (!$effects->isSuccess())
		{
			return $effects;
		}

		return $result;
	}

	public function getEditUrl(string $uid, int $userId): Main\Result
	{
		$result = new Main\Result();

		['document' => $document, 'blank' => $blank, 'result' => $extractionResult] = $this->extractDocumentAndBlank($uid);
		if (!$extractionResult->isSuccess())
		{
			return $extractionResult;
		}
		$editableResult = isset($this->acceptedDocumentGuard)
			? $this->acceptedDocumentGuard->checkEditable($document)
			: new Main\Result();
		if (!$editableResult->isSuccess())
		{
			return $editableResult;
		}

		if (!Type\DocumentScenario::isB2EScenario($document->scenario))
		{
			return $result->addError(new Main\Error('Editing is only available for B2E documents'));
		}

		if (!Type\DocumentStatus::isEditableByDocument($document))
		{
			return $result->addError(new Main\Error('Document status does not allow editing'));
		}

		return $this->diskService->getEditUrl($blank, $userId, $document->title, $uid);
	}

	public function applyEditedFile(string $documentUid, int $diskFileId, int $userId): Main\Result
	{
		$result = new Main\Result();
		$pendingDocument = isset($this->documentRepository)
			? $this->documentRepository->getByUid($documentUid)
			: null;
		$pendingContext = $pendingDocument?->id === null || $this->isOrdinaryB2BMutation($pendingDocument)
			? null
			: $this->acceptedDocumentGuard->getDocumentMutationContext($pendingDocument->id);
		if (
			$pendingContext?->kind === DocumentMutationContext::KIND_EDITOR
			&& ($pendingContext->details['cleanupState'] ?? null) === 'pending'
		)
		{
			return $this->recoverPendingDocumentMutation($pendingDocument->id);
		}

		$validateResult = $this->diskService->getValidatedDiskFileById($diskFileId, $userId);
		if (!$validateResult->isSuccess())
		{
			return $result->addErrors($validateResult->getErrors());
		}

		/** @var \Bitrix\Disk\File $diskFile */
		$diskFile = $validateResult->getData()['diskFile'];

		['document' => $document, 'result' => $extractionResult] = $this->extractDocumentAndBlank($documentUid);
		if (!$extractionResult->isSuccess())
		{
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $extractionResult;
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			$guardResult = $this->runWithDocumentMutation(
				$document,
				fn(): Main\Result => $this->applyValidatedEditedFile($documentUid, $diskFile, $userId),
				DocumentMutationContext::KIND_EDITOR,
				[
					'documentUid' => $documentUid,
					'oldBlankId' => $document->blankId,
					'diskFileId' => $diskFileId,
					'userId' => $userId,
				],
			);
			if (
				!$guardResult->isSuccess()
				&& ($guardResult->getData()['mutationOutcomeUnknown'] ?? false) !== true
				&& $this->acceptedDocumentGuard->getDocumentMutationContext($document->id) === null
			)
			{
				$this->diskService->deleteDiskFile($diskFile, $userId);
			}

			return $guardResult;
		}

		return $this->applyValidatedEditedFile($documentUid, $diskFile, $userId);
	}

	private function applyValidatedEditedFile(
		string $documentUid,
		\Bitrix\Disk\File $diskFile,
		int $userId,
	): Main\Result
	{
		$result = new Main\Result();
		['document' => $document, 'blank' => $blank, 'result' => $extractionResult] = $this->extractDocumentAndBlank(
			$documentUid,
		);
		if (!$extractionResult->isSuccess())
		{
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $extractionResult;
		}
		$resolvedContext = $document->id === null
			? null
			: ($this->activeMutationContexts[$document->id] ?? null);
		if ($resolvedContext?->phase === DocumentMutationContext::PHASE_EXTERNAL_APPLIED)
		{
			$newBlankId = (int)($resolvedContext->details['newBlankId'] ?? 0);
			if ($newBlankId < 1)
			{
				return (new Main\Result())->addError(new Main\Error('Resolved editor blank is missing'));
			}

			$changeResult = $this->changeBlankAndUpload(
				$documentUid,
				$newBlankId,
				copyBlocksFromPreviousBlank: (bool)($resolvedContext->details['copyBlocksFromPreviousBlank'] ?? false),
				autoDetectType: (bool)($resolvedContext->details['autoDetectType'] ?? false),
			);
			if ($changeResult->isSuccess())
			{
				$cleanupResult = $this->cleanupEditedDiskFile($document, $diskFile, $userId);
				if (!$cleanupResult->isSuccess())
				{
					return $cleanupResult;
				}
			}
			else
			{
				$changeResult->setData(array_replace(
					$changeResult->getData(),
					['mutationOutcomeUnknown' => true],
				));
			}

			return $changeResult;
		}

		if (!Type\DocumentScenario::isB2EScenario($document->scenario))
		{
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $result->addError(new Main\Error('Editing is only available for B2E documents'));
		}

		if (!Type\DocumentStatus::isEditableByDocument($document))
		{
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $result->addError(new Main\Error('Document status does not allow editing'));
		}

		$cloneResult = $this->cloneDiskFile($diskFile);
		if (!$cloneResult->isSuccess())
		{
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $result->addErrors($cloneResult->getErrors());
		}
		$clonedFileId = $cloneResult->getData()['fileId'];

		$blankService = $this->blankService;

		$blankResult = $blankService->createFromFileIds(
			[$clonedFileId],
			$blank->scenario ?? Type\BlankScenario::B2E,
			$blank->forTemplate,
			true,
		);
		if (!$blankResult->isSuccess())
		{
			\CFile::Delete($clonedFileId);
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $result->addErrors($blankResult->getErrors());
		}

		$newBlankId = $blankResult->getId();
		if ($document->id !== null && isset($this->activeMutationContexts[$document->id]))
		{
			$detailsResult = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$this->activeMutationContexts[$document->id],
				['newBlankId' => $newBlankId, 'ownedFileId' => $clonedFileId],
			);
			if (!$detailsResult->isSuccess())
			{
				$blankService->rollbackById($newBlankId);
				$this->diskService->deleteDiskFile($diskFile, $userId);

				return $detailsResult;
			}
			$this->activeMutationContexts[$document->id] = $detailsResult->getData()['context'];
		}

		$changeResult = $this->changeBlankAndUpload(
			$documentUid,
			$newBlankId,
			copyBlocksFromPreviousBlank: !$blank->hasPlaceholders,
		);
		if (!$changeResult->isSuccess())
		{
			if (($changeResult->getData()['mutationOutcomeUnknown'] ?? false) === true)
			{
				return $changeResult;
			}
			$blankService->rollbackById($newBlankId);
			$this->diskService->deleteDiskFile($diskFile, $userId);

			return $result->addErrors($changeResult->getErrors());
		}

		$cleanupResult = $this->cleanupEditedDiskFile($document, $diskFile, $userId);
		if (!$cleanupResult->isSuccess())
		{
			return $cleanupResult;
		}

		$result->setData([
			'blankId' => $newBlankId,
			'document' => $changeResult->getData()['document'] ?? $document,
		]);

		return $result;
	}

	private function cleanupEditedDiskFile(
		Item\Document $document,
		\Bitrix\Disk\File $diskFile,
		int $userId,
	): Main\Result
	{
		$context = $document->id === null ? null : ($this->activeMutationContexts[$document->id] ?? null);
		if ($context !== null)
		{
			$checkpoint = $this->acceptedDocumentGuard->updateDocumentMutationDetails($context, [
				'cleanupState' => 'pending',
				'cleanupDiskFileId' => (int)($context->details['diskFileId'] ?? 0),
				'manualResolution' => null,
			]);
			if (!$checkpoint->isSuccess())
			{
				return $checkpoint;
			}
			$context = $checkpoint->getData()['context'];
			$this->activeMutationContexts[$document->id] = $context;
		}

		$cleanup = $this->diskService->deleteDiskFile($diskFile, $userId);
		if (!$cleanup->isSuccess())
		{
			$cleanup->setData(array_replace((array)$cleanup->getData(), ['mutationOutcomeUnknown' => true]));

			return $cleanup;
		}
		if ($context !== null)
		{
			$checkpoint = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$context,
				['cleanupState' => 'done'],
			);
			if (!$checkpoint->isSuccess())
			{
				$checkpoint->setData(array_replace(
					(array)$checkpoint->getData(),
					['mutationOutcomeUnknown' => true],
				));

				return $checkpoint;
			}
			$this->activeMutationContexts[$document->id] = $checkpoint->getData()['context'];
		}

		return $cleanup;
	}

	protected function cloneDiskFile(\Bitrix\Disk\File $diskFile): Main\Result
	{
		$result = new Main\Result();
		$fileId = $diskFile->getFileId();
		if (!$fileId)
		{
			return $result->addError(new Main\Error('Disk file has no associated CFile'));
		}

		$fileArray = \CFile::MakeFileArray($fileId);
		if (!$fileArray)
		{
			return $result->addError(new Main\Error('Failed to read file from disk'));
		}

		$diskFileName = $diskFile->getName();
		if ($diskFileName)
		{
			$fileArray['name'] = $diskFileName;
		}

		$clonedFileId = \CFile::SaveFile($fileArray, 'sign');
		if (!$clonedFileId)
		{
			return $result->addError(new Main\Error('Failed to clone file from disk'));
		}

		return $result->setData(['fileId' => $clonedFileId]);
	}

	public function discardEditedFile(int $diskFileId, int $userId): Main\Result
	{
		return $this->diskService->deleteDiskFileById($diskFileId, $userId);
	}

	public function recoverPendingDocumentMutation(int $documentId): Main\Result
	{
		$document = $this->documentRepository->getById($documentId);
		if ($document === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($this->isOrdinaryB2BMutation($document))
		{
			return (new Main\Result())->setData(['resolved' => true]);
		}
		$context = $this->acceptedDocumentGuard->getDocumentMutationContext($documentId);
		if ($context === null)
		{
			return (new Main\Result())->setData(['resolved' => true]);
		}

		$result = $this->acceptedDocumentGuard->recoverDocumentMutation(
			$documentId,
			fn(int $id, string $token, DocumentMutationContext $recoveryContext): Main\Result => $this->resolveDocumentMutation($document, $recoveryContext->kind, $recoveryContext),
		);
		if (
			$result->isSuccess()
			&& $context->kind === DocumentMutationContext::KIND_EDITOR
			&& ($context->details['cleanupState'] ?? null) === 'pending'
		)
		{
			$current = $this->documentRepository->getById($documentId);
			if ($current?->blankId !== null)
			{
				$result->setData(array_replace($result->getData(), [
					'blankId' => (int)$current->blankId,
					'document' => $current,
				]));
			}
		}

		return $result;
	}

	/**
	 * Reuse document file on the signing server
	 *
	 * @param string $documentUid
	 * @param int $blankId
	 * @return Result
	 */
	private function reuse(
		string $documentUid,
		int $blankId,
		?DocumentMutationContext $mutationContext = null,
		?int $ordinaryDocumentId = null,
	): Main\Result
	{
		$result = new Main\Result();
		$apiDocument = Service\Container::instance()
			->getApiDocumentService()
		;

		$lastDocumentByBlankId = $this->getLastByBlankId($blankId);

		if ($lastDocumentByBlankId === null)
		{
			return $result->addError(new Main\Error('Last document can not be empty'));
		}

		if ($lastDocumentByBlankId->uid === null)
		{
			return $result->addError(new Main\Error('Last document uid can not be empty'));
		}

		if ($lastDocumentByBlankId->uid === $documentUid)
		{
			return $result->addError(new Main\Error('No other document to reuse blank from'));
		}

		$documentReuseRequest = new Item\Api\Document\ReuseRequest($documentUid, $lastDocumentByBlankId->uid);
		if ($mutationContext !== null)
		{
			$lease = $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
				$mutationContext,
				static fn(): Main\Result => new Main\Result(),
			);
			if (!$lease->isSuccess())
			{
				return $lease;
			}
		}
		elseif ($ordinaryDocumentId !== null)
		{
			$checkpoint = $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks(
				$ordinaryDocumentId,
				static fn(): Main\Result => new Main\Result(),
			);
			if (!$checkpoint->isSuccess())
			{
				return $checkpoint;
			}
		}
		$documentReuseResponse = $apiDocument->reuse($documentReuseRequest);
		if (!$documentReuseResponse->isSuccess())
		{
			return (new Main\Result())->addErrors($documentReuseResponse->getErrors());
		}

		return $result;
	}

	/**
	 * @param string $uid
	 * @param int|null $blankId
	 *
	 * @return array{document: Item\Document, blank: Item\Blank, result: Main\Result}
	 */
	public function extractDocumentAndBlank(string $uid, ?int $blankId = null): array
	{
		$result = (new Main\Result());
		try
		{
			$document = $this->documentRepository->getByUid($uid);
		}
		catch (Main\ObjectPropertyException|Main\ArgumentException|Main\SystemException $e)
		{
			$document = null;
		}

		if (!$document)
		{
			$result->addError(new Main\Error(Loc::getMessage('SIGN_SERVICE_DOCUMENT_NOT_FOUND')));
		}

		$blankId = $blankId ?: $document?->blankId;
		try
		{
			// A missing document leaves no blank id to look up: reading it off the document would
			// turn a reported error into a TypeError of the caller.
			$blank = $blankId === null ? null : $this->blankRepository->getById($blankId);
		}
		catch (Main\ObjectPropertyException|Main\ArgumentException|Main\SystemException $e)
		{
			$blank = null;
		}

		if (!$blank)
		{
			$result->addError(
				new Main\Error(Loc::getMessage('SIGN_SERVICE_DOCUMENT_BLANK_NOT_FOUND')),
			);
		}

		return [
			'document' => $document,
			'blank' => $blank,
			'result' => $result,
		];
	}

	/**
	 * Get document by uid or null if not found
	 *
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function getByUid(string $uid): ?Item\Document
	{
		return $this->documentRepository->getByUid($uid);
	}

	public function getById(int $id): ?Item\Document
	{
		return $this->documentRepository->getById($id);
	}

	public function getUserLastDocuments(int $userId, int $limit = 10): Item\DocumentCollection
	{
		return $this->documentRepository->listLastByUserCreateId($userId, $limit);
	}

	/**
	 * Configure and start signing process
	 *
	 * @param string $uid
	 *
	 * @return \Bitrix\Main\Result|ConfigureResult
	 */
	public function configureAndStart(string $uid): Main\Result|ConfigureResult
	{
		$document = $this->documentRepository->getByUid($uid);
		if ($document === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		return $this->runConfigureMutation($document, null);
	}

	public function configureAndStartForWizardOperation(
		int $wizardOperationId,
		string $uid,
	): Main\Result|ConfigureResult
	{
		$document = $this->documentRepository->getByUid($uid);
		if ($document?->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		return $this->runConfigureMutation($document, $wizardOperationId);
	}

	public function resolveWizardMutationManually(
		int $documentId,
		string $token,
		string $kind,
		string $requestFingerprint,
		string $decision,
		string $evidence,
		?string $nextKind = null,
		?string $nextPhase = null,
	): Main\Result
	{
		return (new ManualDocumentMutationService($this->acceptedDocumentGuard))->resolve(
			$documentId,
			$token,
			$kind,
			$requestFingerprint,
			$decision,
			$evidence,
			$nextKind,
			$nextPhase,
		);
	}

	public function resolveCorruptedWizardMutationManually(
		int $documentId,
		string $token,
		string $decision,
		string $evidence,
	): Main\Result
	{
		return (new ManualDocumentMutationService($this->acceptedDocumentGuard))->resolveCorrupted(
			$documentId,
			$token,
			$decision,
			$evidence,
		);
	}

	private function launchConfigureAndStart(string $uid): Main\Result|ConfigureResult
	{
		return (new ConfigureFillAndStart(
			$uid,
			mutationContext: $this->activeConfigureMutationContext,
			acceptedDocumentGuard: $this->acceptedDocumentGuard,
			profileFieldUpdater: $this->profileFieldUpdater,
		))->launch();
	}

	private function runConfigureMutation(
		Item\Document $document,
		?int $wizardOperationId,
	): Main\Result|ConfigureResult
	{
		if ($document->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($wizardOperationId === null && $this->activeConfigureMutationContext === null
			&& $this->isOrdinaryB2BMutation($document))
		{
			return $this->sourceMutationLock->run(
				(string)$document->uid,
				function() use ($document): Main\Result {
					$checkpoint = $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks(
						$document->id,
						static fn(): Main\Result => new Main\Result(),
					);
					if (!$checkpoint->isSuccess())
					{
						return $checkpoint;
					}

					return $this->launchConfigureAndStart((string)$document->uid);
				},
			);
		}
		$details = ['documentUid' => (string)$document->uid];
		$kind = match ($document->status)
		{
			Type\DocumentStatus::READY => DocumentMutationContext::KIND_FILL,
			Type\DocumentStatus::SIGNING => DocumentMutationContext::KIND_SIGNING,
			default => DocumentMutationContext::KIND_CONFIGURE,
		};
		$begin = $this->beginDocumentMutationWithRecovery(
			$document,
			$kind,
			$details,
			$wizardOperationId,
		);
		if (!$begin->isSuccess())
		{
			return $begin;
		}

		/** @var DocumentMutationContext $context */
		$context = $begin->getData()['context'];
		$this->activeConfigureMutationContext = $context;
		$this->activeMutationTokens[$document->id] = $context->token;
		$this->activeMutationContexts[$document->id] = $context;
		try
		{
			$result = $this->launchConfigureAndStart((string)$document->uid);
		}
		catch (\Throwable $exception)
		{
			$this->acceptedDocumentGuard->markDocumentMutationUnknown($context);
			unset($this->activeMutationTokens[$document->id]);
			unset($this->activeMutationContexts[$document->id]);
			$this->activeConfigureMutationContext = null;

			throw $exception;
		}
		unset($this->activeMutationTokens[$document->id]);
		unset($this->activeMutationContexts[$document->id]);
		$this->activeConfigureMutationContext = null;
		if (($result->getData()['mutationOutcomeUnknown'] ?? false) === true)
		{
			$currentContext = $this->acceptedDocumentGuard->getDocumentMutationContext($document->id);
			if ($currentContext !== null)
			{
				$this->acceptedDocumentGuard->markDocumentMutationUnknown($currentContext);
			}

			return $result;
		}
		if (!$result->isSuccess() && ($result->getData()['mutationSafeAbort'] ?? false) !== true)
		{
			$currentContext = $this->acceptedDocumentGuard->getDocumentMutationContext($document->id);
			if ($currentContext !== null && $currentContext->phase !== DocumentMutationContext::PHASE_PREPARED)
			{
				$result->setData(array_replace($result->getData(), ['mutationOutcomeUnknown' => true]));

				return $result;
			}
		}
		$finish = $this->acceptedDocumentGuard->finalizeDocumentMutationContext(
			$context,
			static fn(): Main\Result => new Main\Result(),
		);
		if (!$finish->isSuccess())
		{
			$result->addErrors($finish->getErrors());
		}

		return $result;
	}

	/**
	 * Get last document by blank id
	 *
	 * @param int $blankId
	 *
	 * @return \Bitrix\Sign\Item\Document|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getLastByBlankId(int $blankId): ?Item\Document
	{
		return $this->documentRepository->getLastByBlankId($blankId);
	}

	public function canEditBlank(Item\Document $document): bool
	{
		return in_array($document->status, [null, Type\DocumentStatus::NEW], true);
	}

	public function refreshEntityNumber(Item\Document $document): Main\Result
	{
		$entity = $this->documentEntityFactory->getByDocument($document);
		if ($entity === null)
		{
			return (new Main\Result())->addError(new Main\Error("Document doesnt contains linked crm entity"));
		}

		$entity->refreshNumber();

		return new Main\Result();
	}

	public function rollbackDocument(int $documentId): Main\Result
	{
		$document = $this->getById($documentId);
		if ($document === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		$deleteResult = $this->guardDocumentWrite(
			$document,
			function () use ($documentId): Main\Result
			{
				$currentDocument = $this->getById($documentId);
				if ($currentDocument === null)
				{
					return (new Main\Result())->addError(new Main\Error('Document not found'));
				}
				if (!in_array($currentDocument->entityType, EntityType::getAll(), true))
				{
					return (new Main\Result())->addError(new Main\Error('Invalid document entityType'));
				}

				$documentResult = $this->documentRepository->delete($currentDocument);
				if (!$documentResult->isSuccess())
				{
					return $documentResult;
				}

				$deleteMembersResult = $this->memberRepository->deleteAllByDocumentId($documentId);
				if (!$deleteMembersResult->isSuccess())
				{
					return $deleteMembersResult;
				}

				if ($currentDocument->templateId)
				{
					$templateFolderRelationResult = $this->templateFolderRelationRepository->deleteByIdAndType(
						$currentDocument->templateId,
						Template\EntityType::TEMPLATE,
					);
					if (!$templateFolderRelationResult->isSuccess())
					{
						return $templateFolderRelationResult;
					}

					$templateDeleteResult = $this->documentTemplateRepository->deleteById($currentDocument->templateId);
					if (!$templateDeleteResult->isSuccess())
					{
						return $templateDeleteResult;
					}
				}

				return (new Main\Result())->setData(['document' => $currentDocument]);
			},
		);
		if (!$deleteResult->isSuccess())
		{
			return $deleteResult;
		}

		return $this->cleanupRolledBackDocument($deleteResult->getData()['document']);
	}

	protected function cleanupRolledBackDocument(Item\Document $document): Main\Result
	{
		if ($document->blankId !== null)
		{
			Container::instance()
				->getDocumentPlaceholderCacheService()
				->deleteRawPlaceholders($document->id, $document->blankId)
			;
		}

		$smartDocument = $this->documentEntityFactory->getByDocument($document);
		if ($smartDocument && $smartDocument->getId())
		{
			$sendDeleteEntityPullEventResult = (new SendDeleteEntityPullEvent($document))->launch();
			if (!$sendDeleteEntityPullEventResult->isSuccess())
			{
				return $sendDeleteEntityPullEventResult;
			}

			$smartDocumentDeleteResult = $smartDocument->delete();
			if (!$smartDocumentDeleteResult->isSuccess())
			{
				return $smartDocumentDeleteResult;
			}
		}

		if ($document->blankId && $document->groupId === null)
		{
			if ($this->documentRepository->getCountByBlankId($document->blankId) > 0)
			{
				return new Main\Result();
			}

			$blank = $this->blankRepository->getById($document->blankId);
			if ($blank === null)
			{
				return (new Main\Result())->addError(new Main\Error('Blank not found'));
			}

			return $this->blankService->deleteWithResources($blank);
		}

		return new Main\Result();
	}

	public function rollbackDocumentByUid(string $uid): Main\Result
	{
		$document = $this->getByUid($uid);
		if ($document?->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		return $this->rollbackDocument($document->id);
	}

	public function rollbackNewDocument(int $documentId): Main\Result
	{
		return $this->rollbackDocument($documentId);
	}

	public function rollbackNewDocumentByUid(string $uid): Main\Result
	{
		$document = $this->getByUid($uid);
		if ($document?->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		return $this->rollbackNewDocument($document->id);
	}

	public function canBeChanged(Item\Document $document): bool
	{
		if ($document->uid === null)
		{
			return true;
		}

		return !in_array(
			$document->status,
			DocumentStatus::getEnding(),
			true,
		);
	}

	/**
	 * Takes the snapshot of the document fields, of the member composition and of the company
	 * the smart process card points at, the document can be returned to.
	 *
	 * @param ?Item\Document\Configure\Plan $plan what the caller is going to apply, where it keeps such
	 *        a plan: the card is read only for a plan that can move the composition the card mirrors,
	 *        because only such a plan can move the company of the card. Null captures the whole state.
	 *
	 * @see self::restoreState()
	 */
	public function captureState(
		Item\Document $document,
		?Item\Document\Configure\Plan $plan = null,
	): Item\Document\State
	{
		return Item\Document\State::capture(
			$document,
			$this->memberRepository->listByDocumentId((int)$document->id),
			$plan === null || $plan->movesMemberComposition() ? $this->readMyCompanyId($document) : null,
		);
	}

	/**
	 * Null when the document has no card behind it: there is no company to know about, and the
	 * restore has nothing to put back.
	 */
	private function readMyCompanyId(Item\Document $document): ?int
	{
		$entity = $this->documentEntityFactory->getByDocument($document);

		return $entity !== null && $entity->getId() > 0 ? $entity->getCompanyId() : null;
	}

	/**
	 * Returns the document to the captured state, including the fields that were empty.
	 *
	 * @param ?Item\Document\Configure\Journal $journal what the caller has applied, where it keeps
	 *        such a journal: the parts of the snapshot the run never touched are left alone.
	 *
	 * @see self::captureState()
	 */
	public function restoreState(
		Item\Document\State $state,
		?Item\Document\Configure\Journal $journal = null,
	): Main\Result
	{
		return (new RestoreState($state, $journal))->launch();
	}

	private function makeDocNameFromBlank(
		Item\Blank $blank,
		?Document\Entity\Dummy $entity = null,
		bool $appendDate = true,
	): string
	{
		// generate doc name from blank (first file) name
		$name = \Bitrix\Main\IO\Path::replaceInvalidFilename($blank->title, fn() => '');
		$name = trim(str_replace('.' . Path::getExtension($name ?? ''), '', Path::getName($name ?? '')));
		$ellipsis = mb_strlen($name) > self::DOCUMENT_NAME_LENGTH_LIMIT ? '...' : '';
		$name = mb_substr($name, 0, self::DOCUMENT_NAME_LENGTH_LIMIT);
		$name = removeScriptExtension($name);
		$name .= $ellipsis;

		if ($name === '')
		{
			return $entity?->getTitle() ?? 'Document';
		}
		if (!$appendDate)
		{
			return $name;
		}

		return Loc::getMessage(
			'SIGN_SERVICE_DOCUMENT_TITLE_PLACEHOLDER',
			[
				'#DOC_NAME#' => $name,
				'#DATE#' => Main\Type\Date::createFromTimestamp(time())->toString(),
			],
		);
	}

	public function modifyRegionDocumentType(string $documentUid, string $regionDocumentType): Main\Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->modifyRegionDocumentType($documentUid, $regionDocumentType),
			);
		}

		$document->regionDocumentType = $regionDocumentType;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		return new Main\Result();
	}

	public function modifyExternalId(
		string $documentUid,
		?string $externalId,
		Type\Document\ExternalIdSourceType $sourceType,
		?int $hcmLinkSettingId,
	): Main\Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation($document, fn(): Main\Result => $this->modifyExternalId(
				$documentUid,
				$externalId,
				$sourceType,
				$hcmLinkSettingId,
			));
		}

		if ($sourceType === Type\Document\ExternalIdSourceType::MANUAL)
		{
			if (empty((string)$externalId))
			{
				return (new Main\Result())->addError(new Main\Error('ExternalId is empty'));
			}

			$document->externalId = trim($externalId);
			$document->hcmLinkExternalIdSettingId = 0;
		}
		else
		{
			$checkDocumentIntegrationResult = $this->checkDocumentIntegration($document);
			if (!$checkDocumentIntegrationResult->isSuccess())
			{
				return $checkDocumentIntegrationResult;
			}

			if ((int)$hcmLinkSettingId < 1)
			{
				return (new Main\Result())->addError(new Main\Error('Empty hcmLinkSettingId'));
			}

			if (!Container::instance()->getHcmLinkFieldService()->isExternalIdSettingFieldById($hcmLinkSettingId))
			{
				return (new Main\Result())->addError(new Main\Error('Invalid hcmLinkSettingId'));
			}

			$document->externalId = null;
			$document->hcmLinkExternalIdSettingId = $hcmLinkSettingId;
		}
		$document->externalIdSourceType = $sourceType;

		$updateResult = $this->updateDocumentWithMutationFence($document, $ordinaryB2B);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		if ($sourceType === Type\Document\ExternalIdSourceType::MANUAL)
		{
			$checkpoint = $this->checkActiveMutationLease($document, $ordinaryB2B);
			if (!$checkpoint->isSuccess())
			{
				return $checkpoint;
			}
			try
			{
				$this->refreshSmartDocumentTitle($document);
			}
			catch (\Throwable $exception)
			{
				$this->logDocumentFailure(
					'Failed to refresh the smart document title of {documentUid}: {errorsText}',
					$document,
					$exception,
				);
			}
		}

		return new Main\Result();
	}

	public function modifyHcmLinkDocumentType(
		string $documentUid,
		?int $hcmLinkSettingId,
	): Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation(
				$document,
				fn(): Result => $this->modifyHcmLinkDocumentType($documentUid, $hcmLinkSettingId),
			);
		}

		if ($hcmLinkSettingId > 0)
		{
			$checkDocumentIntegrationResult = $this->checkDocumentIntegration($document);
			if (!$checkDocumentIntegrationResult->isSuccess())
			{
				return $checkDocumentIntegrationResult;
			}

			if (!Container::instance()->getHcmLinkFieldService()->isDocumentTypeSettingFieldById($hcmLinkSettingId))
			{
				return (new Main\Result())->addError(new Main\Error('Invalid hcmLinkSettingId'));
			}
		}

		$document->hcmLinkDocumentTypeSettingId = $hcmLinkSettingId ?? 0;

		$updateResult = $this->updateDocumentWithMutationFence($document, $ordinaryB2B);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		return new Main\Result();
	}

    public function modifyScheme(string $documentUid, string $scheme): Main\Result
    {
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): Main\Result => $this->modifyScheme($documentUid, $scheme),
			);
		}

		if (!Type\DocumentScenario::isB2EScenario($document->scenario))
		{
			return (new Main\Result())->addError(new Main\Error('Modification of scheme is only available for documents of b2e scenario'));
		}

		if (!Type\Document\SchemeType::isValid($scheme))
		{
			return (new Main\Result())->addError(new Main\Error('Invalid scheme type'));
		}

		$document->scheme = $scheme;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		return new Main\Result();
    }

	public function unsetEntityId(Item\Document $document): Result
	{
		return $this->documentRepository->unsetEntityId($document);
	}

	public function isCurrentUserCanEditDocument(Item\Document $document): bool
	{
		$result = (new CheckDocumentAccess(
			$document,
			PermissionDictionary::SIGN_CRM_SMART_B2E_DOC_WRITE,
		))->launch();

		return $result->isSuccess();
	}

	public function modifyExternalDate(
		string $documentUid,
		Type\Document\ExternalDateCreateSourceType $sourceType,
		?string $externalDate = null,
		?int $hcmLinkSettingId = null,
	): Main\Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		$ordinaryB2B = $this->isOrdinaryB2BMutation($document);
		if (
			$document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& !$ordinaryB2B
		)
		{
			return $this->runWithDocumentMutation($document, fn(): Main\Result => $this->modifyExternalDate(
				$documentUid,
				$sourceType,
				$externalDate,
				$hcmLinkSettingId,
			));
		}

		if ($sourceType == Type\Document\ExternalDateCreateSourceType::MANUAL)
		{
			if (empty($externalDate))
			{
				return (new Main\Result())->addError(new Main\Error('Empty date'));
			}

			\CTimeZone::Disable();
			try
			{
				$date = Main\Type\DateTime::createFromUserTime($externalDate);
			}
			catch (Main\ObjectException $exception)
			{
				return (new Main\Result())->addError(new Main\Error('Incorrect date format'));
			}
			finally
			{
				\CTimeZone::Enable();
			}

			$document->externalDateCreateSourceType = Type\Document\ExternalDateCreateSourceType::MANUAL;
			$document->externalDateCreate = $date->disableUserTime();
			$document->hcmLinkDateSettingId = 0;
		}
		else
		{
			$checkDocumentIntegrationResult = $this->checkDocumentIntegration($document);
			if (!$checkDocumentIntegrationResult->isSuccess())
			{
				return $checkDocumentIntegrationResult;
			}

			if (empty($hcmLinkSettingId))
			{
				return (new Main\Result())->addError(new Main\Error('Empty hcmLinkSettingId'));
			}

			if (!Container::instance()->getHcmLinkFieldService()->isDateSettingFieldById($hcmLinkSettingId))
			{
				return (new Main\Result())->addError(new Main\Error('Invalid hcmLinkSettingId'));
			}

			$document->externalDateCreateSourceType = Type\Document\ExternalDateCreateSourceType::HCMLINK;
			$document->externalDateCreate = null;
			$document->hcmLinkDateSettingId = $hcmLinkSettingId;
		}

		$updateResult = $this->updateDocumentWithMutationFence($document, $ordinaryB2B);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		return new Main\Result();
	}

	private function checkDocumentIntegration(Item\Document $document): Main\Result
	{
		$result = new Main\Result();
		if (!$this->isIntegrationDocumentSettingsAvailableForProvider($document->providerCode))
		{
			return $result->addError(new Main\Error('Invalid document provider code'));
		}

		if (!Container::instance()->getHcmLinkService()->isAvailable())
		{
			return $result->addError(new Main\Error('Integration is not available', 'HCM_LINK_NOT_AVAILABLE'));
		}

		if ((int)$document->hcmLinkCompanyId < 1)
		{
			return $result->addError(new Main\Error('Incorrect hcmLinkCompanyId', 'HCM_LINK_NOT_AVAILABLE'));
		}

		if (!Container::instance()->getHcmLinkService()->isCompanyExistWithId((int)$document->hcmLinkCompanyId))
		{
			return $result->addError(new Main\Error('HcmLinkCompany not found', 'HCM_LINK_NOT_AVAILABLE'));
		}

		return $result;
	}

	public function modifyHcmLinkCompanyId(string $documentUid, ?int $hcmLinkCompanyId = null): ?Main\Result
	{
		$document = $this->documentRepository->getByUid($documentUid);
		if (!$document || !$this->canBeChanged($document))
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($this->acceptedDocumentGuardDepth === 0)
		{
			return $this->guardDocumentWrite(
				$document,
				fn(): ?Main\Result => $this->modifyHcmLinkCompanyId($documentUid, $hcmLinkCompanyId),
			);
		}

		$document->hcmLinkCompanyId = $hcmLinkCompanyId ?? 0;
		$updateResult = $this->updateDocumentWithMutationFence($document);
		if (!$updateResult->isSuccess())
		{
			return (new Main\Result())->addError(new Main\Error('Error when trying to save document'));
		}

		return new Main\Result();
	}

	public function resolveDocumentByCrmEntity(string $entityType, int $entityId): ?Item\Document
	{
		return $this->documentRepository
			->getByEntityIdAndType($entityId, $entityType)
		;
	}

	public function getSignDocumentBySmartDocumentId(int $entityId): ?Item\Document
	{
		return $this->resolveDocumentByCrmEntity(EntityType::SMART, $entityId);
	}

	private function makeTemplateForDocument(
		Item\Document $document,
		string $title,
		int $currentUserId,
	): Result|CreateTemplateResult
	{
		$template = new Item\Document\Template(
			title: $title ?: 'Template title',
			createdById: $currentUserId,
			modifiedById: $currentUserId,
			visibility: Visibility::INVISIBLE,
		);
		$result = $this->documentTemplateRepository->add($template);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$document->templateId = $template->id;

		return new CreateTemplateResult($template);
	}

	private function makeTemplateFolderRelation(Item\Document\Template $template): CreateTemplateFolderRelationResult|Result
	{
		if (!$template->id)
		{
			return (new Main\Result())->addError(new Main\Error('Incorrect template id'));
		}
		$currentUserId = (int)CurrentUser::get()->getId();
		if (!$currentUserId)
		{
			return (new Main\Result())->addError(new Main\Error('User not found'));
		}

		$template = $this->documentTemplateRepository->getById($template?->id);
		if ($template === null)
		{
			return (new Main\Result())->addError(new Main\Error('Template not found'));
		}

		$templateFolderRelation = new TemplateFolderRelation(
			entityId: $template->id,
			entityType: Template\EntityType::TEMPLATE,
			createdById: $currentUserId,
			parentId: 0,
		);

		$result = $this->templateFolderRelationRepository->add($templateFolderRelation);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return new CreateTemplateFolderRelationResult($templateFolderRelation);
	}

	/**
	 * @param string $title
	 * @param Item\Blank $blank
	 * @param Document\Entity\Dummy|null $entity
	 * @param bool $appendDate
	 *
	 * @return string
	 */
	public function makeDocumentTitle(
		string $title,
		Item\Blank $blank,
		?Document\Entity\Dummy $entity,
		bool $appendDate = true,
	): string
	{
		return $title !== ''
			? $title
			: $this->makeDocNameFromBlank($blank, $entity, $appendDate)
		;
	}

	public function getMyCompanyIdByDocument(Item\Document $document): ?int
	{
		if ($document->id === null)
		{
			return null;
		}

		$companyMember = $this->memberRepository->getCompanyMemberByDocument(
			$document->id,
		);

		return $companyMember?->entityId;
	}

	/**
	 * @return list<int, int> Document id to company id
	 */
	public function listMyCompanyIdsForDocuments(Item\DocumentCollection $documents): array
	{
		$companyIds = [];
		foreach ($documents as $document)
		{
			if ($document === null)
			{
				continue;
			}

			if ($document->id === null)
			{
				continue;
			}

			$companyId = $this->getMyCompanyIdByDocument($document);
			if ($companyId !== null)
			{
				$companyIds[$document->id] = $companyId;
			}
		}

		return $companyIds;
	}

	public function getLastCreatedEmployeeDocumentFromDocuments(int $creatorUserId, Item\DocumentCollection $documents): ?Item\Document
	{
		$documentIds = $documents->listIdsWithoutNull();
		if (empty($documentIds))
		{
			return null;
		}

		$lastDocument = $this->documentRepository->getByCreatedFromDocumentIdsAndInitiatedByTypeAndCreatedByIdOrderedByDateCreateDesc(
			$documentIds,
			Type\Document\InitiatedByType::EMPLOYEE,
			$creatorUserId,
		);

		return $lastDocument;
	}

	public function getDocumentEntity(Item\Document $document): ?Document\Entity\Dummy
	{
		return $this->documentEntityFactory->getByDocument($document);
	}

	public function getByTemplateId(int $templateId): ?Item\Document
	{
		if ($templateId < 1)
		{
			return null;
		}

		return $this->documentRepository->getByTemplateId($templateId);
	}

	public function getByTemplateIds(int ...$ids): Item\DocumentCollection
	{
		return $this->documentRepository->getByTemplateIds(...$ids);
	}

	private function fireDocumentUpdatedTimelineEvent(Item\Document $document): void
	{
		if (!\Bitrix\Main\Loader::includeModule('crm'))
		{
			return;
		}

		/**
		 * @see \CCrmOwnerType::SmartB2eDocument
		 * @see \CCrmOwnerType::SmartDocument
		 */
		$itemFactory = \Bitrix\Crm\Service\Container::getInstance()->getFactory($document->entityTypeId);

		if (
			$itemFactory
			&& $item = $itemFactory->getItem($document->entityId)
		)
		{
			\Bitrix\Crm\Activity\Provider\SignB2eDocument::onDocumentUpdate($item->getId());
		}
	}

	private function isIntegrationDocumentSettingsAvailableForProvider(?string $providerCode): bool
	{
		return $providerCode && $providerCode !== ProviderCode::SES_RU;
	}

	public function hasMoreThan(int $count, string $scenarioType): bool
	{
		$scenarios = match ($scenarioType)
		{
			Type\DocumentScenario::SCENARIO_TYPE_B2B => Type\DocumentScenario::getB2BScenarios(),
			Type\DocumentScenario::SCENARIO_TYPE_B2E => Type\DocumentScenario::getB2EScenarios(),
			default => [],
		};

		return $this->documentRepository->countByScenarios($scenarios) > $count;
	}

	private function isOrdinaryB2BMutation(Item\Document $document): bool
	{
		return $document->id !== null
			&& !isset($this->activeMutationTokens[$document->id])
			&& !isset($this->activeMutationContexts[$document->id])
			&& isset($this->acceptedDocumentGuard)
			&& $this->acceptedDocumentGuard->isOrdinaryB2BDocument($document->id);
	}

	private function guardDocumentWrite(
		Item\Document $document,
		callable $write,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		if ($document->id === null || !isset($this->acceptedDocumentGuard))
		{
			return $this->runGuardedWrite($write);
		}

		$guardedWrite = fn(): Main\Result => $this->runGuardedWrite($write);
		$context = $this->activeMutationContexts[$document->id] ?? null;
		if ($context !== null)
		{
			return $this->acceptedDocumentGuard->withDocumentMutationContextLocks($context, $guardedWrite);
		}
		$token = $this->activeMutationTokens[$document->id] ?? null;
		if ($token !== null)
		{
			return $this->acceptedDocumentGuard->withDocumentMutationLocks(
				$document->id,
				$token,
				$guardedWrite,
			);
		}

		if ($requireOrdinaryB2B || $this->isOrdinaryB2BMutation($document))
		{
			return $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks($document->id, $guardedWrite);
		}

		return $this->acceptedDocumentGuard->withDocumentLocks(
			[$document->id],
			$guardedWrite,
		);
	}

	private function checkActiveMutationLease(
		Item\Document $document,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		if ($document->id === null)
		{
			return new Main\Result();
		}
		$context = $this->activeMutationContexts[$document->id] ?? null;
		if ($context === null)
		{
			$token = $this->activeMutationTokens[$document->id] ?? null;
			if ($token !== null)
			{
				return $this->acceptedDocumentGuard->withDocumentMutationLocks(
					$document->id, $token, static fn(): Main\Result => new Main\Result(),
				);
			}
			if ($requireOrdinaryB2B || $this->isOrdinaryB2BMutation($document))
			{
				return $this->acceptedDocumentGuard->withOrdinaryB2BDocumentLocks(
					$document->id, static fn(): Main\Result => new Main\Result(),
				);
			}

			return new Main\Result();
		}

		return $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
			$context,
			static fn(): Main\Result => new Main\Result(),
		);
	}

	private function updateDocumentWithMutationFence(
		Item\Document $document,
		bool $requireOrdinaryB2B = false,
	): Main\Result
	{
		$ordinaryB2B = $requireOrdinaryB2B || $this->isOrdinaryB2BMutation($document);
		if (
			$document->id === null
			|| $this->acceptedDocumentGuardDepth > 0
			|| (
				!$ordinaryB2B
				&& !isset($this->activeMutationTokens[$document->id])
			)
		)
		{
			return $this->documentRepository->update($document);
		}

		return $this->guardDocumentWrite(
			$document,
			fn(): Main\Result => $this->documentRepository->update($document),
			$ordinaryB2B,
		);
	}

	/** @param array<string, int|string|null> $details */
	private function runWithDocumentMutation(
		Item\Document $document,
		callable $write,
		string $kind = DocumentMutationContext::KIND_GENERIC,
		array $details = [],
	): Main\Result
	{
		if ($document->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}

		$beginResult = $this->beginDocumentMutationWithRecovery($document, $kind, $details);
		if (!$beginResult->isSuccess())
		{
			return $beginResult;
		}
		if (($beginResult->getData()['mutationRecovered'] ?? false) === true)
		{
			return (new Main\Result())->setData([
				'document' => $this->documentRepository->getById($document->id) ?? $document,
			]);
		}

		/** @var DocumentMutationContext $context */
		$context = $beginResult->getData()['context'];
		$token = $context->token;
		$this->activeMutationTokens[$document->id] = $token;
		$this->activeMutationContexts[$document->id] = $context;
		if ($context->phase !== DocumentMutationContext::PHASE_EXTERNAL_APPLIED)
		{
			$pendingResult = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
				$context,
				$kind,
				DocumentMutationContext::PHASE_EXTERNAL_PENDING,
			);
			if (!$pendingResult->isSuccess())
			{
				unset($this->activeMutationTokens[$document->id], $this->activeMutationContexts[$document->id]);

				return $pendingResult;
			}
			$context = $pendingResult->getData()['context'];
			$this->activeMutationContexts[$document->id] = $context;
		}
		try
		{
			$result = $write();
			$result = $result instanceof Main\Result ? $result : new Main\Result();
		}
		catch (\Throwable $exception)
		{
			if ($this->isRecoverableMutationKind($kind))
			{
				$this->acceptedDocumentGuard->markDocumentMutationUnknown(
					$this->activeMutationContexts[$document->id] ?? $context,
				);
			}
			else
			{
				$this->acceptedDocumentGuard->endDocumentMutation($document->id, $token);
			}
			unset($this->activeMutationTokens[$document->id]);
			unset($this->activeMutationContexts[$document->id]);

			throw $exception;
		}
		if (($result->getData()['mutationOutcomeUnknown'] ?? false) === true)
		{
			$this->acceptedDocumentGuard->markDocumentMutationUnknown(
				$this->activeMutationContexts[$document->id] ?? $context,
			);
			unset($this->activeMutationTokens[$document->id]);
			unset($this->activeMutationContexts[$document->id]);

			return $result;
		}

		$endResult = $this->acceptedDocumentGuard->endDocumentMutation($document->id, $token);
		unset($this->activeMutationTokens[$document->id]);
		unset($this->activeMutationContexts[$document->id]);
		if (!$endResult->isSuccess())
		{
			$result->addErrors($endResult->getErrors());
		}

		return $result;
	}

	/** @param array<string, int|string|null> $details */
	private function beginDocumentMutationWithRecovery(
		Item\Document $document,
		string $kind,
		array $details,
		?int $wizardOperationId = null,
	): Main\Result
	{
		$begin = $wizardOperationId === null
			? $this->acceptedDocumentGuard->beginDocumentMutation($document->id, $kind, $details)
			: $this->acceptedDocumentGuard->beginDocumentMutationForWizardOperation(
				$wizardOperationId,
				$document->id,
				$kind,
				$details,
			);
		if ($begin->isSuccess() || $begin->getError()?->getCode() !== AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_PENDING)
		{
			return $begin;
		}
		$resume = $this->acceptedDocumentGuard->resumeManuallyResolvedMutation(
			$document->id,
			$kind,
			$details,
		);
		if ($resume->isSuccess())
		{
			return $resume;
		}

		$recovery = $this->acceptedDocumentGuard->recoverDocumentMutation(
			$document->id,
			fn(int $documentId, string $token, DocumentMutationContext $context): Main\Result => $this->resolveDocumentMutation($document, $kind, $context),
			$kind,
			$details,
		);
		if (!$recovery->isSuccess())
		{
			if ($recovery->getError()?->getCode() === AcceptedDocumentGuard::ERROR_DOCUMENT_MUTATION_MANUAL_PENDING)
			{
				$recovery->setData([
					'recoveryStatus' => (new ManualDocumentMutationService($this->acceptedDocumentGuard))
						->getStatus($document->id)
						->getData(),
				]);
			}

			return $recovery;
		}
		if (($recovery->getData()['context'] ?? null) instanceof DocumentMutationContext)
		{
			return $recovery;
		}
		if (($recovery->getData()['completedRequest'] ?? false) === true)
		{
			return (new Main\Result())->setData(['mutationRecovered' => true]);
		}
		if (($recovery->getData()['startRequestedMutation'] ?? false) === true)
		{
			return $wizardOperationId === null
				? $this->acceptedDocumentGuard->beginDocumentMutation($document->id, $kind, $details)
				: $this->acceptedDocumentGuard->beginDocumentMutationForWizardOperation(
					$wizardOperationId,
					$document->id,
					$kind,
					$details,
				);
		}

		return $wizardOperationId === null
			? $this->acceptedDocumentGuard->beginDocumentMutation($document->id, $kind, $details)
			: $this->acceptedDocumentGuard->beginDocumentMutationForWizardOperation(
				$wizardOperationId,
				$document->id,
				$kind,
				$details,
			);
	}

	private function resolveDocumentMutation(
		Item\Document $requestedDocument,
		string $requestedKind,
		DocumentMutationContext $context,
	): Main\Result
	{
		$recoveryPhase = $context->details['recoveryPhase'] ?? null;
		if (!is_string($recoveryPhase))
		{
			return (new Main\Result())->addError(new Main\Error('Document mutation recovery phase is missing'));
		}
		$current = $this->documentRepository->getById($context->documentId);
		if (
			$current === null
			|| ($context->details['documentUid'] ?? $current->uid) !== $current->uid
		)
		{
			return (new Main\Result())->addError(new Main\Error('Document mutation requires manual reconciliation'));
		}
		$profileEffectState = $context->details['profileEffectState'] ?? null;
		if ($context->kind === DocumentMutationContext::KIND_FILL && $profileEffectState === 'external_pending')
		{
			return (new Main\Result())->setData(['manualPending' => true]);
		}
		if ($context->kind === DocumentMutationContext::KIND_FILL && $profileEffectState === 'reserved')
		{
			return (new Main\Result())->setData(['retryAllowed' => true]);
		}
		if (in_array($context->kind, [
			DocumentMutationContext::KIND_UPLOAD,
			DocumentMutationContext::KIND_CHANGE_BLANK,
			DocumentMutationContext::KIND_EDITOR,
		], true))
		{
			return $this->reconcileFileMutation($current, $context);
		}
		if ($context->kind === DocumentMutationContext::KIND_DATE_SIGN_UNTIL)
		{
			$expected = $context->details['dateSignUntilTimestamp'] ?? null;
			if ($current->dateSignUntil?->getTimestamp() === $expected)
			{
				return (new Main\Result())->setData(['resolved' => true, 'completedRequest' => true]);
			}

			return (new Main\Result())->setData([
				'retryAllowed' => $this->mutationRequestMatches($requestedKind, $requestedDocument, $context),
			]);
		}
		if (
			$context->kind === DocumentMutationContext::KIND_READY
			&& $current->status === Type\DocumentStatus::READY
		)
		{
			return $this->recoverReadyStatusEffects($current, $context);
		}
		if (
			$context->kind === DocumentMutationContext::KIND_SIGNING
			&& $current->status === Type\DocumentStatus::SIGNING
		)
		{
			$recovery = (new SigningStart(
				(string)$current->uid,
				mutationContext: $context,
				acceptedDocumentGuard: $this->acceptedDocumentGuard,
			))->recoverPersistedStatusEffects();

			return $recovery->isSuccess()
				? (new Main\Result())->setData(['resolved' => true])
				: $recovery;
		}

		$resolved = match ($context->kind)
		{
			DocumentMutationContext::KIND_CONFIGURE => in_array(
				$current->status,
				[Type\DocumentStatus::READY, Type\DocumentStatus::SIGNING],
				true,
			),
			DocumentMutationContext::KIND_SIGNING_START => $current->status === Type\DocumentStatus::SIGNING,
			DocumentMutationContext::KIND_FILL => in_array(
				$current->status,
				[Type\DocumentStatus::READY, Type\DocumentStatus::SIGNING],
				true,
			),
			DocumentMutationContext::KIND_READY,
			DocumentMutationContext::KIND_SIGNING => $recoveryPhase === DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
			DocumentMutationContext::KIND_UPLOAD => $current->status === Type\DocumentStatus::UPLOADED,
			DocumentMutationContext::KIND_CHANGE_BLANK,
			DocumentMutationContext::KIND_EDITOR => isset($context->details['newBlankId'])
				&& $current->blankId === (int)$context->details['newBlankId'],
			default => $recoveryPhase === DocumentMutationContext::PHASE_LOCAL_COMMITTED,
		};
		if ($resolved)
		{
			return (new Main\Result())->setData(['resolved' => true]);
		}

		if ($recoveryPhase === DocumentMutationContext::PHASE_EXTERNAL_CONFIGURED)
		{
			return (new Main\Result())->setData([
				'retryAllowed' => true,
				'retryKind' => DocumentMutationContext::KIND_FILL,
				'retryPhase' => DocumentMutationContext::PHASE_FILL_PENDING,
			]);
		}
		if (in_array($recoveryPhase, [
			DocumentMutationContext::PHASE_EXTERNAL_FILLED,
			DocumentMutationContext::PHASE_LOCAL_FIELDS_COMMITTED,
			DocumentMutationContext::PHASE_EXTERNAL_STARTED,
		], true))
		{
			return (new Main\Result())->setData([
				'retryAllowed' => true,
				'retryKind' => $context->kind,
				'retryPhase' => $recoveryPhase,
			]);
		}
		if (in_array($recoveryPhase, [
			DocumentMutationContext::PHASE_PREPARED,
			DocumentMutationContext::PHASE_FILL_PENDING,
		], true))
		{
			return (new Main\Result())->setData(['retryAllowed' => true]);
		}

		return (new Main\Result())->setData(['manualPending' => true]);
	}

	private function reconcileFileMutation(
		Item\Document $document,
		DocumentMutationContext $context,
	): Main\Result
	{
		$recoveryPhase = $context->details['recoveryPhase'] ?? null;
		$expectedBlankId = (int)($context->details['newBlankId'] ?? 0);
		if (
			$recoveryPhase === DocumentMutationContext::PHASE_PREPARED
			|| ($expectedBlankId > 0 && $document->blankId !== $expectedBlankId)
		)
		{
			return (new Main\Result())->setData(['retryAllowed' => true]);
		}
		if (!in_array($recoveryPhase, [
			DocumentMutationContext::PHASE_EXTERNAL_PENDING,
			DocumentMutationContext::PHASE_UNKNOWN,
			DocumentMutationContext::PHASE_LOCAL_COMMITTED,
		], true))
		{
			return (new Main\Result())->addError(new Main\Error('File mutation requires manual reconciliation'));
		}

		if ($document->status !== Type\DocumentStatus::UPLOADED)
		{
			return (new Main\Result())->setData(['manualPending' => true]);
		}
		if ($context->kind === DocumentMutationContext::KIND_EDITOR)
		{
			$diskFileId = (int)($context->details['diskFileId'] ?? 0);
			$userId = (int)($context->details['userId'] ?? 0);
			if ($diskFileId > 0 && $userId > 0)
			{
				$cleanup = $this->diskService->deleteOwnedDiskFileByIdIdempotently($diskFileId, $userId);
				if (!$cleanup->isSuccess())
				{
					return $cleanup;
				}
			}
		}

		return (new Main\Result())->setData(['resolved' => true, 'completedRequest' => true]);
	}

	private function mutationRequestMatches(
		string $requestedKind,
		Item\Document $requestedDocument,
		DocumentMutationContext $context,
	): bool
	{
		if ($requestedKind !== $context->kind)
		{
			return false;
		}

		return ($context->details['documentUid'] ?? null) === $requestedDocument->uid;
	}

	private function recoverReadyStatusEffects(
		Item\Document $document,
		DocumentMutationContext $context,
	): Main\Result
	{
		if ($context->phase === DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE)
		{
			return (new Main\Result())->setData(['resolved' => true]);
		}
		$effects = (new ChangeDocumentStatus(
			$document,
			Type\DocumentStatus::READY,
			persistedOldStatus: Type\DocumentStatus::UPLOADED,
			effectRunner: function(string $name, callable $callback) use (&$context): Main\Result {
				return $this->runRecoveredStatusEffect($context, $name, $callback);
			},
		))->launch();
		if (!$effects->isSuccess())
		{
			return $effects;
		}
		$transition = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
			$context,
			DocumentMutationContext::KIND_READY,
			DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
		);

		return $transition->isSuccess()
			? (new Main\Result())->setData(['resolved' => true])
			: $transition;
	}

	private function runRecoveredStatusEffect(
		DocumentMutationContext &$context,
		string $name,
		callable $callback,
	): Main\Result
	{
		$effect = self::WIZARD_STATUS_EFFECT_BITS[$name] ?? null;
		if ($effect === null)
		{
			return (new Main\Result())->addError(new Main\Error('Unknown status effect'));
		}
		$mask = (int)($context->details['effectsMask'] ?? 0);
		if (($mask & $effect) === $effect)
		{
			return new Main\Result();
		}
		$reserveBefore = !in_array($name, ['crm_status', 'invite_cards', 'pull', 'analytics'], true);
		if ($reserveBefore)
		{
			$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$context,
				['effectsMask' => $mask | $effect],
			);
			if (!$reservation->isSuccess())
			{
				return $reservation;
			}
			$context = $reservation->getData()['context'];
		}
		$result = $callback();
		$result = $result instanceof Main\Result ? $result : new Main\Result();
		if (!$result->isSuccess() || $reserveBefore)
		{
			return $result;
		}
		$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
			$context,
			['effectsMask' => $mask | $effect],
		);
		if ($reservation->isSuccess())
		{
			$context = $reservation->getData()['context'];
		}

		return $reservation;
	}

	private function isRecoverableMutationKind(string $kind): bool
	{
		return in_array($kind, [
			DocumentMutationContext::KIND_CONFIGURE,
			DocumentMutationContext::KIND_FILL,
			DocumentMutationContext::KIND_READY,
			DocumentMutationContext::KIND_SIGNING_START,
			DocumentMutationContext::KIND_SIGNING,
			DocumentMutationContext::KIND_UPLOAD,
			DocumentMutationContext::KIND_CHANGE_BLANK,
			DocumentMutationContext::KIND_EDITOR,
			DocumentMutationContext::KIND_DATE_SIGN_UNTIL,
		], true);
	}

	private function runGuardedWrite(callable $write): Main\Result
	{
		$this->acceptedDocumentGuardDepth++;
		try
		{
			$result = $write();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		finally
		{
			$this->acceptedDocumentGuardDepth--;
		}
	}

	private function shouldGuardDocumentWrite(?int $documentId): bool
	{
		return $this->acceptedDocumentGuardDepth === 0;
	}
}
