<?php

namespace Bitrix\Sign\Operation\SigningService;

use Bitrix\HumanResources\Result\Service\HcmLink\GetFieldValueResult;
use Bitrix\Main;
use Bitrix\Sign\Config\Storage;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Factory;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Item;
use Bitrix\Sign\Operation\GetRequiredFieldsWithCache;
use Bitrix\Sign\Operation\Result\FillFieldsResult;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\FieldValueRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\Operation\SigningService\HcmLinkFieldLoadResult;
use Bitrix\Sign\Result\Service\Integration\HumanResources\HcmLinkFieldRequestResult;
use Bitrix\Sign\Result\Service\Integration\HumanResources\HcmLinkJobsCheckResult;
use Bitrix\Sign\Service\Api\Document\FieldService;
use Bitrix\Sign\Service\Cache\Memory\Sign\UserCache;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\HandOut\HandOutDocumentService;
use Bitrix\Sign\Service\Integration\HumanResources\HcmLinkFieldService;
use Bitrix\Sign\Service\Integration\HumanResources\HcmLinkService;
use Bitrix\Sign\Service\Providers\ProfileProvider;
use Bitrix\Sign\Service\Result\Sign\Block\B2eRequiredFieldsResult;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\Sign\Wizard\DocumentMutationContext;
use Bitrix\Sign\Type;
use Bitrix\Main\Localization\Loc;

final class FillFields implements Contract\Operation
{
	private Factory\Field $fieldFactory;
	private Factory\Api\Property\Request\Field\Fill\Value $fieldFillRequestValueFactory;
	private Factory\FieldValue $fieldValueFactory;
	private MemberRepository $memberRepository;
	private BlockRepository $blockRepository;
	private FieldService $apiDocumentFieldService;
	private ProfileProvider $profileProvider;
	private readonly HcmLinkFieldService $hcmLinkFieldService;
	private UserCache $userCache;
	private readonly int $limit;
	private readonly FieldValueRepository $fieldValueRepository;
	private ?Item\Field\FieldValueCollection $fieldValues = null;
	private Item\Field\HcmLink\HcmLinkFieldDelayedValueReferenceMap $hcmLinkValueReferenceMap;
	private Item\B2e\RequiredFieldsCollection $requiredFieldsCollection;
	private readonly \Bitrix\Sign\Blanks\Block\Factory $blockFactory;
	private readonly MemberService $memberService;
	private readonly HcmLinkService $hcmLinkService;
	private ?DocumentMutationContext $currentMutationContext;
	private readonly ?\Closure $profileFieldUpdater;
	private readonly HandOutDocumentService $handOutDocumentService;

	public function __construct(
		private readonly Item\Document $document,
		private readonly ?DocumentMutationContext $mutationContext = null,
		private readonly ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
		?callable $profileFieldUpdater = null,
	)
	{
		$this->fieldFactory = new Factory\Field();
		$this->fieldFillRequestValueFactory = new Factory\Api\Property\Request\Field\Fill\Value();
		$this->memberRepository = Container::instance()->getMemberRepository();
		$this->blockRepository = Container::instance()->getBlockRepository();
		$this->apiDocumentFieldService = Container::instance()->getApiDocumentFieldService();
		$this->profileProvider = Container::instance()->getServiceProfileProvider();
		$this->userCache = new UserCache();
		$this->memberRepository->setUserCache($this->userCache);
		$this->profileProvider->setCache($this->userCache);
		$this->limit = Storage::instance()->getFieldsFillMembersLimit();
		$this->fieldValueFactory = new Factory\FieldValue($this->profileProvider);
		$this->fieldValueRepository = Container::instance()->getFieldValueRepository();
		$this->hcmLinkFieldService = Container::instance()->getHcmLinkFieldService();
		$this->blockFactory = new \Bitrix\Sign\Blanks\Block\Factory();
		$this->memberService = Container::instance()->getMemberService();
		$this->hcmLinkService = Container::instance()->getHcmLinkService();
		$this->currentMutationContext = $this->mutationContext;
		$this->profileFieldUpdater = $profileFieldUpdater === null
			? null
			: \Closure::fromCallable($profileFieldUpdater);
		$this->handOutDocumentService = Container::instance()->getHandOutDocumentService();
	}

	public function launch(): FillFieldsResult|Main\Result
	{
		if ($this->document->blankId === null)
		{
			return (new Main\Result())->addError(new Main\Error("Document has no linked blank"));
		}

		if (!$this->getLock())
		{
			return new FillFieldsResult(false);
		}

		$result = $this->processMembers();

		$this->releaseLock();

		return $result;
	}

	private function processMembers(): FillFieldsResult|Main\Result
	{
		$members = $this->memberRepository->listNotConfiguredByDocumentId($this->document->id, $this->limit);
		if ($members->isEmpty())
		{
			return new FillFieldsResult(true);
		}
		$this->loadSignFields($members);
		// The values are built for the members of this portion alone, and the filling walks the document
		// portion by portion with a factory of its own on every one of them.
		$this->fieldValueFactory->setHcmLinkExclusionMembers($members);

		$blocks = $this->blockRepository->getCollectionByBlankId($this->document->blankId);
		if (
			Type\DocumentScenario::isB2EScenario($this->document->scenario)
			&& $this->document->scheme === Type\Document\SchemeType::ORDER
		)
		{
			$blocks = $blocks->filterExcludeRole(Type\Member\Role::SIGNER);
		}

		$blocks = $blocks->filterExcludeParty(0);

		$membersFields = new Item\Api\Property\Request\Field\Fill\MemberFieldsCollection();
		$this->hcmLinkValueReferenceMap = new Item\Field\HcmLink\HcmLinkFieldDelayedValueReferenceMap();
		$this->hcmLinkValueReferenceMap->addByDocument($this->document);

		$templateFilling = $this->findHandOutTemplateFilling($members);
		if ($this->handOutDocumentService->isHandOutDocument($this->document))
		{
			$this->fieldValueFactory->setHandOutDocumentFields($templateFilling?->documentFields ?? []);
		}
		$companySideBlocks = $templateFilling === null || !$templateFilling->hasCompanySide
			? new Item\BlockCollection()
			: $blocks->filter(fn(Item\Block $block): bool => $this->handOutDocumentService->isCompanySideBlock($block))
		;
		$companySideFields = [];
		$companySideValues = [];

		foreach ($members as $member)
		{
			$document = $templateFilling === null
				? $this->document
				: $this->handOutDocumentService->makeRecipientDocument($templateFilling, (int)$member->entityId)
			;
			$roleBlocks = $blocks->filterByRole($member->role);

			$requestFields = new Item\Api\Property\Request\Field\Fill\FieldCollection();
			$hasFullNameField = false;
			foreach ($roleBlocks as $block)
			{
				$fields = $this->fieldFactory->createByBlocks(new Item\BlockCollection($block), $member, $document);
				foreach ($fields as $field)
				{
					if ($field->type === Type\FieldType::FULL_NAME)
					{
						$hasFullNameField = true;
					}
					$this->addFieldValueToRequest($block, $field, $member, $requestFields, $document);
				}
			}
			$this->appendB2eRequiredFields($member, $requestFields);
			if ($hasFullNameField)
			{
				$this->appendFullNamePartFields($member, $requestFields, $document);
			}
			if ($templateFilling?->hasCompanySide)
			{
				$this->appendHandOutCompanySideFields(
					$this->handOutDocumentService->makeCompanySideMember($member, $templateFilling),
					$document,
					$companySideBlocks,
					$requestFields,
					$companySideFields,
					$companySideValues,
				);
			}

			if (!$requestFields->isEmpty())
			{
				$memberFields = new Item\Api\Property\Request\Field\Fill\MemberFields($member->uid, $requestFields);
				$this->checkAndSetTrusted($memberFields);
				$membersFields->addItem($memberFields);
			}
		}

		if (empty($membersFields->toArray()))
		{
			$result = $this->advanceMutationStage(
				DocumentMutationContext::PHASE_LOCAL_FIELDS_COMMITTED,
				fn(): Main\Result => $this->memberRepository->markAsConfigured($members),
			);
			if (!$result->isSuccess())
			{
				return $result;
			}

			return $this->makeResult($members->count());
		}

		$result = $this->bunchLoadHcmFieldValues($members, $membersFields, $blocks);
		if (!$result instanceof HcmLinkFieldLoadResult)
		{
			return $result;
		}

		if ($result->shouldWait)
		{
			return new FillFieldsResult(false);
		}

		$check = $this->checkMutationLease();
		if (!$check->isSuccess())
		{
			return $check;
		}
		try
		{
			$response = $this->apiDocumentFieldService->fill(
				new Item\Api\Document\Field\FillRequest(
					$this->document->uid,
					$membersFields,
				),
			);
		}
		catch (\Throwable $exception)
		{
			if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
			{
				$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
			}

			throw $exception;
		}

		if (!$response->isSuccess())
		{
			return (new Main\Result())->addErrors($response->getErrors());
		}
		$result = $this->advanceMutationStage(DocumentMutationContext::PHASE_EXTERNAL_FILLED);
		if (!$result->isSuccess())
		{
			return $this->keepUnknownMutation($result);
		}

		$result = $this->advanceMutationStage(
			DocumentMutationContext::PHASE_LOCAL_FIELDS_COMMITTED,
			fn(): Main\Result => $this->memberRepository->markAsConfigured($members),
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $this->makeResult($members->count());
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

	private function advanceMutationStage(string $phase, ?callable $callback = null): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			$result = $callback === null ? new Main\Result() : $callback();

			return $result instanceof Main\Result ? $result : new Main\Result();
		}

		$result = $this->acceptedDocumentGuard->transitionDocumentMutationStage(
			$this->currentMutationContext,
			DocumentMutationContext::KIND_FILL,
			$phase,
			$callback,
		);
		if ($result->isSuccess() && ($result->getData()['context'] ?? null) instanceof DocumentMutationContext)
		{
			$this->currentMutationContext = $result->getData()['context'];
		}

		return $result;
	}

	private function addFieldValueToRequest(
		Item\Block $block,
		Item\Field $field,
		Item\Member $member,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
		?Item\Document $document = null,
		?array &$valueCache = null,
	): void
	{
		if ($field->subfields !== null)
		{
			foreach ($field->subfields as $subfield)
			{
				$this->addFieldValueToRequest($block, $subfield, $member, $requestFields, $document, $valueCache);
			}

			return;
		}

		if ($valueCache === null)
		{
			$value = $this->loadFieldValue($block, $field, $member, $document);
		}
		else
		{
			// a value of the company side differs between recipients only by their representative
			$cacheKey = $field->name . '|' . (int)$document?->representativeId;
			if (!array_key_exists($cacheKey, $valueCache))
			{
				$valueCache[$cacheKey] = $this->loadFieldValue($block, $field, $member, $document);
			}
			$value = $valueCache[$cacheKey];
		}
		if ($value === null)
		{
			return;
		}
		$fieldValue = $this->fieldFillRequestValueFactory->createByValueItem($value);
		if ($fieldValue === null)
		{
			return;
		}

		if ($fieldValue instanceof Item\Field\HcmLink\HcmLinkDelayedValue)
		{
			if ($member->role === Type\Member\Role::SIGNER)
			{
				$fieldValue->signerMemberId = $member->id;
			}

			$this->hcmLinkValueReferenceMap->add($fieldValue);
		}

		$requestFields->addItem(
			new Item\Api\Property\Request\Field\Fill\Field(
				$field->name,
				new Item\Api\Property\Request\Field\Fill\FieldValuesCollection(
					$fieldValue,
				),
				trusted: $value->trusted ?? false,
			),
		);
	}

	private function loadFieldValue(
		Item\Block $block,
		Item\Field $field,
		Item\Member $member,
		?Item\Document $document = null,
	): ?Item\Field\Value
	{
		return $this->getFieldValueFromLocalFields($member, $field)
			?? $this->fieldValueFactory->createByBlock($block, $field, $member, $document ?? $this->document)
		;
	}

	/**
	 * What the template of a hand-out document knows about the company side; null for any document but
	 * a hand-out one.
	 */
	private function findHandOutTemplateFilling(Item\MemberCollection $members): ?Item\HandOut\TemplateFilling
	{
		if (!$this->handOutDocumentService->isHandOutDocument($this->document))
		{
			return null;
		}

		return $this->handOutDocumentService->findTemplateFilling(
			$this->document,
			array_map(static fn(Item\Member $member): int => (int)$member->entityId, $members->toArray()),
		);
	}

	/**
	 * The company side blocks of the copy of a hand-out recipient, filled with what the template knows
	 * - its company, the representative of the recipient, the number and the date of the document -
	 * under the member of the recipient (see Service\HandOut\HandOutDocumentService).
	 *
	 * The fields of these blocks are alike for every recipient of the portion - the company is one, and
	 * the fields of a representative depend only on whether the recipient has one - so they are made
	 * once and only the values are read per recipient: a block of requisites reads the requisites of
	 * the company to make its fields.
	 *
	 * The values are kept for the portion the same way: the company is one, so a field of it reads the
	 * same CRM element for every recipient, and a field of a representative is the same for everyone
	 * the representative stands for.
	 *
	 * @param array<string, Item\FieldCollection> $companySideFields fields made so far in this portion
	 * @param array<string, Item\Field\Value|null> $companySideValues values read so far in this portion
	 */
	private function appendHandOutCompanySideFields(
		Item\Member $companySide,
		Item\Document $document,
		Item\BlockCollection $companySideBlocks,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
		array &$companySideFields,
		array &$companySideValues,
	): void
	{
		$hasFullNameField = false;
		$isRepresented = $document->representativeId !== null;
		foreach ($companySideBlocks as $index => $companySideBlock)
		{
			// the value of a requisite renames the block it is read for, and these blocks are read for
			// every recipient of the portion, while the blocks of a recipient come fresh for each one
			$block = clone $companySideBlock;
			$fieldsKey = $index . ':' . (int)$isRepresented;
			$fields = $companySideFields[$fieldsKey] ??= $this->fieldFactory->createByBlocks(
				new Item\BlockCollection($block),
				$companySide,
				$document,
			);
			foreach ($fields as $field)
			{
				// the number and the date of the document are one field however many blocks show them
				if (in_array($field->name, $requestFields->getNames(), true))
				{
					continue;
				}

				$hasFullNameField = $hasFullNameField || $field->type === Type\FieldType::FULL_NAME;
				$this->addFieldValueToRequest($block, $field, $companySide, $requestFields, $document, $companySideValues);
			}
		}

		if ($hasFullNameField)
		{
			$this->appendFullNamePartFields($companySide, $requestFields, $document);
		}
	}

	private function checkAndSetTrusted(Item\Api\Property\Request\Field\Fill\MemberFields $memberFields): void
	{
		foreach ($memberFields->fields->toArray() as $field)
		{
			if (!$field->trusted)
			{
				return;
			}
		}

		$memberFields->trusted = true;
	}

	private function getRequiredFields(): Item\B2e\RequiredFieldsCollection
	{
		if (!isset($this->requiredFieldsCollection))
		{
			$operation = new GetRequiredFieldsWithCache(
				documentId: $this->document->id,
				companyUid: $this->document->companyUid ?? '',
			);
			$result = $operation->launch();

			$this->requiredFieldsCollection = $result instanceof B2eRequiredFieldsResult
				? $result->collection
				: new Item\B2e\RequiredFieldsCollection();
		}

		return $this->requiredFieldsCollection;
	}

	private function getLock(): bool
	{
		return Main\Application::getConnection()
			->lock($this->getLockName())
		;
	}

	private function releaseLock(): bool
	{
		return Main\Application::getConnection()
			->unlock($this->getLockName())
		;
	}

	private function getLockName(): string
	{
		return "member_fields_{$this->document->uid}";
	}

	private function makeResult(int $processedMembersCount): FillFieldsResult
	{
		if ($processedMembersCount < $this->limit)
		{
			return new FillFieldsResult(true);
		}

		$notConfigured = $this->memberRepository->countNotConfiguredByDocumentId($this->document->id);

		return new FillFieldsResult(!$notConfigured);
	}

	private function loadSignFields(Item\MemberCollection $members): void
	{
		if ($this->canDocumentContainLocalFieldValues())
		{
			$this->fieldValues = $this->fieldValueRepository->listByMemberIds($members->getIds());
		}
	}

	private function canDocumentContainLocalFieldValues(): bool
	{
		return Type\DocumentScenario::isB2EScenario($this->document->scenario)
			&& $this->document->initiatedByType === Type\Document\InitiatedByType::EMPLOYEE;
	}

	private function getFieldValueFromLocalFields(
		Item\Member $member,
		Item\Field $field,
	): ?Item\Field\Value
	{
		if ($this->fieldValues === null)
		{
			return null;
		}

		foreach ($this->fieldValues as $fieldValue)
		{
			if (
				$fieldValue instanceof Item\Field\FieldValue
				&& $fieldValue->memberId === $member->id
				&& $fieldValue->fieldName === $field->name
			)
			{
				return new Item\Field\Value(0, text: $fieldValue->value);
			}
		}

		return null;
	}

	private function bunchLoadHcmFieldValues(
		Item\MemberCollection $members,
		Item\Api\Property\Request\Field\Fill\MemberFieldsCollection $membersFields,
		Item\BlockCollection $blocks,
	): Main\Result|HcmLinkFieldLoadResult
	{
		if (!$this->document->hcmLinkCompanyId)
		{
			return new HcmLinkFieldLoadResult(false);
		}

		$fieldIds = $this->hcmLinkValueReferenceMap->getFieldIds();
		$employeeIds = $this->hcmLinkValueReferenceMap->getEmployeeIds();
		if (empty($fieldIds) || empty($employeeIds))
		{
			return new HcmLinkFieldLoadResult(false);
		}

		$signerMemberIdByEmployeeIdMap = $this->hcmLinkValueReferenceMap->getSignerIdByEmployeeIdMap();
		$result = $this->requestFieldsIfNeed($members, $employeeIds, $fieldIds, $signerMemberIdByEmployeeIdMap);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($result instanceof HcmLinkFieldLoadResult && $result->shouldWait)
		{
			return new HcmLinkFieldLoadResult(true);
		}

		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$result = $this->hcmLinkService->isAllJobsDone($this->getMemberJobIds($members));
		if (!$result instanceof HcmLinkJobsCheckResult)
		{
			return (new Main\Result())
				->addError(new Main\Error(Loc::getMessage('SIGN_OPERATION_SIGNING_SERVICE_FILL_FIELDS_HCM_JOB_ERROR')))
			;
		}

		if (!$result->isDone)
		{
			return new HcmLinkFieldLoadResult(true);
		}

		$result = $this->fillDelayedValuesByReference();
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result = $this->updateLegalInfo($membersFields, $members, $blocks);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return new HcmLinkFieldLoadResult(false);
	}

	private function requestFieldsIfNeed(
		Item\MemberCollection $members,
		array $employeeIds,
		array $fieldIds,
		array $signerMemberIdByEmployeeIdMap,
	): Main\Result|HcmLinkFieldLoadResult
	{
		$notRequested = $members->filter(
			fn(Item\Member $member) => !$member->hcmLinkJobId && in_array($member->employeeId, $employeeIds, true),
		);

		if ($notRequested->isEmpty())
		{
			return new Main\Result();
		}

		if ($this->isRestrictedToCreateRestOfflineEvents())
		{
			return new HcmLinkFieldLoadResult(true);
		}

		$notRequestedEmployeeIds = [];
		foreach ($notRequested as $member)
		{
			$notRequestedEmployeeIds[] = $member->employeeId;
		}
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		try
		{
			$result = $this->hcmLinkFieldService
				->requestFieldValues(
					$this->document->hcmLinkCompanyId,
					$notRequestedEmployeeIds,
					$fieldIds,
					$signerMemberIdByEmployeeIdMap,
				)
			;
		}
		catch (\Throwable $exception)
		{
			if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
			{
				$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
			}

			throw $exception;
		}

		if (!$result instanceof HcmLinkFieldRequestResult)
		{
			return $result;
		}

		$jobId = $result->jobId;
		if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$detailsResult = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
				$this->currentMutationContext,
				['hcmJobId' => $jobId],
			);
			if (!$detailsResult->isSuccess())
			{
				return $this->keepUnknownMutation($detailsResult);
			}
			$this->currentMutationContext = $detailsResult->getData()['context'];
		}

		$write = function() use ($notRequested, $jobId): Main\Result {
			foreach ($notRequested as $member)
			{
				$member->hcmLinkJobId = $jobId;
				$updateResult = $this->memberRepository->update($member);
				if (!$updateResult->isSuccess())
				{
					return $updateResult;
				}
			}

			return new Main\Result();
		};

		$writeResult = $this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null
			? $this->acceptedDocumentGuard->withDocumentMutationContextLocks($this->currentMutationContext, $write)
			: $write();

		return $writeResult->isSuccess() ? $writeResult : $this->keepUnknownMutation($writeResult);
	}

	private function keepUnknownMutation(Main\Result $result): Main\Result
	{
		if ($this->currentMutationContext !== null && $this->acceptedDocumentGuard !== null)
		{
			$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
			$result->setData(array_replace($result->getData(), ['mutationOutcomeUnknown' => true]));
		}

		return $result;
	}

	private function getMemberJobIds(Item\MemberCollection $members): array
	{
		$ids = [];
		foreach ($members as $member)
		{
			if ($member->hcmLinkJobId)
			{
				$ids[$member->hcmLinkJobId] = $member->hcmLinkJobId;
			}
		}

		return array_values($ids);
	}

	private function fillDelayedValuesByReference(): Main\Result
	{
		// handling document fields
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$fieldValueResult = $this->hcmLinkFieldService->getFieldValue(
			$this->hcmLinkValueReferenceMap->getSignerIds(),
			$this->hcmLinkValueReferenceMap->getDocumentFieldIds(),
		);
		if (!$fieldValueResult instanceof GetFieldValueResult)
		{
			return $fieldValueResult;
		}

		foreach ($fieldValueResult->collection as $valueItem)
		{
			$employeeId = $this->hcmLinkValueReferenceMap->getEmployeeIdBySignerId($valueItem->entityId);
			foreach ($this->hcmLinkValueReferenceMap->get($employeeId, $valueItem->fieldId) as $requestValue)
			{
				$requestValue->value = $valueItem->value;
			}
		}

		// handling employee fields
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}
		$fieldValueResult = $this->hcmLinkFieldService->getFieldValue(
			$this->hcmLinkValueReferenceMap->getEmployeeIds(),
			$this->hcmLinkValueReferenceMap->getEmployeeFieldIds(),
		);
		if (!$fieldValueResult instanceof GetFieldValueResult)
		{
			return $fieldValueResult;
		}

		foreach ($fieldValueResult->collection as $valueItem)
		{
			foreach ($this->hcmLinkValueReferenceMap->get($valueItem->entityId, $valueItem->fieldId) as $requestValue)
			{
				$requestValue->value = $valueItem->value;
			}
		}

		return new Main\Result();
	}

	private function appendB2eRequiredFields(
		Item\Member $member,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
	): void
	{
		if (!Type\DocumentScenario::isB2EScenario($this->document->scenario))
		{
			return;
		}

		foreach ($this->getRequiredFields() as $requiredField)
		{
			if ($requiredField->role !== $member->role)
			{
				continue;
			}

			$block = $this->blockFactory->makeStubBlockByRequiredField($this->document, $requiredField, $member->party);
			if (!$block)
			{
				continue;
			}

			$fields = $this->fieldFactory->createByBlocks(new Item\BlockCollection($block), $member, $this->document);
			foreach ($fields as $field)
			{
				if (!in_array($field->name, $requestFields->getNames(), true))
				{
					$this->addFieldValueToRequest($block, $field, $member, $requestFields);
				}
			}
		}
	}

	/**
	 * When a member owns a full name field, fill the legal name parts of that member so the
	 * service receives the parts the full name is assembled from. Uses the legal reference stub
	 * path explicitly (bypassing HCM, Q-1); already present fields are not filled twice.
	 */
	private function appendFullNamePartFields(
		Item\Member $member,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
		?Item\Document $document = null,
	): void
	{
		if ($member->party === null || $member->role === null)
		{
			return;
		}

		$document ??= $this->document;
		foreach (Factory\Field::FULL_NAME_PART_TYPES as $partType)
		{
			$block = $this->blockFactory->makeStubLegalReferenceBlock(
				$document,
				$partType,
				$member->role,
				$member->party,
			);
			if (!$block)
			{
				continue;
			}

			$fields = $this->fieldFactory->createByBlocks(new Item\BlockCollection($block), $member, $document);
			foreach ($fields as $field)
			{
				if (!in_array($field->name, $requestFields->getNames(), true))
				{
					$this->addFieldValueToRequest($block, $field, $member, $requestFields, $document);
				}
			}
		}
	}

	private function updateLegalInfo(
		Item\Api\Property\Request\Field\Fill\MemberFieldsCollection $membersFields,
		Item\MemberCollection $members,
		Item\BlockCollection $blocks,
	): Main\Result
	{
		$membersByUidMap = $this->getMemberByUidMap($members);

		foreach ($membersFields->items as $memberFields)
		{
			$member = $membersByUidMap[$memberFields->memberId];
			if (!$member instanceof Item\Member)
			{
				continue;
			}

			foreach ($memberFields->fields->toArray() as $field)
			{
				if ($field->trusted && $this->isHcmLinkField($field->name))
				{
					$result = $this->updateLegalInfoByField($field, $member);
					if (!$result->isSuccess())
					{
						return $result;
					}
				}
			}

			$this->updateMemberRequestProfileFields($member, $blocks, $memberFields->fields);
			$this->checkAndSetTrusted($memberFields);
		}

		return new Main\Result();
	}

	private function isHcmLinkField(string $fieldCode): bool
	{
		return str_starts_with($fieldCode, $this->hcmLinkFieldService::FIELD_PREFIX);
	}

	private function updateLegalInfoByField(
		Item\Api\Property\Request\Field\Fill\Field $requestField,
		Item\Member $member,
	): Main\Result
	{
		$item = $requestField->value->getFirst();
		if (!$item instanceof Item\Field\HcmLink\HcmLinkDelayedValue || $item->value === '')
		{
			return new Main\Result();
		}

		['fieldCode' => $fieldCode] = NameHelper::parse($requestField->name);
		$fieldName = $this->hcmLinkFieldService->getLegalInfoFieldNameByFieldName($fieldCode);
		if ($fieldName === null)
		{
			return new Main\Result();
		}

		$userId = $this->memberService->getUserIdForMember($member, $this->document);
		if ($userId === null)
		{
			return new Main\Result();
		}
		$lease = $this->checkMutationLease();
		if (!$lease->isSuccess())
		{
			return $lease;
		}

		return $this->updateProfileFieldWithFence($userId, $fieldName, $item->value);
	}

	private function updateProfileFieldWithFence(int $userId, string $fieldName, string $value): Main\Result
	{
		if ($this->currentMutationContext === null || $this->acceptedDocumentGuard === null)
		{
			return $this->profileFieldUpdater === null
				? $this->profileProvider->updateFieldData($userId, $fieldName, $value)
				: ($this->profileFieldUpdater)($userId, $fieldName, $value);
		}

		$profileEffectKey = hash('sha256', implode('|', [$userId, $fieldName]));
		if (
			($this->currentMutationContext->details['profileEffectKey'] ?? null) === $profileEffectKey
			&& ($this->currentMutationContext->details['profileEffectState'] ?? null) === 'done'
		)
		{
			return new Main\Result();
		}
		$profileLockId = $this->acceptedDocumentGuard->getProfileMutationLockId($userId);
		$checkpoint = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
			$this->currentMutationContext,
			[
				'profileEffectKey' => $profileEffectKey,
				'profileEffectState' => 'reserved',
				'profileLockId' => $profileLockId,
			],
		);
		if (!$checkpoint->isSuccess())
		{
			return $checkpoint;
		}
		$this->currentMutationContext = $checkpoint->getData()['context'];

		$lockAcquired = false;
		$result = $this->acceptedDocumentGuard->withProfileMutationLock(
			$profileLockId,
			function() use ($userId, $fieldName, $value, &$lockAcquired): Main\Result {
				$lockAcquired = true;
				$lease = $this->checkMutationLease();
				if (!$lease->isSuccess())
				{
					return $lease;
				}
				$checkpoint = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
					$this->currentMutationContext,
					['profileEffectState' => 'external_pending'],
				);
				if (!$checkpoint->isSuccess())
				{
					return $checkpoint;
				}
				$this->currentMutationContext = $checkpoint->getData()['context'];

				try
				{
					$result = $this->profileFieldUpdater === null
						? $this->profileProvider->updateFieldData($userId, $fieldName, $value)
						: ($this->profileFieldUpdater)($userId, $fieldName, $value);
				}
				catch (\Throwable $exception)
				{
					$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);

					throw $exception;
				}
				if (!$result->isSuccess())
				{
					$this->acceptedDocumentGuard->markDocumentMutationUnknown($this->currentMutationContext);
					$result->setData(array_replace((array)$result->getData(), ['mutationOutcomeUnknown' => true]));

					return $result;
				}
				$lease = $this->checkMutationLease();
				if (!$lease->isSuccess())
				{
					return $lease;
				}
				$checkpoint = $this->acceptedDocumentGuard->updateDocumentMutationDetails(
					$this->currentMutationContext,
					['profileEffectState' => 'done'],
				);
				if (!$checkpoint->isSuccess())
				{
					return $checkpoint;
				}
				$this->currentMutationContext = $checkpoint->getData()['context'];

				return $result;
			},
		);
		if (!$lockAcquired && !$result->isSuccess())
		{
			$result->setData(array_replace((array)$result->getData(), ['mutationSafeAbort' => true]));
		}

		return $result;
	}

	/**
	 * @param Item\MemberCollection $members
	 *
	 * @return array<string, Item\Member>
	 */
	private function getMemberByUidMap(Item\MemberCollection $members): array
	{
		$map = [];
		foreach ($members as $member)
		{
			$map[$member->uid] = $member;
		}

		return $map;
	}

	private function updateMemberRequestProfileFields(
		Item\Member $member,
		Item\BlockCollection $blocks,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
	): void
	{
		$roleBlocks = $blocks->filterByRole($member->role);
		foreach ($roleBlocks as $block)
		{
			$fields = $this->fieldFactory->createByBlocks(new Item\BlockCollection($block), $member, $this->document);
			foreach ($fields as $field)
			{
				['fieldCode' => $fieldCode, 'fieldType' => $fieldType] = NameHelper::parse($field->name);
				if (
					$this->profileProvider->isFieldCodeUserProfileField($fieldCode)
					&& $this->hcmLinkFieldService->getSpecialHcmFieldTypeBySignFieldType($fieldType)
				)
				{
					$this->replaceValueInRequestField($block, $field, $member, $requestFields);
				}
			}
		}
	}

	private function replaceValueInRequestField(
		Item\Block $block,
		Item\Field $field,
		Item\Member $member,
		Item\Api\Property\Request\Field\Fill\FieldCollection $requestFields,
	): void
	{
		$value = $this->loadFieldValue($block, $field, $member);
		if ($value === null)
		{
			return;
		}

		$fieldValue = $this->fieldFillRequestValueFactory->createByValueItem($value);
		if ($fieldValue === null)
		{
			return;
		}

		foreach ($requestFields->toArray() as $requestField)
		{
			if ($requestField->name === $field->name)
			{
				$requestField->value = new Item\Api\Property\Request\Field\Fill\FieldValuesCollection($fieldValue);
				$requestField->trusted = $value->trusted ?? false;

				break;
			}
		}
	}

	/**
	 * To avoid creating rest offline events on rest hits
	 *
	 * @see \Bitrix\Rest\Event\ProviderOffline::finalize
	 */
	private function isRestrictedToCreateRestOfflineEvents(): bool
	{
		$requestUri = \Bitrix\Main\Application::getInstance()->getContext()?->getRequest()?->getRequestUri() ?? '';

		return str_starts_with($requestUri, '/rest/');
	}
}
