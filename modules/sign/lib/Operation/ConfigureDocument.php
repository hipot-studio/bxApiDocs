<?php

namespace Bitrix\Sign\Operation;

use Bitrix\Crm\Service\Container;
use Bitrix\Main;
use Bitrix\Main\PhoneNumber;
use Bitrix\Sign\Compatibility\Document\Scheme;
use Bitrix\Sign\Compatibility\Role;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Contract;
use Psr\Log\LoggerInterface;
use Bitrix\Sign\Factory;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Integration\Bitrix24\B2eTariff;
use Bitrix\Sign\Integration\CRM\Model\EventData;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Api\Document\Signing\ConfigureRequest;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Block;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\BlockCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\FieldCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Member;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\MemberCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Owner;
use Bitrix\Sign\Item\B2e\RequiredField;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Repository\RequiredFieldRepository;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\FieldType;
use Bitrix\Sign\Type\Member\ChannelType;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Throwable;

class ConfigureDocument implements Contract\Operation
{
	private const STATUS_EFFECT_BITS = [
		'module_event' => 1,
		'legal_log' => 2,
		'hr_message' => 4,
		'crm_status' => 8,
		'invite_cards' => 16,
		'pull' => 32,
		'chat' => 64,
		'analytics' => 128,
		'crm_sending' => 256,
	];
	private const DEFAULT_DATE_FORMAT = 'Y-m-d';

	private Factory\Api\Property\Request\Field\Fill\Value $fieldsFillRequestValueFactory;
	private Factory\Field $fieldFactory;
	private Service\Providers\ProfileProvider $profileProvider;
	private Service\Sign\DocumentService $documentService;
	private Service\Sign\MemberService $memberService;
	private Service\Cache\Memory\Sign\UserCache $userCache;
	private MemberRepository $memberRepository;
	private readonly RequiredFieldRepository $requiredFieldRepository;
	private readonly Service\Api\Document\SigningService $apiDocumentSigningService;
	private readonly Service\Sign\BlockService $signBlockService;
	private readonly Service\Sign\Document\ProviderCodeService $providerCodeService;
	private readonly Service\Sign\Document\DirectorSigningGuardService $directorSigningGuardService;
	private readonly LoggerInterface $logger;
	private readonly Service\Integration\HumanResources\HcmLinkService $hcmLinkService;
	private readonly Service\Integration\HumanResources\HcmLinkFieldService $hcmLinkFieldService;
	private Service\Placeholder\FieldAlias\FieldAliasService $fieldAliasService;
	private bool $documentHasPlaceholders = false;
	private ?DocumentMutationContext $currentMutationContext = null;
	private ?Main\Result $requiredFieldsWriteResult = null;
	private readonly Service\Placeholder\Restriction\RequiredFieldRegistrationCache $requiredFieldRegistrationCache;

	public function __construct(
		private readonly string $uid,
		?Service\Sign\DocumentService $documentService = null,
		?Service\Sign\MemberService $memberService = null,
		?MemberRepository $memberRepository = null,
		?RequiredFieldRepository $requiredFieldRepository = null,
		?Service\Cache\Memory\Sign\UserCache $userCache = null,
		?Service\Integration\HumanResources\HcmLinkService $hcmLinkService = null,
		?Service\Placeholder\Restriction\RequiredFieldRegistrationCache $requiredFieldRegistrationCache = null,
		private readonly ?DocumentMutationContext $mutationContext = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
	) {
		$container = Service\Container::instance();
		$this->fieldsFillRequestValueFactory = new Factory\Api\Property\Request\Field\Fill\Value();
		$this->fieldFactory = new Factory\Field();
		$this->profileProvider = $container->getServiceProfileProvider();
		$this->documentService = $documentService ?? $container->getDocumentService();
		$this->memberService = $memberService ?? $container->getMemberService();
		$this->userCache = $userCache ?? new Service\Cache\Memory\Sign\UserCache();
		$this->profileProvider->setCache($this->userCache);
		$this->memberService->setProfileProviderCache($this->userCache);
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
		$this->requiredFieldRepository = $requiredFieldRepository ?? $container->getRequiredFieldRepository();
		$this->apiDocumentSigningService = $container->getApiDocumentSigningService();
		$this->signBlockService = $container->getSignBlockService();
		$this->providerCodeService = $container->getProviderCodeService();
		$this->directorSigningGuardService = $container->getDirectorSigningGuardService();
		$this->logger = $container->getLogger('Operation');
		$this->hcmLinkService = $hcmLinkService ?? $container->getHcmLinkService();
		$this->hcmLinkFieldService = $container->getHcmLinkFieldService();
		$this->fieldAliasService = $container->getFieldAliasService();
		$this->currentMutationContext = $this->mutationContext;
		$this->requiredFieldRegistrationCache = $requiredFieldRegistrationCache
			?? new Service\Placeholder\Restriction\RequiredFieldRegistrationCache();
	}

	public function launch(): Main\Result
	{
		$document = $this->documentService->getByUid($this->uid);
		if (!$document)
		{
			return (new Main\Result())->addError(new Main\Error('Document not found'));
		}
		if ($document->blankId === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document doesnt contains blank'));
		}

		$blank = Service\Container::instance()->getSignBlankService()->getById($document->blankId);
		$this->documentHasPlaceholders = $blank?->hasPlaceholders ?? false;

		if (Type\DocumentScenario::isB2eScenarioByDocument($document))
		{
			if (!Storage::instance()->isB2eAvailable())
			{
				return (new Main\Result())->addError(new Main\Error('Document scenario not available'));
			}
			if (B2eTariff::instance()->isB2eRestrictedInCurrentTariff())
			{
				return (new Main\Result())->addError(B2eTariff::instance()->getCommonAccessError());
			}
		}

		if ($document->status !== DocumentStatus::UPLOADED)
		{
			return (new Main\Result())->addError(new Main\Error(
				message: 'Document has improper status',
				code: 'SIGN_DOCUMENT_INCORRECT_STATUS',
				customData: [
					'has' => $document->status,
					'expected' => [DocumentStatus::UPLOADED],
				],
			));
		}

		$directorSigningResult = $this->directorSigningGuardService->check($document);
		if (!$directorSigningResult->isSuccess())
		{
			return $directorSigningResult;
		}

		$members = $this->memberRepository
			->setUserCache($this->userCache)
			->listByDocumentId($document->id)
		;

		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$validateHcmLinkSettingResult = $this->validateHcmLinkSetting($document);
		if (!$validateHcmLinkSettingResult->isSuccess())
		{
			return $validateHcmLinkSettingResult;
		}

		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$validateHcmLinkResult = $this->fillAndValidateHcmLinkEmployees($document, $members);
		if (!$validateHcmLinkResult->isSuccess())
		{
			return $validateHcmLinkResult;
		}

		$memberCollection = new MemberCollection();
		$owner = new Owner($document->initiator);
		foreach ($members as $member)
		{
			$memberChannelValue = $member->channelValue === ''
				? null
				: $member->channelValue;

			$channelType = $member->channelType;
			// todo: remove it later
			if (DocumentScenario::isB2EScenario($document->scenario))
			{
				$channelType = ChannelType::IDLE;
			}

			if ($channelType === ChannelType::PHONE)
			{
				$memberChannelValue = PhoneNumber\Parser::getInstance()
					->parse($member->channelValue)
					->format(PhoneNumber\Format::E164)
				;
			}

			if (
				!$owner->channelType
				&& $member->role === Type\Member\Role::ASSIGNEE
				&& $member->entityType === \Bitrix\Sign\Type\Member\EntityType::COMPANY
			)
			{
				$company = Main\Loader::includeModule('crm')
					? Container::getInstance()
						->getFactory(\CCrmOwnerType::Company)
						->getItem($member->entityId)
					: null;

				$owner = new Owner(
					name: $document->initiator,
					companyName: $company?->getTitle(),
					channelType: $channelType,
					channelValue: $memberChannelValue,
				);
			}

			$userId = (int)$this->memberService->getUserIdForMember($member, $document);

			$requestMember = new Member(
				party: $member->party,
				channel: new Member\Channel(
					type: $channelType, value: $memberChannelValue,
				),
				uid: $member->uid,
				userId: $userId,
				name: $this->getMemberNameToSend($member),
				role: $member->role ?? Role::createByParty($member->party),
				gender: $this->getMemberGenderToSend($userId),
				signingMethod: $member->signingMethod,
			);

			if (DocumentScenario::isB2EScenario($document->scenario))
			{
				$requestMember->avatarUrl = Service\Container::instance()
					->getUrlGeneratorService()
					->makeMemberAvatarLoadUrl($member)
				;
				if (in_array($member->role, [Type\Member\Role::SIGNER, Type\Member\Role::ASSIGNEE], true))
				{
					$userId = $this->memberService->getUserIdForMember($member);
					$requestMember->sesSigningLogin = $this->getUserModelById($userId)?->getLogin();
				}
			}

			$memberCollection->addItem($requestMember);
		}

		$signersCount = $members->filterByRole(Type\Member\Role::SIGNER)->count();
		if (
			Type\DocumentScenario::isB2eScenarioByDocument($document)
			&& B2eTariff::instance()->isB2eSignersCountRestricted($signersCount)
		)
		{
			return (new Main\Result())->addError(B2eTariff::instance()->getSignersCountAccessError());
		}

		$memberFieldsCollection = $this->signBlockService
			->loadBlocksAndDataByDocument(
			   document: $document,
			   skipSecurity: true,
			)
		;
		if (!$memberFieldsCollection->isSuccess())
		{
			return $memberFieldsCollection;
		}
		$blocks = $memberFieldsCollection->getBlocks();
		if ($blocks === null)
		{
			return (new Main\Result())->addError(new Main\Error('Blocks doesnt loaded'));
		}
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$generation = null;
		if (Type\DocumentScenario::isB2eScenarioByDocument($document)
			&& $this->requiredFieldRegistrationCache->supportsGeneration())
		{
			try
			{
				$generation = $this->requiredFieldRegistrationCache->beginRefresh($document->id);
			}
			catch (Throwable)
			{
				$generation = null;
			}
			if ($generation === null)
			{
				return (new Main\Result())->addError(new Main\Error(
					'Could not start required fields refresh', 'SIGN_REQUIRED_FIELDS_REFRESH_FAILED',
				));
			}
		}
		$requiredFields = $this->createRequiredFields($document, $members, $generation);
		if ($this->requiredFieldsWriteResult !== null && !$this->requiredFieldsWriteResult->isSuccess())
		{
			return $this->requiredFieldsWriteResult;
		}
		
		foreach ($requiredFields as $requiredField)
		{
			$memberForField = $members->findFirstByParty($requiredField->party);
			if ($memberForField !== null)
			{
				$requiredField->alias = $this->generateFieldAlias($requiredField->name, $memberForField, $document);
			}
		}
		
		$registeredFields = new Item\FieldCollection(...$requiredFields);
		$requestFields = new FieldCollection(...array_map(
			static fn ($field) => Item\Api\Property\Request\Signing\Configure\Field::createFromFieldItem($field),
			$requiredFields->toArray(),
		));

		$requestBlocksResult = $this->createRequestBlocks($document, $members, $blocks, $requestFields, $registeredFields);
		if (!$requestBlocksResult->isSuccess())
		{
			return $requestBlocksResult;
		}
		$requestBlocks = $requestBlocksResult->getData()['blocks'];

		$this->appendFullNamePartFields($document, $members, $registeredFields, $requestFields);

		$isB2eScenario = DocumentScenario::isB2eScenarioByDocument($document);
		if ($isB2eScenario)
		{
			$result = $this->mutationContext === null
				? $this->providerCodeService->loadByDocument($document)
				: $this->providerCodeService->loadByDocumentForMutation($this->mutationContext, $document);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$document = $result->getData()['document'] ?? $document;
		}

		$culture = Main\Application::getInstance()->getContext()->getCulture();
		$document->configuredDateFormat = $culture?->getDateFormat() ?? self::DEFAULT_DATE_FORMAT;
		$resumingFill = $this->currentMutationContext?->kind === DocumentMutationContext::KIND_FILL;
		if (!$resumingFill)
		{
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_CONFIGURE,
				DocumentMutationContext::PHASE_EXTERNAL_PENDING,
			);
			if (!$stageResult->isSuccess())
			{
				return $stageResult;
			}

			try
			{
				$response = $this->apiDocumentSigningService->configure(new ConfigureRequest(
				documentUid: $document->uid,
				title: $this->documentService->getComposedTitleByDocument($document),
				owner: $owner,
				parties: $document->parties,
				scenario: $document->scenario,
				fields: $requestFields,
				blocks: $requestBlocks,
				members: $memberCollection,
				langId: $document->langId,
				companyUid: $document->companyUid,
				nameFormat: $this->profileProvider->getNameFormat(),
				regionDocumentType: $document->regionDocumentType,
				externalId: $document->externalId,
				titleWithoutNumber: $document->title,
				scheme: $this->getDocumentScheme($document),
				externalDateCreate: $document->externalDateCreate?->format(self::DEFAULT_DATE_FORMAT) ?? '',
				dateFormat: $document->configuredDateFormat,
				dateTimeFormat: $culture?->getDateTimeFormat(),
				weekStart: $culture?->getWeekStart(),
				signUntilTimestamp: $document->dateSignUntil?->getTimestamp(),
				));
			}
			catch (\Throwable $exception)
			{
				$this->markMutationUnknown();

				throw $exception;
			}

			if (!$response->isSuccess())
			{
				return (new Main\Result())
					->addErrors($response->getErrors())
					->setData(['mutationSafeAbort' => true])
				;
			}
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_CONFIGURE,
				DocumentMutationContext::PHASE_EXTERNAL_CONFIGURED,
			);
			if (!$stageResult->isSuccess())
			{
				$this->markMutationUnknown();

				return $stageResult;
			}
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_FILL,
				DocumentMutationContext::PHASE_FILL_PENDING,
			);
			if (!$stageResult->isSuccess())
			{
				return $stageResult;
			}
		}

		if ($this->currentMutationContext?->phase !== DocumentMutationContext::PHASE_EXTERNAL_FILLED)
		{
			try
			{
				$result = $this->fillCommonFields($registeredFields, $document);
			}
			catch (\Throwable $exception)
			{
				$this->markMutationUnknown();

				throw $exception;
			}
			if (!$result->isSuccess())
			{
				return (new Main\Result())
					->addErrors($result->getErrors())
					->setData(['mutationSafeAbort' => true])
				;
			}
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_FILL,
				DocumentMutationContext::PHASE_EXTERNAL_FILLED,
			);
			if (!$stageResult->isSuccess())
			{
				$this->markMutationUnknown();

				return $stageResult;
			}
		}
		if ($this->currentMutationContext?->phase !== DocumentMutationContext::PHASE_LOCAL_FIELDS_COMMITTED)
		{
			$stageResult = $this->advanceMutationStage(
				DocumentMutationContext::KIND_FILL,
				DocumentMutationContext::PHASE_LOCAL_FIELDS_COMMITTED,
			);
			if (!$stageResult->isSuccess())
			{
				return $stageResult;
			}
		}

		$changeStatusResult = $this->currentMutationContext === null || $this->acceptedDocumentGuard === null
			? (new ChangeDocumentStatus($document, Type\DocumentStatus::READY))->launch()
			: $this->advanceMutationStage(
				DocumentMutationContext::KIND_READY,
				DocumentMutationContext::PHASE_LOCAL_STATUS_COMMITTED,
				function() use ($document): Main\Result {
					$current = Service\Container::instance()->getDocumentRepository()->getById((int)$document->id);
					if ($current === null || $current->status !== DocumentStatus::UPLOADED)
					{
						return (new Main\Result())->addError(new Main\Error('Document changed before configure commit'));
					}
					$current->status = Type\DocumentStatus::READY;
					$current->configuredDateFormat = $document->configuredDateFormat;
					$current->dateStatusChanged = new Main\Type\DateTime();

					return Service\Container::instance()->getDocumentRepository()->update($current);
				},
			);
		if (!$changeStatusResult->isSuccess())
		{
			return $changeStatusResult;
		}
		if ($this->mutationContext === null)
		{
			//also saving $document->configuredDateFormat
			Service\Container::instance()->getDocumentRepository()->update($document);
		}
		$statusEffectsResult = $this->mutationContext === null
			? new Main\Result()
			: (new ChangeDocumentStatus(
					$document,
					Type\DocumentStatus::READY,
					persistedOldStatus: Type\DocumentStatus::UPLOADED,
					effectRunner: fn(string $name, callable $callback): Main\Result => $this->runStatusEffect(
						$name,
						$callback,
					),
				))->launch();
		if (!$statusEffectsResult->isSuccess())
		{
			return $statusEffectsResult;
		}
		$statusChangedEventResult = $this->mutationContext === null
			? $this->sendStatusChangedEvent($document)
			: $this->runStatusEffect(
				'crm_sending',
				fn(): Main\Result => $this->sendStatusChangedEvent($document),
			);
		if (!$statusChangedEventResult->isSuccess())
		{
			return $statusChangedEventResult;
		}
		$stageResult = $this->advanceMutationStage(
			DocumentMutationContext::KIND_READY,
			DocumentMutationContext::PHASE_STATUS_EFFECTS_DONE,
		);
		if (!$stageResult->isSuccess())
		{
			return $stageResult;
		}

		return (new Main\Result())->setData(['mutationContext' => $this->currentMutationContext]);
	}

	private function runStatusEffect(string $name, callable $callback): Main\Result
	{
		$effect = self::STATUS_EFFECT_BITS[$name] ?? null;
		if ($effect === null)
		{
			return (new Main\Result())->addError(new Main\Error('Unknown status effect'));
		}

		return $this->runMutationEffect(
			$effect,
			$callback,
			!in_array($name, ['crm_status', 'invite_cards', 'pull', 'analytics'], true),
		);
	}

	private function runMutationEffect(int $effect, callable $callback, bool $reserveBefore = true): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			$result = $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}
		$mask = (int)($this->currentMutationContext->details['effectsMask'] ?? 0);
		if (($mask & $effect) === $effect)
		{
			return new Main\Result();
		}
		if ($reserveBefore)
		{
			$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$this->currentMutationContext,
				['effectsMask' => $mask | $effect],
			);
			if (!$reservation->isSuccess())
			{
				return $reservation;
			}
			$this->currentMutationContext = $reservation->getData()['context'];
		}
		$result = $callback();
		$result = $result instanceof Main\Result ? $result : new Main\Result();
		if (!$result->isSuccess() || $reserveBefore)
		{
			return $result;
		}
		$reservation = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
			$this->currentMutationContext,
			['effectsMask' => $mask | $effect],
		);
		if ($reservation->isSuccess())
		{
			$this->currentMutationContext = $reservation->getData()['context'];
		}

		return $reservation;
	}

	private function createRequestBlocks(
		Item\Document $document,
		Item\MemberCollection $members,
		Item\BlockCollection $blocks,
		FieldCollection $requestFields,
		Item\FieldCollection $registeredFields,
	): Main\Result
	{
		$requestBlocks = new BlockCollection();
		$isCompanySideAbsent = $this->isCompanySideAbsent($document, $members);
		foreach ($blocks as $block)
		{
			if (
				$isCompanySideAbsent
				&& $block->role === Type\Member\Role::ASSIGNEE
				&& $block->party !== 0
			)
			{
				continue;
			}

			$memberWithBlockRole = $members->findFirstByRole($block->role);
			$requestBlock = new Block(
				party: $memberWithBlockRole?->party ?? 0,
				type: $block->type,
				blockPosition: Block\BlockPosition::createFromBlockItemPosition($block->position),
			);
			$requestBlock->style = $block->style === null
				? null
				: Block\BlockStyle::createFromBlockItemStyle($block->style);
			if ($memberWithBlockRole === null && $block->party !== 0)
			{
				return (new Main\Result())->addError(new Main\Error("Block has party: `{$block->party}` but member with party: `{$block->party}` doesnt exist"));
			}

			$fields = $this->createFields($block, $memberWithBlockRole, $document);
			foreach ($fields as $field)
			{
				$requestBlock->addFieldNames($field->name);
				if (!$requestFields->existWithName($field->name))
				{
					$requestFields->addItem(
						Item\Api\Property\Request\Signing\Configure\Field::createFromFieldItem($field),
					);
					$registeredFields->add($field);
				}
			}

			if (!$fields->isEmpty())
			{
				$requestBlocks->addItem($requestBlock);
			}
		}

		return (new Main\Result())->setData(['blocks' => $requestBlocks]);
	}

	/**
	 * A document of an employee processed without the signature of the company has no assignee,
	 * so the blocks of the company side stay unfilled on the blank.
	 */
	private function isCompanySideAbsent(Item\Document $document, Item\MemberCollection $members): bool
	{
		return $document->isInitiatedByEmployee()
			&& in_array(
				$document->processingMethod,
				[Type\Document\ProcessingMethod::REVIEW, Type\Document\ProcessingMethod::AUTO],
				true,
			)
			&& $members->findFirstByRole(Type\Member\Role::ASSIGNEE) === null
		;
	}

	private function createFields(Item\Block $block, ?Item\Member $member, Item\Document $document): Item\FieldCollection
	{
		$fields = $this->fieldFactory->createByBlocks(new Item\BlockCollection($block), $member, $document);
		
		$placeholderAlias = $block->data['placeholderAlias'] ?? null;
		
		if ($member !== null)
		{
			foreach ($fields as $field)
			{
				$parsed = NameHelper::parse($field->name);

				if (!empty($parsed['subfieldCode']))
				{
					continue;
				}
				
				if (is_string($placeholderAlias) && !empty($placeholderAlias))
				{
					$field->alias = $placeholderAlias;
				}
				else
				{
					$field->alias = $this->generateFieldAlias($field->name, $member, $document);
				}
			}
		}
		
		if (!BlockCode::isCommon($block->code))
		{
			return $fields;
		}

		$firstField = $fields->getFirst();
		if ($firstField === null)
		{
			return new Item\FieldCollection();
		}
		$value = null;

		if ($block->code === BlockCode::NUMBER)
		{
			$valueString = $block->data['text'] ?? null;
			if (is_string($valueString))
			{
				$value = new Item\Field\Value(0, text: $valueString);
			}
		}
		elseif (in_array($block->code, [BlockCode::DATE, BlockCode::TEXT], true))
		{
			$valueString = $block->data['text'] ?? null;
			if (is_string($valueString))
			{
				$value = new Item\Field\Value(0, text: $valueString);
			}
		}
		$firstField->values = $value === null ? null : new Item\Field\ValueCollection($value);

		return $fields;
	}
	
	private function generateFieldAlias(string $fieldName, Item\Member $member, Item\Document $document): ?string
	{
		if (!$this->documentHasPlaceholders)
		{
			return null;
		}

		try
		{
			$context = Service\Placeholder\FieldAlias\AliasContext::fromDocumentAndMember(
				$document,
				$member,
			);
			
			return $this->fieldAliasService->toAlias($fieldName, $context);
		}
		catch (Throwable $e)
		{
			$this->logger->error(
				"Failed to generate field alias for field '{$fieldName}': {$e->getMessage()}",
				[
					'exception' => $e,
					'fieldName' => $fieldName,
					'memberId' => $member->id,
					'documentId' => $document->id,
					'documentUid' => $document->uid,
				],
			);
			
			return null;
		}
	}

	private function createRequiredFields(
		Item\Document $document,
		Item\MemberCollection $memberCollection,
		?string $generation,
	): Item\FieldCollection
	{
		if (in_array($document->scenario, DocumentScenario::getB2EScenarios(), true))
		{
			return $this->createB2eRequiredFields($document, $memberCollection, $generation);
		}

		$result = new Item\FieldCollection();

		foreach (range(1, $document->parties) as $party)
		{
			$result->add(
				new Item\Field(
					0,
					$party,
					FieldType::SIGNATURE,
					$this->createFieldName(
						$party === 1 ? BlockCode::MY_SIGN : BlockCode::SIGN,
						FieldType::SIGNATURE,
						$party,
						null,
					),
					label: null,
					connectorType: '',
				),
			);
		}

		return $result;
	}

	private function createFieldName(string $blockCode, string $fieldType, int $party, ?string $fieldCode, ?string $subfieldCode = null): string
	{
		return NameHelper::create($blockCode, $fieldType, $party, $fieldCode, $subfieldCode);
	}

	private function fillCommonFields(
		Item\FieldCollection $registeredFields,
		Item\Document $document,
	): Item\Api\Document\Field\FillResponse|Main\Result
	{
		$memberFieldsCollection = new Item\Api\Property\Request\Field\Fill\MemberFieldsCollection();
		$generalFields = $registeredFields->filter(static fn(Item\Field $field) => $field->party === 0);
		foreach ($generalFields as $generalField)
		{
			$value = $generalField?->values?->getFirst();
			if ($value === null)
			{
				continue;
			}
			$fieldValue = $this->fieldsFillRequestValueFactory->createByValueItem($value);
			if ($fieldValue === null)
			{
				continue;
			}
			$memberFieldsCollection->addItem(
				new Item\Api\Property\Request\Field\Fill\MemberFields(
					memberId: '',
					fields: new Item\Api\Property\Request\Field\Fill\FieldCollection(
						new Item\Api\Property\Request\Field\Fill\Field(
							$generalField->name,
							new Item\Api\Property\Request\Field\Fill\FieldValuesCollection($fieldValue),
						),
					),
				),
			);
		}

		$apiDocumentFieldService = Service\Container::instance()->getApiDocumentFieldService();
		$request = new Item\Api\Document\Field\FillRequest(
			$document->uid, $memberFieldsCollection,
		);
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}

		return $apiDocumentFieldService->fill($request);
	}

	private function createB2eRequiredFields(
		Item\Document $document,
		Item\MemberCollection $memberCollection,
		?string $generation,
	): Item\FieldCollection
	{
		$fieldsCollection = new Item\FieldCollection();

		$origin = clone $document;
		$apiResult = Service\Container::instance()
			->getApiB2eProviderFieldsService()
			->loadRequiredFields($document->companyUid ?? '')
		;

		if (!$apiResult instanceof Service\Result\Sign\Block\B2eRequiredFieldsResult)
		{
			return $fieldsCollection;
		}

		$requiredFields = $this->prepareRequiredFieldsForRepresentative($apiResult->collection, $memberCollection);
		$write = function() use ($requiredFields, $document, $generation, $apiResult, $origin): Main\Result {
			$replaceResult = $this->requiredFieldRepository
				->replaceRequiredItemsCollectionForDocumentId($requiredFields, $document->id)
			;
			if ($generation !== null && $replaceResult->isSuccess() && $apiResult->isSuccess() && $apiResult->hasCompleteResponse())
			{
				$this->requiredFieldRegistrationCache->publish($origin, $apiResult->collection, $generation);
			}

			return $replaceResult;
		};
		$this->requiredFieldsWriteResult = $this->currentMutationContext !== null
			&& $this->acceptedDocumentGuard !== null
				? $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
					$this->currentMutationContext,
					$write,
				)
				: $write();
		if (!$this->requiredFieldsWriteResult->isSuccess())
		{
			return $fieldsCollection;
		}

		foreach ($requiredFields as $requiredField)
		{
			if (!$requiredField instanceof RequiredField)
			{
				continue;
			}

			$fieldsCollectionCreatedByRequired = $this->fieldFactory->createByRequired(
				$document,
				$memberCollection,
				$requiredField,
			);
			$fieldsCollection->mergeFieldsWithNoneIncludedName($fieldsCollectionCreatedByRequired);
		}

		return $fieldsCollection;
	}

	private function prepareRequiredFieldsForRepresentative(
		Item\B2e\RequiredFieldsCollection $requiredFields,
		Item\MemberCollection $memberCollection,
	): Item\B2e\RequiredFieldsCollection
	{
		$representative = $memberCollection->findFirstByRole(Type\Member\Role::ASSIGNEE);
		$result = new Item\B2e\RequiredFieldsCollection();

		foreach ($requiredFields as $requiredField)
		{
			if ($requiredField->type === FieldType::SNILS && $requiredField->role === Type\Member\Role::ASSIGNEE)
			{
				if ($representative?->signingMethod !== Type\Member\SigningMethod::GOS_KEY)
				{
					continue;
				}

				$requiredField->required = true;
			}

			$result->add($requiredField);
		}

		return $result;
	}

	/**
	 * When a role owns a full name field, register the legal name parts of that role that are not
	 * present yet, so the service always receives the parts the full name is assembled from. Part
	 * aliases are produced by the same alias layer as the placeholders (the blank has placeholders).
	 */
	private function appendFullNamePartFields(
		Item\Document $document,
		Item\MemberCollection $members,
		Item\FieldCollection $registeredFields,
		FieldCollection $requestFields,
	): void
	{
		$partFields = $this->fieldFactory->createFullNamePartFields($document, $members, $registeredFields);
		foreach ($partFields as $partField)
		{
			$memberForField = $members->findFirstByParty($partField->party);
			if ($memberForField !== null)
			{
				$partField->alias = $this->generateFieldAlias($partField->name, $memberForField, $document);
			}

			if (!$requestFields->existWithName($partField->name))
			{
				$requestFields->addItem(
					Item\Api\Property\Request\Signing\Configure\Field::createFromFieldItem($partField),
				);
				$registeredFields->add($partField);
			}
		}
	}

	private function getUserModelById(int $userId): ?Main\EO_User
	{
		$modelFromCache = $this->userCache->getLoadedModel($userId);
		if ($modelFromCache !== null)
		{
			return $modelFromCache;
		}
		$cachedFields = $this->userCache->getCachedFields();
		if (empty($cachedFields))
		{
			$cachedFields = MemberRepository::USER_CACHE_FIELDS;
			$this->userCache->setCachedFields($cachedFields);
		}

		$model = Main\UserTable::query()
			->where('ID', $userId)
			->setSelect($cachedFields)
			->fetchObject()
		;
		if ($model === null)
		{
			return null;
		}

		$this->userCache->setCacheByModel($model);

		return $model;
	}

	private function getMemberNameToSend(Item\Member $member): ?string
	{
		if ($member->role === Type\Member\Role::SIGNER && $member->entityType === Type\Member\EntityType::USER)
		{
			// legal name is going to send with fields
			return $member->name;
		}

		return $this->memberService->getMemberRepresentedName($member);
	}

	/**
	 * Unknown gender goes to the service as null instead of an empty string: null is read there as
	 * unknown, so the service keeps deducing the gender from the patronymic while declining the name.
	 */
	private function getMemberGenderToSend(int $userId): ?string
	{
		if ($userId <= 0)
		{
			return null;
		}

		$profileGender = $this->getUserModelById($userId)?->getPersonalGender();
		$gender = Type\User\Gender::tryFrom((string)$profileGender) ?? Type\User\Gender::DEFAULT;

		return $gender === Type\User\Gender::DEFAULT ? null : $gender->value;
	}

	private function sendStatusChangedEvent(Item\Document $document): Main\Result
	{
		$eventData = (new EventData())
			->setEventType(EventData::TYPE_ON_SENDING)
			->setDocumentItem($document)
		;

		try
		{
			Service\Container::instance()->getEventHandlerService()->createTimelineEvent($eventData);
		}
		catch (Main\ArgumentException|Main\ArgumentOutOfRangeException $e)
		{
		}

		return new Main\Result();
	}

	private function getDocumentScheme(Item\Document $document): ?string
	{
		if (!DocumentScenario::isB2eScenarioByDocument($document))
		{
			return null;
		}

		$result = $this->mutationContext === null
			? $this->providerCodeService->loadByDocument($document)
			: $this->providerCodeService->loadByDocumentForMutation($this->mutationContext, $document);
		if (!$result->isSuccess())
		{
			$this->logger->error(
				'Failed to load provider code by configuration. Errors: {errorsText}',
				[
					'errorsText' => implode('| ', $result->getErrorMessages()),
				],
			);

			return Type\Document\SchemeType::DEFAULT;
		}

		return $document->scheme ?? Scheme::createDefaultSchemeByProviderCode($document->providerCode);
	}

	private function markMutationUnknown(): void
	{
		if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
		}
	}

	private function checkMutationLease(): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			return new Main\Result();
		}

		return $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
			$this->currentMutationContext,
			static fn(): Main\Result => new Main\Result(),
		);
	}

	private function advanceMutationStage(
		string $kind,
		string $phase,
		?callable $callback = null,
	): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			$result = $callback === null ? new Main\Result() : $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$result = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
			$this->currentMutationContext,
			$kind,
			$phase,
			$callback,
		);
		if ($result->isSuccess() && ($result->getData()['context'] ?? null) instanceof DocumentMutationContext)
		{
			$this->currentMutationContext = $result->getData()['context'];
		}

		return $result;
	}

	private function fillAndValidateHcmLinkEmployees(Item\Document $document, Item\MemberCollection $members): Main\Result
	{
		if (!$document->hcmLinkCompanyId)
		{
			return new Main\Result();
		}
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		if (!$this->hcmLinkService->isAvailable())
		{
			return new Main\Result();
		}

		$notFilled = $members->filter(static fn(Item\Member $member) => !$member->employeeId);
		if ($notFilled->isEmpty())
		{
			return new Main\Result();
		}

		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$this->hcmLinkService->fillOneLinkedMembersWithEmployeeId($document, $notFilled, $document->representativeId);

		// The rule of who blocks the send is asked after the positions are filled: before that step the
		// position is empty for everyone, the mapped members included.
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$blocking = $this->hcmLinkService->resolveBlockingMembers($document, $notFilled);
		if (!$blocking->isEmpty())
		{
			return (new Main\Result())->addError(new Main\Error(
				Main\Localization\Loc::getMessage('SIGN_OPERATION_CONFIGURE_DOCUMENT_HCMLINK_NOT_ALL_MAPPED'),
			));
		}

		$write = function() use ($notFilled): Main\Result {
			foreach ($notFilled as $member)
			{
				$result = $this->memberRepository->update($member);
				if (!$result->isSuccess())
				{
					return $result;
				}
			}

			return new Main\Result();
		};

		return $this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null
			? $this->acceptedDocumentGuard->withDocumentMutationContextLocks(
				$this->currentMutationContext,
				$write,
			)
			: $write();
	}

	private function validateHcmLinkSetting(Item\Document $document): Main\Result
	{
		if (!$document->hcmLinkCompanyId)
		{
			return new Main\Result();
		}
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		if (!$this->hcmLinkService->isAvailable())
		{
			return new Main\Result();
		}

		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		if (!$this->hcmLinkService->isCompanyExistWithId($document->hcmLinkCompanyId))
		{
			return (new Main\Result())->addError(new Main\Error('Company not found'));
		}

		if ($document->externalDateCreateSourceType === Type\Document\ExternalDateCreateSourceType::HCMLINK)
		{
			$lease = $this->checkMutationLease();
			if (!$lease->isSuccess())
			{
				return $lease;
			}
			if (!$this->hcmLinkFieldService->isDateSettingFieldById($document->hcmLinkDateSettingId))
			{
				return (new Main\Result())->addError(
					new Main\Error(
						Main\Localization\Loc::getMessage('SIGN_OPERATION_CONFIGURE_DOCUMENT_HCMLINK_SETTING_INVALID_DATE'),
					),
				);
			}
		}

		if ($document->externalIdSourceType === Type\Document\ExternalIdSourceType::HCMLINK)
		{
			$lease = $this->checkMutationLease();
			if (!$lease->isSuccess())
			{
				return $lease;
			}
			if (!$this->hcmLinkFieldService->isExternalIdSettingFieldById($document->hcmLinkExternalIdSettingId))
			{
				return (new Main\Result())->addError(
					new Main\Error(
						Main\Localization\Loc::getMessage('SIGN_OPERATION_CONFIGURE_DOCUMENT_HCMLINK_SETTING_INVALID_EXTERNAL_ID'),
					),
				);
			}
		}

		if ($document->hcmLinkDocumentTypeSettingId > 0)
		{
			$lease = $this->checkMutationLease();
			if (!$lease->isSuccess())
			{
				return $lease;
			}
			if (!$this->hcmLinkFieldService->isDocumentTypeSettingFieldById($document->hcmLinkDocumentTypeSettingId))
			{
				return (new Main\Result())->addError(
					new Main\Error(
						Main\Localization\Loc::getMessage('SIGN_OPERATION_CONFIGURE_DOCUMENT_HCMLINK_SETTING_INVALID_DOCUMENT_TYPE'),
					),
				);
			}
		}

		return new Main\Result();
	}
}
