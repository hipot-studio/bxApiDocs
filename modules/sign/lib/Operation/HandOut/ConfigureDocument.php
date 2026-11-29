<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Factory;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Api\Document\Signing\ConfigureRequest;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Block;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\BlockCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\FieldCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Member;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\MemberCollection;
use Bitrix\Sign\Item\Api\Property\Request\Signing\Configure\Owner;
use Bitrix\Sign\Operation\ChangeDocumentStatus;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\Member\ChannelType;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Configuration of a service document of a hand-out: the blank, its blocks and one member per
 * recipient go to the signing service, and the document becomes ready to be filled.
 *
 * The document has no company, and without a company the service finds no provider for it - which is
 * the whole point: a hand-out reaches employees who have no electronic signature at all. A provider
 * is only asked for on a B2E scenario, so the document carries a B2B one, `SimpleSign:OneParty
 * .ManyMembers` - the single shape that holds many members in one party, the shape of a hand-out. The
 * portal configuration cannot serve this: it loads the provider, its required fields, the tariff
 * limits and the HCM link of a B2E document, and every one of them asks for what a hand-out lacks.
 *
 * Runs once per document: a second configuration clears the first one on the service side, and the
 * values already filled into it would go with it. The status is the guard - a configured document has
 * left `uploaded` behind.
 */
final class ConfigureDocument implements Contract\Operation
{
	/** The one party of the scenario: every recipient of the document is a member of it. */
	private const PARTY = 1;

	private const DEFAULT_DATE_FORMAT = 'Y-m-d';

	private readonly Service\HandOut\HandOutDocumentService $handOutDocumentService;
	private readonly Service\Sign\BlankService $blankService;
	private readonly Service\Sign\BlockService $blockService;
	private readonly Service\Sign\PlaceholderBlockService $placeholderBlockService;
	private readonly Service\Api\Document\SigningService $apiDocumentSigningService;
	private readonly Service\Api\Document\FieldService $apiDocumentFieldService;
	private readonly Service\Placeholder\FieldAlias\FieldAliasService $fieldAliasService;
	private readonly Service\Providers\ProfileProvider $profileProvider;
	private readonly Service\UserService $userService;
	private readonly MemberRepository $memberRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly Factory\Field $fieldFactory;
	private readonly Factory\Api\Property\Request\Field\Fill\Value $fieldValueFactory;
	private readonly LoggerInterface $logger;

	private bool $documentHasPlaceholders = false;

	public function __construct(
		private readonly Item\Document $document,
	)
	{
		$container = Service\Container::instance();
		$this->handOutDocumentService = $container->getHandOutDocumentService();
		$this->blankService = $container->getSignBlankService();
		$this->blockService = $container->getSignBlockService();
		$this->placeholderBlockService = $container->getPlaceholderBlockService();
		$this->apiDocumentSigningService = $container->getApiDocumentSigningService();
		$this->apiDocumentFieldService = $container->getApiDocumentFieldService();
		$this->fieldAliasService = $container->getFieldAliasService();
		$this->profileProvider = $container->getServiceProfileProvider();
		$this->userService = $container->getUserService();
		$this->memberRepository = $container->getMemberRepository();
		$this->documentRepository = $container->getDocumentRepository();
		$this->fieldFactory = new Factory\Field();
		$this->fieldValueFactory = new Factory\Api\Property\Request\Field\Fill\Value();
		$this->logger = $container->getLogger('Operation');
	}

	public function launch(): Main\Result
	{
		$checkResult = $this->checkDocument();
		if (!$checkResult->isSuccess())
		{
			return $checkResult;
		}

		$members = $this->memberRepository->listByDocumentId((int)$this->document->id);
		if ($members->isEmpty())
		{
			return (new Main\Result())->addError(new Main\Error('Document has no members'));
		}

		$blank = $this->blankService->getById((int)$this->document->blankId);
		$this->documentHasPlaceholders = $blank?->hasPlaceholders ?? false;

		// the gender of every recipient goes into the configuration, and a document of a hand-out holds
		// a member per recipient of the operation: read per member it would be a query per employee
		$genders = $this->userService->listGendersByIds(array_map(
			static fn(Item\Member $member): int => (int)$member->entityId,
			$members->toArray(),
		));

		$requestMembers = new MemberCollection();
		foreach ($members as $member)
		{
			if ($member->party !== self::PARTY)
			{
				return (new Main\Result())->addError(new Main\Error(
					"Member has party `{$member->party}` while the scenario holds every member in party "
					. self::PARTY,
				));
			}

			$requestMembers->addItem($this->makeRequestMember($member, $genders));
		}

		$recipientIds = array_map(static fn(Item\Member $member): int => (int)$member->entityId, $members->toArray());
		$filling = $this->handOutDocumentService->findTemplateFilling(
			$this->document,
			$recipientIds,
			firstRepresentativeOnly: true,
		);

		// A template of the company side keeps no blocks of its own: the sending makes them out of the
		// placeholders of the blank on the first configuration of a document of it (ConfigureFillAndStart),
		// and a hand-out document shares that blank. Without them the copy has no field to fill at all.
		// The blocks stay on the blank for every later document of the template, so they are made in the
		// HCM link the sending has - a copy of the template carries it - or the 1C placeholders get none.
		$placeholderBlocksResult = $this->placeholderBlockService->createBlocksForDocument(
			$this->makePlaceholderDocument($filling),
		);
		if (!$placeholderBlocksResult->isSuccess())
		{
			return $placeholderBlocksResult;
		}

		$blocksResult = $this->blockService->loadBlocksAndDataByDocument($this->document, skipSecurity: true);
		if (!$blocksResult->isSuccess())
		{
			return $blocksResult;
		}

		$blocks = $blocksResult->getBlocks();
		if ($blocks === null)
		{
			return (new Main\Result())->addError(new Main\Error('Blocks doesnt loaded'));
		}

		$requestBlocks = new BlockCollection();
		$requestFields = new FieldCollection();
		$registeredFields = new Item\FieldCollection();
		$companySideFields = new Item\FieldCollection();

		$fieldDocument = $filling?->document ?? $this->document;
		$companySideDocument = $filling === null ? null : $this->makeCompanySideDocument($filling, $recipientIds);
		$companySide = $filling === null || !$filling->hasCompanySide
			? null
			: $this->handOutDocumentService->makeCompanySideMember($members->getFirst(), $filling)
		;

		foreach ($blocks as $block)
		{
			$isCompanySideBlock = $companySide !== null
				&& $this->handOutDocumentService->isCompanySideBlock($block)
			;
			$memberWithBlockRole = $isCompanySideBlock ? $companySide : $members->findFirstByRole($block->role);
			if ($memberWithBlockRole === null && $block->party !== 0)
			{
				// A block of a role nobody plays on a hand-out document - the signature of the company
				// representative, say. It stays out of the configuration, and its placeholder is left for
				// the filler of unresolved placeholders to put a dash into.
				continue;
			}

			$requestBlock = new Block(
				party: $memberWithBlockRole?->party ?? 0,
				type: $block->type,
				blockPosition: Block\BlockPosition::createFromBlockItemPosition($block->position),
			);
			$requestBlock->style = $block->style === null
				? null
				: Block\BlockStyle::createFromBlockItemStyle($block->style)
			;

			$fields = $this->createFields(
				$block,
				$memberWithBlockRole,
				$isCompanySideBlock ? $companySideDocument : $fieldDocument,
			);
			$fieldsOfBlockOwner = $isCompanySideBlock ? $companySideFields : $registeredFields;
			foreach ($fields as $field)
			{
				$requestBlock->addFieldNames($field->name);
				if (!$requestFields->existWithName($field->name))
				{
					$requestFields->addItem(
						Item\Api\Property\Request\Signing\Configure\Field::createFromFieldItem($field),
					);
					$fieldsOfBlockOwner->add($field);
				}
			}

			if (!$fields->isEmpty())
			{
				$requestBlocks->addItem($requestBlock);
			}
		}

		$this->appendFullNamePartFields($fieldDocument, $members, $registeredFields, $requestFields);
		if ($companySide !== null)
		{
			$this->appendFullNamePartFields(
				$companySideDocument,
				new Item\MemberCollection($companySide),
				$companySideFields,
				$requestFields,
			);
		}

		$culture = Main\Application::getInstance()->getContext()->getCulture();
		$this->document->configuredDateFormat = $culture?->getDateFormat() ?? self::DEFAULT_DATE_FORMAT;

		$response = $this->apiDocumentSigningService->configure(
			new ConfigureRequest(
				documentUid: (string)$this->document->uid,
				title: (string)$this->document->title,
				owner: new Owner((string)$this->document->initiator),
				parties: self::PARTY,
				scenario: DocumentScenario::SIMPLE_SIGN_ONE_PARTY_MANY_MEMBERS,
				fields: $requestFields,
				blocks: $requestBlocks,
				members: $requestMembers,
				langId: (string)$this->document->langId,
				nameFormat: $this->profileProvider->getNameFormat(),
				dateFormat: $this->document->configuredDateFormat,
				dateTimeFormat: $culture?->getDateTimeFormat(),
				weekStart: $culture?->getWeekStart(),
				signUntilTimestamp: $this->document->dateSignUntil?->getTimestamp(),
			),
		);

		if (!$response->isSuccess())
		{
			return (new Main\Result())->addErrors($response->getErrors());
		}

		$fillResult = $this->fillCommonFields($registeredFields);
		if (!$fillResult->isSuccess())
		{
			return $fillResult;
		}

		$changeStatusResult = (new ChangeDocumentStatus($this->document, DocumentStatus::READY))->launch();
		if (!$changeStatusResult->isSuccess())
		{
			return $changeStatusResult;
		}

		// also saving $this->document->configuredDateFormat
		return $this->documentRepository->update($this->document);
	}

	private function checkDocument(): Main\Result
	{
		$result = new Main\Result();

		if (!$this->handOutDocumentService->isHandOutDocument($this->document))
		{
			return $result->addError(new Main\Error('Document is not a hand-out one'));
		}

		if ($this->document->id === null || $this->document->uid === null || $this->document->blankId === null)
		{
			return $result->addError(new Main\Error('Document is not registered'));
		}

		// The scenario and its single party are what the service checks the members against, and a
		// hand-out document is registered carrying both. Configuring one that carries anything else
		// would leave the portal and the service out of step over the same document.
		if (
			$this->document->scenario !== DocumentScenario::SIMPLE_SIGN_ONE_PARTY_MANY_MEMBERS
			|| $this->document->parties !== self::PARTY
		)
		{
			return $result->addError(new Main\Error('Document does not carry the shape of a hand-out'));
		}

		if ($this->document->status !== DocumentStatus::UPLOADED)
		{
			return $result->addError(new Main\Error(
				message: 'Document has improper status',
				code: 'SIGN_DOCUMENT_INCORRECT_STATUS',
				customData: [
					'has' => $this->document->status,
					'expected' => [DocumentStatus::UPLOADED],
				],
			));
		}

		// The service refuses a configuration whose owner has no name, and the owner of a hand-out is
		// the person who started it - written on the document when it was registered.
		if ((string)$this->document->initiator === '')
		{
			return $result->addError(new Main\Error('Document has no initiator'));
		}

		return $result;
	}

	/**
	 * Nobody is invited to a hand-out document and nobody signs it, so the member carries no channel to
	 * reach them by. The gender does travel: the service declines the full name by it, and unknown
	 * gender is sent as null so that the service keeps deducing it from the patronymic.
	 *
	 * @param array<int, Type\User\Gender> $genders by user identifier
	 */
	private function makeRequestMember(Item\Member $member, array $genders): Member
	{
		$userId = (int)$member->entityId;
		$gender = $genders[$userId] ?? Type\User\Gender::DEFAULT;

		return new Member(
			party: self::PARTY,
			channel: new Member\Channel(type: ChannelType::IDLE, value: null),
			uid: (string)$member->uid,
			userId: $userId,
			name: $member->name,
			role: $member->role,
			gender: $gender === Type\User\Gender::DEFAULT ? null : $gender->value,
		);
	}

	/**
	 * The legal name parts of a role that owns a field of the whole name.
	 *
	 * The value of such a field is assembled from the parts, and the service is asked for them by
	 * name: a document configured without them answers the filling of one with `UNKNOWN_FIELD_NAME`,
	 * the step of the position never finishes, and the position waits out the term of the operation.
	 * The sending of a document does the same over its own configuration.
	 */
	private function appendFullNamePartFields(
		Item\Document $document,
		Item\MemberCollection $members,
		Item\FieldCollection $registeredFields,
		FieldCollection $requestFields,
	): void
	{
		$partFields = $this->fieldFactory->createFullNamePartFields(
			$document,
			$members,
			$registeredFields,
		);

		foreach ($partFields as $partField)
		{
			$memberForField = $members->findFirstByParty($partField->party);
			if ($memberForField !== null)
			{
				$partField->alias = $this->generateFieldAlias($partField->name, $memberForField, $document);
			}

			if ($requestFields->existWithName($partField->name))
			{
				continue;
			}

			$requestFields->addItem(
				Item\Api\Property\Request\Signing\Configure\Field::createFromFieldItem($partField),
			);
			$registeredFields->add($partField);
		}
	}

	private function createFields(
		Item\Block $block,
		?Item\Member $member,
		Item\Document $document,
	): Item\FieldCollection
	{
		$fields = $this->fieldFactory->createByBlocks(
			new Item\BlockCollection($block),
			$member,
			$document,
		);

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

				$field->alias = is_string($placeholderAlias) && $placeholderAlias !== ''
					? $placeholderAlias
					: $this->generateFieldAlias($field->name, $member, $document)
				;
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

		$valueString = $block->data['text'] ?? null;
		$value = is_string($valueString)
		&& in_array($block->code, [BlockCode::NUMBER, BlockCode::DATE, BlockCode::TEXT], true)
			? new Item\Field\Value(0, text: $valueString)
			: null
		;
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
					'documentId' => $this->document->id,
					'documentUid' => $this->document->uid,
				],
			);

			return null;
		}
	}

	private function makePlaceholderDocument(?Item\HandOut\TemplateFilling $filling): Item\Document
	{
		if ($filling?->templateHcmLinkCompanyId === null)
		{
			return $this->document;
		}

		$placeholderDocument = clone $this->document;
		$placeholderDocument->hcmLinkCompanyId = $filling->templateHcmLinkCompanyId;

		return $placeholderDocument;
	}

	/**
	 * The document the company side blocks are configured against. The fields are named alike for
	 * every recipient, so the first recipient somebody represents stands for all of them here - the
	 * fields of a representative are only made for a document that has one - and the values are filled
	 * per recipient.
	 *
	 * @param list<int> $recipientIds
	 */
	private function makeCompanySideDocument(Item\HandOut\TemplateFilling $filling, array $recipientIds): Item\Document
	{
		$represented = array_key_first($filling->representativeIds) ?? $recipientIds[0] ?? 0;

		return $this->handOutDocumentService->makeRecipientDocument($filling, (int)$represented);
	}

	/**
	 * Values that belong to the blank and not to a recipient - the date, the number and the text of a
	 * common block - are filled once, addressed to no member.
	 */
	private function fillCommonFields(Item\FieldCollection $registeredFields): Main\Result
	{
		$memberFields = new Item\Api\Property\Request\Field\Fill\MemberFieldsCollection();
		$commonFields = $registeredFields->filter(static fn(Item\Field $field) => $field->party === 0);
		foreach ($commonFields as $commonField)
		{
			$value = $commonField->values?->getFirst();
			if ($value === null)
			{
				continue;
			}

			$fieldValue = $this->fieldValueFactory->createByValueItem($value);
			if ($fieldValue === null)
			{
				continue;
			}

			$memberFields->addItem(
				new Item\Api\Property\Request\Field\Fill\MemberFields(
					memberId: '',
					fields: new Item\Api\Property\Request\Field\Fill\FieldCollection(
						new Item\Api\Property\Request\Field\Fill\Field(
							$commonField->name,
							new Item\Api\Property\Request\Field\Fill\FieldValuesCollection($fieldValue),
						),
					),
				),
			);
		}

		if ($memberFields->toArray() === [])
		{
			return new Main\Result();
		}

		$response = $this->apiDocumentFieldService->fill(
			new Item\Api\Document\Field\FillRequest((string)$this->document->uid, $memberFields),
		);

		return (new Main\Result())->addErrors($response->getErrors());
	}
}
