<?php

namespace Bitrix\Sign\Controllers\V1\B2e\Document;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Attribute;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Engine\Controller;
use Bitrix\Sign\Item;
use Bitrix\Sign\Operation\B2e\Processing\Approve;
use Bitrix\Sign\Operation\B2e\Processing\Cancel;
use Bitrix\Sign\Type\Access\AccessibleItemType;
use Bitrix\Sign\Type\Access\ItemIdentifierType;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\MemberStatus;

/**
 * Processing of a document initiated by an employee: the settings the wizard of the template saves -
 * how the company side finishes the document and who does the work afterwards - and the decision the
 * representative takes on a document already sent.
 */
final class Processing extends Controller
{
	public const ERROR_DOCUMENT_NOT_FOUND = 'SIGN_B2E_PROCESSING_DOCUMENT_NOT_FOUND';
	public const ERROR_DOCUMENT_NOT_TEMPLATE = 'SIGN_B2E_PROCESSING_DOCUMENT_NOT_TEMPLATE';
	public const ERROR_METHOD_UNKNOWN = 'SIGN_B2E_PROCESSING_METHOD_UNKNOWN';
	public const ERROR_METHOD_NOT_APPLICABLE = 'SIGN_B2E_PROCESSING_METHOD_NOT_APPLICABLE';
	public const ERROR_FEATURE_DISABLED = 'SIGN_B2E_PROCESSING_FEATURE_DISABLED';
	public const ERROR_RESPONSIBLE_REQUIRED = 'SIGN_B2E_PROCESSING_RESPONSIBLE_REQUIRED';
	public const ERROR_RESPONSIBLE_INVALID = 'SIGN_B2E_PROCESSING_RESPONSIBLE_INVALID';
	public const ERROR_RESPONSIBLE_NOT_ASSIGNABLE = 'SIGN_B2E_PROCESSING_RESPONSIBLE_NOT_ASSIGNABLE';
	public const ERROR_DEADLINE_INVALID = 'SIGN_B2E_PROCESSING_DEADLINE_INVALID';
	public const ERROR_NOT_REPRESENTATIVE = 'SIGN_B2E_PROCESSING_NOT_REPRESENTATIVE';
	public const ERROR_REASON_REQUIRED = 'SIGN_B2E_PROCESSING_REASON_REQUIRED';
	public const ERROR_DECISION_ALREADY_MADE = 'SIGN_B2E_PROCESSING_DECISION_ALREADY_MADE';
	public const ERROR_DECISION_NOT_YET = 'SIGN_B2E_PROCESSING_DECISION_NOT_YET';
	public const ERROR_REASON_TOO_LONG = 'SIGN_B2E_PROCESSING_REASON_TOO_LONG';

	/**
	 * The code the signing service answers a member who has already decided with. A repeat this
	 * controller did not see coming comes back with it, and the action reports it as its own.
	 *
	 * @see \Bitrix\SignSafe\Controllers\B2e\Role\Reviewer::acceptAction()
	 */
	private const SERVICE_ERROR_ALREADY_DONE = 'ALREADY_DONE';

	private const RESPONSIBLE_ENTITY_TYPES = [
		EntityType::USER,
		EntityType::ROLE,
	];

	#[Attribute\Access\LogicOr(
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_B2E_DOCUMENT_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'uid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
		new Attribute\ActionAccess(
			permission: ActionDictionary::ACTION_B2E_TEMPLATE_EDIT,
			itemType: AccessibleItemType::DOCUMENT,
			itemIdOrUidRequestKey: 'uid',
			identifiedBy: ItemIdentifierType::DOCUMENT_UID,
		),
	)]
	public function modifySettingsAction(
		string $uid,
		string $processingMethod,
		?string $responsibleEntityType = null,
		?int $responsibleEntityId = null,
		bool $taskEnabled = false,
		?int $taskDeadlineDays = null,
	): array
	{
		$document = $this->container->getDocumentRepository()->getByUid($uid);
		if ($document === null)
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DOCUMENT_NOT_FOUND'),
				self::ERROR_DOCUMENT_NOT_FOUND,
			));

			return [];
		}

		// a sent document is processed by the settings copied from its template, so only the template changes them
		if (!$document->isTemplated())
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DOCUMENT_NOT_TEMPLATE'),
				self::ERROR_DOCUMENT_NOT_TEMPLATE,
			));

			return [];
		}

		$method = ProcessingMethod::tryFrom($processingMethod);
		if ($method === null)
		{
			$this->addError(new Error('Unknown processing method', self::ERROR_METHOD_UNKNOWN));

			return [];
		}

		$isFeatureEnabled = Feature::instance()->isRepresentativeProcessingEnabled();

		// the company signs the document itself, so no responsible and no task survive the signature;
		// with the feature off this is also the one change still let through
		if ($method === ProcessingMethod::SIGN)
		{
			$responsibleEntityType = null;
			$responsibleEntityId = null;
			$taskEnabled = false;
			$taskDeadlineDays = null;
		}

		if ($method !== ProcessingMethod::SIGN && $document->initiatedByType !== InitiatedByType::EMPLOYEE)
		{
			$this->addError(new Error(
				'Processing without a signature is offered for a document initiated by an employee only',
				self::ERROR_METHOD_NOT_APPLICABLE,
			));

			return [];
		}

		if ($responsibleEntityId !== null && $responsibleEntityId < 1)
		{
			$responsibleEntityId = null;
		}

		if ($responsibleEntityId === null)
		{
			$responsibleEntityType = null;
		}
		elseif (!in_array($responsibleEntityType, self::RESPONSIBLE_ENTITY_TYPES, true))
		{
			$this->addError(new Error('Unknown entity of the responsible', self::ERROR_RESPONSIBLE_INVALID));

			return [];
		}
		elseif ($responsibleEntityType === EntityType::USER && !$this->isUserActive($responsibleEntityId))
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_RESPONSIBLE_INACTIVE'),
				self::ERROR_RESPONSIBLE_INVALID,
			));

			return [];
		}

		if ($taskEnabled && $responsibleEntityId === null)
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_RESPONSIBLE_REQUIRED'),
				self::ERROR_RESPONSIBLE_REQUIRED,
			));

			return [];
		}

		if ($taskDeadlineDays !== null && $taskDeadlineDays < 1)
		{
			$this->addError(new Error('Deadline of the task is not a number of days', self::ERROR_DEADLINE_INVALID));

			return [];
		}

		// A role of the structure is resolved to a user only when the document is accepted, and the right
		// of the user saving the settings is checked for it then. A user named directly is checked here
		// as well, and only when the assignment itself changes.
		$isTaskAssignmentChanged = $taskEnabled
			&& $this->isTaskAssignmentChanged($document, $responsibleEntityType, $responsibleEntityId)
		;
		if (
			$isTaskAssignmentChanged
			&& $responsibleEntityType === EntityType::USER
			&& !$this->container->getProcessingTaskService()->canUserAssignTask(
				$this->getCurrentUserId(),
				(int)$responsibleEntityId,
			)
		)
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_RESPONSIBLE_NOT_ASSIGNABLE'),
				self::ERROR_RESPONSIBLE_NOT_ASSIGNABLE,
			));

			return [];
		}

		$settings = [
			'processingMethod' => $method,
			'responsibleEntityType' => $responsibleEntityType,
			'responsibleEntityId' => $responsibleEntityId,
			'taskEnabled' => $taskEnabled,
			'taskDeadlineDays' => $taskDeadlineDays,
		];

		// the wizard saves the step every time, and a save of what is stored writes nothing
		if (!$this->isAnySettingChanged($document, $settings))
		{
			return [];
		}

		// The flag stops new settings from being created, not settings already saved from being sent
		// back: with the feature off the wizard shows a saved method read-only and saves the step as
		// usual, and the return to the signature goes through as well.
		if (!$isFeatureEnabled && $method !== ProcessingMethod::SIGN)
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_FEATURE_DISABLED'),
				self::ERROR_FEATURE_DISABLED,
			));

			return [];
		}

		foreach ($settings as $property => $value)
		{
			$document->{$property} = $value;
		}
		// The task is put on behalf of the portal, so its right to assign is the right of the user who
		// chose the assignment: an editor changing anything else leaves that user in place.
		if (!$taskEnabled)
		{
			$document->responsibleSetById = null;
		}
		elseif ($isTaskAssignmentChanged)
		{
			$document->responsibleSetById = $this->getCurrentUserId();
		}

		$result = $this->container->getDocumentRepository()->updateAllowingNull(
			$document,
			'responsibleEntityType',
			'responsibleEntityId',
			'taskDeadlineDays',
			'responsibleSetById',
		);
		$this->addErrorsFromResult($result);

		return [];
	}

	/**
	 * Approval of a document an employee has sent, taken instead of the signature of the
	 * company. The feature flag is not asked here and is not asked in the cancellation either: a
	 * document already sent is processed by the settings it carries, so switching the feature off
	 * would otherwise leave every running document undecidable.
	 */
	#[Attribute\ActionAccess(
		permission: ActionDictionary::ACTION_B2E_DOCUMENT_READ,
		itemType: AccessibleItemType::DOCUMENT,
		itemIdOrUidRequestKey: 'uid',
		identifiedBy: ItemIdentifierType::DOCUMENT_UID,
	)]
	public function approveAction(string $uid): array
	{
		$decision = $this->resolveDecision($uid);
		if ($decision === null)
		{
			return [];
		}

		[$document, $representative] = $decision;

		$this->addDecisionErrors((new Approve($document, $representative))->launch());

		return [];
	}

	/**
	 * Cancellation of a document an employee has sent. The reason is what the
	 * employee is left with, so a cancellation without one does not happen - the dialog of the
	 * decision keeps its own check, and this one holds for every other way to the action.
	 */
	#[Attribute\ActionAccess(
		permission: ActionDictionary::ACTION_B2E_DOCUMENT_READ,
		itemType: AccessibleItemType::DOCUMENT,
		itemIdOrUidRequestKey: 'uid',
		identifiedBy: ItemIdentifierType::DOCUMENT_UID,
	)]
	public function cancelAction(string $uid, string $reason = ''): array
	{
		$decision = $this->resolveDecision($uid);
		if ($decision === null)
		{
			return [];
		}

		$reason = trim($reason);
		if ($reason === '')
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_REASON_REQUIRED'),
				self::ERROR_REASON_REQUIRED,
			));

			return [];
		}

		if (mb_strlen($reason) > Cancel::REASON_MAX_LENGTH)
		{
			$this->addError(new Error(
				Loc::getMessage(
					'SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_REASON_TOO_LONG',
					['#MAX_LENGTH#' => Cancel::REASON_MAX_LENGTH],
				),
				self::ERROR_REASON_TOO_LONG,
			));

			return [];
		}

		[$document] = $decision;

		$this->addDecisionErrors((new Cancel($document, $reason, $this->getCurrentUserId()))->launch());

		return [];
	}

	/**
	 * The document of the decision together with the member it belongs to, or nothing at all when the
	 * decision may not be taken - the refusal is reported here, and the action has nothing left to do.
	 *
	 * @return array{Item\Document, Item\Member}|null
	 */
	private function resolveDecision(string $uid): ?array
	{
		$document = $this->container->getDocumentRepository()->getByUid($uid);
		if ($document === null)
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DOCUMENT_NOT_FOUND'),
				self::ERROR_DOCUMENT_NOT_FOUND,
			));

			return null;
		}

		// The decision belongs to the chosen representative alone. An approver of a middle
		// party takes part in the very same document and is none of the two members of the decision.
		$representative = $this->container->getMemberService()->getProcessingRepresentative($document);
		if ($representative === null || (int)$representative->entityId !== $this->getCurrentUserId())
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_NOT_REPRESENTATIVE'),
				self::ERROR_NOT_REPRESENTATIVE,
			));

			return null;
		}

		if ($this->isDecisionMade($document, $representative))
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DECISION_ALREADY_MADE'),
				self::ERROR_DECISION_ALREADY_MADE,
			));

			return null;
		}

		// the decision comes after the employee and the approvers: a cancellation before that would stop
		// the document in the middle of their signing
		if (!MemberStatus::isReadyForSigning($representative->status))
		{
			$this->addError(new Error(
				Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DECISION_NOT_YET'),
				self::ERROR_DECISION_NOT_YET,
			));

			return null;
		}

		return [$document, $representative];
	}

	/**
	 * The first decision wins and the second one is told the document already carries one.
	 * Both sides of it count: the member who has decided, and the document that has ended, because a
	 * document ended any other way leaves nothing to decide either.
	 */
	private function isDecisionMade(Item\Document $document, Item\Member $representative): bool
	{
		return MemberStatus::isFinishForSigning($representative->status)
			|| DocumentStatus::isFinalByDocument($document)
		;
	}

	/**
	 * A decision taken between the check of this request and its own run comes back from the signing
	 * service, and its code of a member already done becomes the code of the action.
	 */
	private function addDecisionErrors(Result $result): void
	{
		foreach ($result->getErrors() as $error)
		{
			if ((string)$error->getCode() === self::SERVICE_ERROR_ALREADY_DONE)
			{
				$this->addError(new Error(
					Loc::getMessage('SIGN_CONTROLLERS_V1_B2E_DOCUMENT_PROCESSING_DECISION_ALREADY_MADE'),
					self::ERROR_DECISION_ALREADY_MADE,
				));

				continue;
			}

			$this->addError($error);
		}
	}

	private function isUserActive(int $userId): bool
	{
		return $this->container->getUserService()->getUserById($userId)?->isActive === true;
	}

	private function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function isTaskAssignmentChanged(
		Item\Document $document,
		?string $responsibleEntityType,
		?int $responsibleEntityId,
	): bool
	{
		return !$document->taskEnabled
			|| $document->responsibleEntityType !== $responsibleEntityType
			|| $document->responsibleEntityId !== $responsibleEntityId
		;
	}

	/**
	 * @param array<string, mixed> $settings values of the request keyed by the document property
	 */
	private function isAnySettingChanged(Item\Document $document, array $settings): bool
	{
		foreach ($settings as $property => $value)
		{
			if ($document->{$property} !== $value)
			{
				return true;
			}
		}

		return false;
	}
}
