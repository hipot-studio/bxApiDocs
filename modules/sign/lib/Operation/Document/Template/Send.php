<?php

namespace Bitrix\Sign\Operation\Document\Template;

use Bitrix\Main\Error;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Document\Entity\Dummy;
use Bitrix\Sign\Helper\Field\NameHelper;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Document\BindingCollection;
use Bitrix\Sign\Item\Document\Template;
use Bitrix\Sign\Item\Document\Config\DocumentBlankReplacementConfig;
use Bitrix\Sign\Item\Field;
use Bitrix\Sign\Item\Member;
use Bitrix\Sign\Item\MemberCollection;
use Bitrix\Sign\Operation;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\CreateDocumentResult;
use Bitrix\Sign\Result\Operation\Document\Template\SendResult;
use Bitrix\Sign\Result\Result;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Placeholder\Restriction\PlaceholderRestrictionService;
use Bitrix\Sign\Service\Placeholder\Restriction\ScenarioContext;
use Bitrix\Sign\Service\Providers\MemberDynamicFieldInfoProvider;
use Bitrix\Sign\Service\Providers\ProfileProvider;
use Bitrix\Sign\Service\Sign\DocumentService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Type\BlockCode;
use Bitrix\Sign\Type\Document\ExternalDateCreateSourceType;
use Bitrix\Sign\Type\Document\ExternalIdSourceType;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\Template\Status;
use Bitrix\Sign\Type\Template\Visibility;
use Psr\Log\LoggerInterface;

final class Send implements Contract\Operation
{
	// The client binds a failed regional field by error code, not by message text (see
	// install/js/sign/v2/b2e/submit-document-info): the wording is translated, the code is not.
	// The code doubles as the phrase code, so one identifier describes the error on both sides.
	public const ERROR_CODE_EXTERNAL_ID_REQUIRED = 'SIGN_B2E_TEMPLATE_SEND_EXTERNAL_ID_REQUIRED';
	public const ERROR_CODE_EXTERNAL_DATE_REQUIRED = 'SIGN_B2E_TEMPLATE_SEND_EXTERNAL_DATE_REQUIRED';
	public const ERROR_CODE_EXTERNAL_DATE_INVALID = 'SIGN_B2E_TEMPLATE_SEND_EXTERNAL_DATE_INVALID';
	// The integration is the source of truth for such a field: overwriting it would break the
	// source, ignoring the passed value would mislead the caller. The field names the passed one.
	public const ERROR_CODE_EXTERNAL_FIELD_FROM_INTEGRATION = 'SIGN_B2E_TEMPLATE_SEND_EXTERNAL_FIELD_FROM_INTEGRATION';

	private const EXTERNAL_ID_FIELD = 'externalSettings.externalId';
	private const EXTERNAL_DATE_FIELD = 'externalSettings.externalDateCreate';

	private readonly DocumentService $documentService;
	private readonly DocumentRepository $documentRepository;
	private readonly MemberRepository $memberRepository;
	private readonly MemberService $memberService;
	private readonly ProfileProvider $profileProvider;
	private readonly MemberDynamicFieldInfoProvider $dynamicFieldProvider;
	private readonly BlockRepository $blockRepository;
	private readonly PlaceholderRestrictionService $placeholderRestrictionService;
	private readonly LoggerInterface $logger;

	/** @var array<int, list<string>> */
	private array $regionalBlockCodesByBlankId = [];

	/**
	 * @var list<array{name: string, value: string}>
	 */
	private array $validDynamicFields = [];

	/**
	 * @var list<array{name: string, value: string}>
	 */
	private array $validLocalFields = [];
	private ?BindingCollection $bindings = null;

	public function __construct(
		private readonly Template $template,
		private readonly int $responsibleUserId,
		private readonly array $fields = [],
		private readonly ?int $sendFromUserId = null,
		private readonly ?int $representativeUserId = null,
		private readonly ?MemberCollection $memberList = null,
		private readonly ?DocumentBlankReplacementConfig $blankReplacementConfig = null,
		private readonly ?string $externalId = null,
		private readonly ?string $externalDate = null,
		private readonly ?string $inviteMessage = null,
		?DocumentService $documentService = null,
		?ProfileProvider $profileProvider = null,
		?MemberDynamicFieldInfoProvider $dynamicFieldProvider = null,
		?BlockRepository $blockRepository = null,
		?PlaceholderRestrictionService $placeholderRestrictionService = null,
		private readonly bool $assignSmartDocumentToResponsible = false,
		?LoggerInterface $logger = null,
	)
	{
		$this->documentService = $documentService ?? Container::instance()->getDocumentService();
		$this->documentRepository = Container::instance()->getDocumentRepository();
		$this->memberRepository = Container::instance()->getMemberRepository();
		$this->memberService = Container::instance()->getMemberService();
		$this->profileProvider = $profileProvider ?? Container::instance()->getServiceProfileProvider();
		$this->dynamicFieldProvider = $dynamicFieldProvider ?? Container::instance()->getMemberDynamicFieldProvider();
		$this->blockRepository = $blockRepository ?? Container::instance()->getBlockRepository();
		$this->placeholderRestrictionService = $placeholderRestrictionService
			?? Container::instance()->getPlaceholderRestrictionService()
		;
		$this->logger = $logger ?? Container::instance()->getLogger('Operation');
	}

	public function launch(): Main\Result|SendResult
	{
		if ($this->template->id === null)
		{
			return Result::createByErrorData(message: 'Template is not saved');
		}

		if ($this->template->status !== Status::COMPLETED)
		{
			return Result::createByErrorData(message: 'Template is not completed');
		}

		if ($this->template->visibility === Visibility::INVISIBLE)
		{
			return Result::createByErrorData(message: 'Template is not visible');
		}

		if ($this->getSendFromUserId() < 1)
		{
			return Result::createByErrorData(message: 'Send from user is not set');
		}

		if ($this->responsibleUserId < 1)
		{
			return Result::createByErrorData(message: 'Responsible user id not set');
		}

		$document = $this->documentRepository->getByTemplateId($this->template->id);
		if ($document === null)
		{
			return Result::createByErrorData(message: 'Document not found');
		}

		if (!in_array($document?->initiatedByType, InitiatedByType::getAll(), true))
		{
			return Result::createByErrorData(message: 'Cant send document by template');
		}

		if ($document->initiatedByType === InitiatedByType::EMPLOYEE)
		{
			if ($this->sendFromUserId === null)
			{
				return Result::createByErrorData(message: 'Send from user id is not set');
			}

			$result = $this->validateFields($document);
			if (!$result->isSuccess())
			{
				return $result;
			}

			$result = $this->validateRegionalFields($document);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		else
		{
			$result = $this->validateCompanyExternalFields($document);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		// The message the sender attached to the invitation is stored by the write that creates the
		// document, which happens before configureAndStart schedules the configure agent: the invitation
		// is built asynchronously from the stored document. Hence the validation before any write.
		$validateMessageResult = (new Operation\Document\Validation\ValidateInviteMessage($this->inviteMessage))->launch();
		if (!$validateMessageResult->isSuccess())
		{
			return $validateMessageResult;
		}

		if ($document->initiatedByType === InitiatedByType::COMPANY)
		{
			$companyMember = $this->memberRepository->getByDocumentIdWithRole((int)$document->id, Role::ASSIGNEE);
			$companyId = in_array($companyMember?->entityType, [EntityType::COMPANY, EntityType::ROLE], true)
				? (int)$companyMember->entityId
				: 0
			;
			$companyResult = Container::instance()->getB2eDocumentService()->checkCompany($companyId);
			if (!$companyResult->isSuccess())
			{
				return $companyResult;
			}
		}

		$createResult = (new CreateDocumentFromTemplate(
			template: $this->template,
			templateDocument: $document,
			createdByUserId: $this->responsibleUserId,
			bindings: $this->bindings,
			blankReplacementConfig: $this->blankReplacementConfig,
			inviteMessage: $this->inviteMessage,
		))->launch();
		if (!$createResult instanceof CreateDocumentResult)
		{
			return $createResult;
		}

		$newDocument = $createResult->document;
		if (!$this->assignSmartDocumentToResponsible)
		{
			return $this->setUpAndStart($newDocument);
		}

		// Under the flag nothing starts the document before the agent is scheduled, so a failure thrown on
		// the way there takes the copy back as a failed result does, and the caller gets the failure itself.
		try
		{
			return $this->setUpAndStart($newDocument);
		}
		catch (\Throwable $failure)
		{
			$this->rollbackDocument($newDocument);

			throw $failure;
		}
	}

	/**
	 * Fills the created copy and schedules the agent that configures and starts it; a failed step rolls
	 * the copy back.
	 */
	private function setUpAndStart(Document $newDocument): Main\Result|SendResult
	{
		$result = $this->updateMembers($newDocument);
		if (!$result->isSuccess())
		{
			return $this->rollbackOnFailure($result, $newDocument);
		}

		$result = $this->fillFields($newDocument->id);
		if (!$result->isSuccess())
		{
			return $this->rollbackOnFailure($result, $newDocument);
		}

		$result = $this->applyRegionalFields($newDocument);
		if (!$result->isSuccess())
		{
			return $this->rollbackOnFailure($result, $newDocument);
		}

		$result = $this->applyCompanyExternalFields($newDocument);
		if (!$result->isSuccess())
		{
			return $this->rollbackOnFailure($result, $newDocument);
		}

		// The agent may start the document as soon as it is scheduled, so the send assigning the smart
		// document to the responsible leaves nothing that can still roll the document back after it.
		$isAgentScheduledLast = $this->assignSmartDocumentToResponsible;
		if (!$isAgentScheduledLast)
		{
			$result = $this->configureAndStart($newDocument);
			if (!$result->isSuccess())
			{
				return $this->rollbackOnFailure($result, $newDocument);
			}
		}

		$setSmartDocumentAssignedByIdResult = $this->setSmartDocumentAssignedById($newDocument);
		if (!$setSmartDocumentAssignedByIdResult->isSuccess())
		{
			return $this->rollbackOnFailure($setSmartDocumentAssignedByIdResult, $newDocument);
		}

		$employeeMember = $this->memberRepository->getByDocumentIdWithRole($newDocument->id, Role::SIGNER);
		if ($employeeMember === null)
		{
			$result = (new Result())->addError(new Error('Employee member not found'));

			return $this->rollbackOnFailure($result, $newDocument);
		}

		$companySideMember = $this->getCompanySideMember($newDocument);
		if ($companySideMember === null && $newDocument->processingMethod !== ProcessingMethod::AUTO)
		{
			$result = (new Result())->addError(
				new Error(
					$newDocument->processingMethod === ProcessingMethod::REVIEW
						? 'Reviewer member not found'
						: 'Assignee member not found'
				),
			);

			return $this->rollbackOnFailure($result, $newDocument);
		}

		if ($isAgentScheduledLast)
		{
			$result = $this->configureAndStart($newDocument);
			if (!$result->isSuccess())
			{
				return $this->rollbackOnFailure($result, $newDocument);
			}
		}

		return new SendResult($newDocument, $employeeMember, $companySideMember);
	}

	/**
	 * The member taking care of the document on the company side: the assignee signing it, the
	 * representative reviewing it, or nobody at all when the company accepts the document without
	 * anyone from its side.
	 */
	private function getCompanySideMember(Document $document): ?Member
	{
		return match ($document->processingMethod)
		{
			ProcessingMethod::REVIEW => $this->memberService->getProcessingRepresentative($document),
			ProcessingMethod::AUTO => null,
			default => $this->memberRepository->getByDocumentIdWithRole($document->id, Role::ASSIGNEE),
		};
	}

	private function setSmartDocumentAssignedById(Document $document): Main\Result
	{
		$result = new Main\Result();
		$entity = $this->documentService->getDocumentEntity($document);
		if ($entity === null)
		{
			return $result->addError(new Error('Entity not found'));
		}

		// a document with no member of the company side is taken care of by its representative
		$assignee = $this->memberService->getAssignee($document);
		$assigneeUserId = $assignee !== null
			? $this->memberService->getUserIdForMember($assignee, $document)
			: $document->representativeId
		;
		if ($assigneeUserId === null)
		{
			return $result->addError(new Error('Assignee user not found'));
		}

		if ($this->assignSmartDocumentToResponsible)
		{
			return $this->assignToResponsibleWithObservers($entity, $assigneeUserId);
		}

		if (!$entity->setAssignedById($assigneeUserId))
		{
			return $result->addError(new Error('Cannot set assignee user'));
		}

		if (!$entity->addObserver($assigneeUserId))
		{
			return $result->addError(new Error('Cannot add observer user'));
		}

		return $result;
	}

	/**
	 * The responsible of the request takes the smart document. The user of the company side keeps
	 * watching it, and so does a sender who is not the responsible: with the right to read only own
	 * documents the sender would lose the document sent for a colleague otherwise.
	 */
	private function assignToResponsibleWithObservers(Dummy $entity, int $companySideUserId): Main\Result
	{
		$observerIds = [$companySideUserId];
		if ($this->sendFromUserId !== null && $this->sendFromUserId !== $this->responsibleUserId)
		{
			$observerIds[] = $this->sendFromUserId;
		}

		if (!$entity->assignWithObservers($this->responsibleUserId, ...$observerIds))
		{
			return (new Main\Result())->addError(new Error('Cannot set assignee user'));
		}

		return new Main\Result();
	}

	private function updateMembers(Document $document): Main\Result
	{
		$operation = new SetupTemplateMembers(
			document: $document,
			sendFromUserId: $this->sendFromUserId,
			representativeUserId: $this->representativeUserId,
			memberList: $this->memberList,
		);

		return $operation->launch();
	}

	private function rollbackOnFailure(Main\Result $result, Document $document): Main\Result
	{
		if ($result->isSuccess() || $document->id === null)
		{
			return $result;
		}

		$rollbackResult = $this->rollbackDocument($document);
		if (!$rollbackResult->isSuccess())
		{
			$result->addErrors($rollbackResult->getErrors());
		}

		return $result;
	}

	/**
	 * A failed rollback is logged here: after a thrown failure no result carries its errors. A rollback
	 * failing by an exception must not replace the failure that caused it, and the exception is logged by
	 * its kind and place: its text may carry personal data.
	 */
	private function rollbackDocument(Document $document): Main\Result
	{
		try
		{
			$result = $this->documentService->rollbackNewDocument((int)$document->id);
		}
		catch (\Throwable $exception)
		{
			$this->logger->error(
				'Rollback of the document {documentId} failed with {exceptionClass} at {file}:{line}',
				[
					'documentId' => $document->id,
					'exceptionClass' => $exception::class,
					'file' => $exception->getFile(),
					'line' => $exception->getLine(),
				],
			);

			return (new Main\Result())->addError(new Error('Document rollback failed'));
		}

		if (!$result->isSuccess())
		{
			$this->logger->error(
				'Rollback of the document {documentId} failed: {errorCodes}',
				[
					'documentId' => $document->id,
					'errorCodes' => implode(', ', array_map(
						static fn(Error $error): string => (string)$error->getCode(),
						$result->getErrors(),
					)),
				],
			);
		}

		return $result;
	}

	private function configureAndStart(Document $newDocument): Main\Result
	{
		Container::instance()->getDocumentAgentService()->addConfigureAndStartAgent($newDocument->uid);

		return new Main\Result();
	}

	/**
	 * A regional field is mandatory for the employee exactly when the document is due the matching regional
	 * block, which is the condition the restriction config answers for the block creation of configure as
	 * well, and the one that makes the UI render the input (see
	 * Controllers\V1\B2e\Document\Template::getFieldsAction). The check runs on the template document before
	 * CreateDocumentFromTemplate, so invalid input never creates a document that has to be rolled back.
	 */
	private function validateRegionalFields(Document $templateDocument): Main\Result
	{
		$result = new Main\Result();

		if (
			$this->isRegionalBlockRequired($templateDocument, BlockCode::B2E_EXTERNAL_ID)
			&& $this->getExternalIdValue() === ''
		)
		{
			return $result->addError($this->makeRegionalFieldError(self::ERROR_CODE_EXTERNAL_ID_REQUIRED));
		}

		if (!$this->isRegionalBlockRequired($templateDocument, BlockCode::B2E_EXTERNAL_DATE_CREATE))
		{
			return $result;
		}

		$externalDate = $this->getExternalDateValue();
		if ($externalDate === '')
		{
			return $result->addError($this->makeRegionalFieldError(self::ERROR_CODE_EXTERNAL_DATE_REQUIRED));
		}

		if (!$this->isValidManualExternalDate($externalDate))
		{
			return $result->addError($this->makeRegionalFieldError(self::ERROR_CODE_EXTERNAL_DATE_INVALID));
		}

		return $result;
	}

	private function makeRegionalFieldError(string $errorCode): Error
	{
		return new Error(Loc::getMessage($errorCode), $errorCode);
	}

	/**
	 * A company document takes a passed external field over the value of its template, unless the
	 * template takes the field from the integration. Checked on the template document before
	 * CreateDocumentFromTemplate, so a refused field never creates a document to roll back.
	 */
	private function validateCompanyExternalFields(Document $templateDocument): Main\Result
	{
		$result = new Main\Result();

		if (
			$this->getExternalIdValue() !== ''
			&& $templateDocument->externalIdSourceType === ExternalIdSourceType::HCMLINK
		)
		{
			return $result->addError($this->makeExternalFieldFromIntegrationError(self::EXTERNAL_ID_FIELD));
		}

		$externalDate = $this->getExternalDateValue();
		if ($externalDate === '')
		{
			return $result;
		}

		if ($templateDocument->externalDateCreateSourceType === ExternalDateCreateSourceType::HCMLINK)
		{
			return $result->addError($this->makeExternalFieldFromIntegrationError(self::EXTERNAL_DATE_FIELD));
		}

		if (!$this->isValidManualExternalDate($externalDate))
		{
			return $result->addError($this->makeRegionalFieldError(self::ERROR_CODE_EXTERNAL_DATE_INVALID));
		}

		return $result;
	}

	private function makeExternalFieldFromIntegrationError(string $field): Error
	{
		return new Error(
			'External field is filled by the integration',
			self::ERROR_CODE_EXTERNAL_FIELD_FROM_INTEGRATION,
			['field' => $field],
		);
	}

	/**
	 * Persists the regional external fields (registration number, creation date) entered on the document
	 * creation step as MANUAL values, mirroring the company flow. The values are stored on the document
	 * before configureAndStart schedules the configure agent; when that agent later runs, it reads the
	 * trusted MANUAL value through FieldValue::getB2eRegionalFieldValue and substitutes the matching
	 * placeholder. A value is stored only when the created document is due the matching regional block (the
	 * same question the restriction config answers for the block creation itself), so that without such a
	 * block nothing is persisted (otherwise a stray externalId would leak into the smart-document title as
	 * "No <externalId>"). Employee input is already checked by validateRegionalFields;
	 * the date is re-checked here because the created document may carry a replaced blank.
	 * A company document takes the passed values in applyCompanyExternalFields.
	 */
	private function applyRegionalFields(Document $newDocument): Main\Result
	{
		if ($newDocument->initiatedByType !== InitiatedByType::EMPLOYEE)
		{
			return new Main\Result();
		}

		$externalId = $this->getExternalIdValue();
		if ($externalId !== '' && $this->isRegionalBlockRequired($newDocument, BlockCode::B2E_EXTERNAL_ID))
		{
			$result = $this->documentService->modifyExternalId(
				documentUid: $newDocument->uid,
				externalId: $externalId,
				sourceType: ExternalIdSourceType::MANUAL,
				hcmLinkSettingId: null,
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		$externalDate = $this->getExternalDateValue();
		if (
			$externalDate !== ''
			&& $this->isRegionalBlockRequired($newDocument, BlockCode::B2E_EXTERNAL_DATE_CREATE)
			&& $this->isValidManualExternalDate($externalDate)
		)
		{
			$result = $this->documentService->modifyExternalDate(
				documentUid: $newDocument->uid,
				sourceType: ExternalDateCreateSourceType::MANUAL,
				externalDate: $externalDate,
				hcmLinkSettingId: null,
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		return new Main\Result();
	}

	/**
	 * Stores a passed external field of a company document as MANUAL over the value copied from the
	 * template, before configureAndStart schedules the configure agent; a field that is not passed
	 * stays as the template has it. The template refusing the field is checked by
	 * validateCompanyExternalFields.
	 */
	private function applyCompanyExternalFields(Document $newDocument): Main\Result
	{
		if ($newDocument->initiatedByType === InitiatedByType::EMPLOYEE)
		{
			return new Main\Result();
		}

		$externalId = $this->getExternalIdValue();
		if ($externalId !== '')
		{
			$result = $this->documentService->modifyExternalId(
				documentUid: $newDocument->uid,
				externalId: $externalId,
				sourceType: ExternalIdSourceType::MANUAL,
				hcmLinkSettingId: null,
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		$externalDate = $this->getExternalDateValue();
		if ($externalDate !== '')
		{
			return $this->documentService->modifyExternalDate(
				documentUid: $newDocument->uid,
				sourceType: ExternalDateCreateSourceType::MANUAL,
				externalDate: $externalDate,
				hcmLinkSettingId: null,
			);
		}

		return new Main\Result();
	}

	/**
	 * Whether the document is due the regional block, asked of the single restriction config method the
	 * block creation of configure uses (Blanks\Block\Factory::shouldCreateRegionalBlock).
	 */
	private function isRegionalBlockRequired(Document $document, string $regionalBlockCode): bool
	{
		return $this->placeholderRestrictionService->isRegionalBlockRequired(
			ScenarioContext::fromAxes(initiatedByType: $document->initiatedByType),
			fn(): bool => in_array(
				$regionalBlockCode,
				$this->getExistingRegionalBlockCodes($document->blankId),
				true,
			),
		);
	}

	/**
	 * @return list<string>
	 */
	private function getExistingRegionalBlockCodes(?int $blankId): array
	{
		if ($blankId === null)
		{
			return [];
		}

		return $this->regionalBlockCodesByBlankId[$blankId] ??= $this->blockRepository
			->getExistingB2eRegionalBlockCodesByBlankId($blankId)
		;
	}

	private function getExternalIdValue(): string
	{
		return trim((string)$this->externalId);
	}

	private function getExternalDateValue(): string
	{
		return trim((string)$this->externalDate);
	}

	private function isValidManualExternalDate(string $externalDate): bool
	{
		try
		{
			Main\Type\DateTime::createFromUserTime($externalDate);
		}
		catch (Main\ObjectException)
		{
			return false;
		}

		return true;
	}

	private function fillFields(int $documentId): Main\Result
	{
		$signer = $this->memberRepository->getByDocumentIdWithRole($documentId, Role::SIGNER);
		if (!$signer)
		{
			return (new Main\Result())->addError(new Main\Error('Signer not found in new document'));
		}

		$result = $this->saveValidDynamicFields($signer);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$result = $this->saveValidLocalFields($signer);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return new Main\Result();
	}

	private function validateFields(Document $document): Main\Result
	{
		$allowedFieldMap = $this->getAllowedFieldsMap($document);
		$presentFieldsMap = [];
		foreach ($this->fields as $field)
		{
			$name = trim((string)($field['name'] ?? ''));
			$value = trim((string)($field['value'] ?? ''));
			$allowedField = $allowedFieldMap[$name] ?? null;
			if (!$allowedField instanceof Field)
			{
				return (new Result())->addError(new Main\Error("Unexpected field: $name"));
			}

			if ($allowedField->required !== false && $value === '')
			{
				return (new Result())->addError(new Main\Error("No value for required field: $name"));
			}

			['fieldCode' => $fieldCode] = NameHelper::parse($name);
			if ($this->profileProvider->isFieldCodeUserProfileField($fieldCode))
			{
				$this->validLocalFields[] = ['name' => $name, 'value' => $value];
			}
			elseif ($this->dynamicFieldProvider->isFieldCodeMemberDynamicField($fieldCode))
			{
				$this->validDynamicFields[] = ['name' => $name, 'value' => $value];
			}
			else
			{
				return (new Result())->addError(new Main\Error("Unexpected field: $name"));
			}

			$presentFieldsMap[$name] = $value;
		}

		foreach ($allowedFieldMap as $field)
		{
			$value = $presentFieldsMap[$field->name] ?? '';
			if ($field->required !== false && $value === '')
			{
				return (new Result())->addError(new Main\Error("No value for required field: $field->name"));
			}
		}

		return new Result();
	}

	/**
	 * @param Document $document
	 *
	 * @return array<string, Field>
	 */
	private function getAllowedFieldsMap(Document $document): array
	{
		if ($this->sendFromUserId === null)
		{
			return [];
		}

		return (new \Bitrix\Sign\Factory\Field())
			->createDocumentFutureSignerFields($document, $this->sendFromUserId)
			->getNameMap()
		;
	}

	private function saveValidLocalFields(Member $signer): Main\Result
	{
		if (!$this->validLocalFields)
		{
			return new Main\Result();
		}

		$operation = new Operation\Member\SaveFields(
			member: $signer,
			fields: $this->validLocalFields,
		);

		return $operation->launch();
	}

	private function saveValidDynamicFields(Member $signer): Main\Result
	{
		if (!$this->validDynamicFields)
		{
			return new Main\Result();
		}

		$operation = new Operation\FillFields(
			fields: $this->validDynamicFields,
			member: $signer,
		);

		return $operation->launch();
	}

	private function getSendFromUserId(): int
	{
		$userId = (int)$this->sendFromUserId;

		return $userId ?: $this->template->createdById;
	}

	public function setBindings(BindingCollection $bindings): void
	{
		$this->bindings = $bindings;
	}
}
