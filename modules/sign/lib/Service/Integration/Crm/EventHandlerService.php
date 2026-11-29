<?php

namespace Bitrix\Sign\Service\Integration\Crm;

use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Relation\RelationManager;
use Bitrix\Crm\Timeline\SignDocument\DocumentData;
use Bitrix\Crm\Timeline\SignDocument\MessageData;
use Bitrix\Crm\Timeline\SignDocument\Signer;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Callback\Messages\Member\MemberStatusChanged;
use Bitrix\Sign\Integration\CRM\Model\EventData;
use Bitrix\Crm\Activity\Provider\SignDocument;
use Bitrix\Crm;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Member\ChannelType;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign;

class EventHandlerService
{
	private Sign\Service\Sign\MemberService $memberService;

	public function __construct(?Sign\Service\Sign\MemberService $memberService = null)
	{
		$this->memberService = $memberService ?? Container::instance()->getMemberService();
	}

	private function isAvailable():bool
	{
		return Loader::includeModule('crm') === true;
	}

	/**
	 * Handle calling from proxy and create timeline event.
	 *
	 * @param array $data
	 * @param string $secCode
	 *
	 * @throws ArgumentOutOfRangeException
	 */
	public function handleTimelineEvent(array $data, string $secCode)
	{
		if (!$this->isAvailable())
		{
			return;
		}

		$documentHash = $data['documentHash'] ?? null;
		$memberHash = $data['memberHash'] ?? null;
		$eventType = $data['eventType'] ?? null;

		$document = Container::instance()->getDocumentRepository()->getByUid($documentHash);
		if ($document)
		{
			$member = null;
			if ($memberHash)
			{
				$member = Container::instance()->getMemberRepository()->getByUid($memberHash);
			}
			$eventData = new EventData();
			$eventData->setEventType($eventType)
				->setDocumentItem($document)
				->setMemberItem($member);

			foreach ($data as $key => $value)
			{
				if ($key !== 'documentHash' && $key !== 'memberHash' && $key !== 'eventType')
				{
					$eventData->addDataValue($key, $value);
				}
			}

			$this->createTimelineEvent(
				$eventData,
			);
		}
	}

	public function handleCurrentDocumentStatus(
		Sign\Item\Document $document,
		?int $initiatorUserId = null,
	): void
	{
		$eventType = $this->getDocumentStatusEventType($document);

		if (!isset($eventType))
		{
			return;
		}

		$eventData = new EventData();
		$eventData->setEventType($eventType)
			->setDocumentItem($document)
			->addDataValue(EventData::DATA_KEY_INITIATOR, $initiatorUserId)
		;

		$this->createTimelineEvent($eventData);
	}

	private function getDocumentStatusEventType(Sign\Item\Document $document): ?string
	{
		return match ($document->status)
		{
			Sign\Type\DocumentStatus::STOPPED => $this->getStoppedDocumentEventType($document),
			Sign\Type\DocumentStatus::DONE => $this->getDoneDocumentEventType($document),
			default => null,
		};
	}

	/**
	 * An application the company accepted without signing it is not a signed
	 * document, and the history is the only place that says so.
	 */
	private function getDoneDocumentEventType(Sign\Item\Document $document): string
	{
		if (!$this->isByEmployee($document))
		{
			return EventData::TYPE_ON_DONE;
		}

		return match ($document->processingMethod)
		{
			Sign\Type\Document\ProcessingMethod::AUTO => EventData::TYPE_ON_ACCEPTED_AUTOMATICALLY,
			Sign\Type\Document\ProcessingMethod::REVIEW => EventData::TYPE_ON_APPROVED_BY_REPRESENTATIVE,
			default => EventData::TYPE_ON_DONE,
		};
	}

	/**
	 * The reason is what tells the decision of the representative from every other way a
	 * document ends up stopped - a deadline of the signing service, a refusal of the employee -
	 * because the decision is the only thing that writes one.
	 */
	private function getStoppedDocumentEventType(Sign\Item\Document $document): string
	{
		$isCancelledByRepresentative = $this->isByEmployee($document)
			&& $document->processingMethod === Sign\Type\Document\ProcessingMethod::REVIEW
			&& ($document->cancelReason ?? '') !== ''
		;

		return $isCancelledByRepresentative
			? EventData::TYPE_ON_CANCELED_BY_REPRESENTATIVE
			: EventData::TYPE_ON_STOPPED
		;
	}

	/**
	 * The task of the processing is put once the document is already done, so what became of it is
	 * an event of its own rather than part of the completion.
	 *
	 * The title is the one the task was given and travels with the event: read back at render time
	 * it would rewrite the record on a rename and empty it on a deletion, while the history states
	 * what happened then.
	 */
	public function handleProcessingTaskCreated(Sign\Item\Document $document, int $taskId, string $taskTitle): void
	{
		$eventData = new EventData();
		$eventData
			->setEventType(EventData::TYPE_ON_PROCESSING_TASK_CREATED)
			->setDocumentItem($document)
			->addDataValue(EventData::DATA_KEY_PROCESSING_TASK_ID, $taskId)
			->addDataValue(EventData::DATA_KEY_PROCESSING_TASK_TITLE, $taskTitle)
		;

		$this->createProcessingTaskEvent($eventData);
	}

	/**
	 * The document stays accepted whatever the task does, and the failure is written down
	 * where the outcome of the application is read.
	 */
	public function handleProcessingTaskFailed(Sign\Item\Document $document): void
	{
		$eventData = new EventData();
		$eventData
			->setEventType(EventData::TYPE_ON_PROCESSING_TASK_FAILED)
			->setDocumentItem($document)
		;

		$this->createProcessingTaskEvent($eventData);
	}

	/**
	 * A document that is on no card of crm has no history to be written to: the task is put by the
	 * change of the status, which knows nothing about where the document is shown.
	 */
	private function createProcessingTaskEvent(EventData $eventData): void
	{
		$document = $eventData->getDocumentItem();
		if (($document->entityTypeId ?? 0) < 1 || ($document->entityId ?? 0) < 1)
		{
			return;
		}

		$this->createTimelineEvent($eventData);
	}

	/**
	 * Annulment is a reversible mark on a completed signer member, on top of the
	 * `done` status, not a DocumentStatus transition, so it is a separate entry
	 * point rather than part of handleCurrentDocumentStatus().
	 *
	 * The annulled member is optional: when provided it is threaded to the timeline
	 * (via EventData::setMemberItem, which surfaces the member on the log entry so
	 * the rendered event can point to the employee whose signing was annulled). When
	 * omitted the event stays document-level, preserving the legacy behaviour.
	 *
	 * A mass action reports how many signings it changed instead of a member, so
	 * that one entry per document still tells a partial annulment from a complete
	 * one. Both arguments are optional and independent: an event without either
	 * renders exactly as it did before they existed.
	 */
	public function handleDocumentAnnulled(
		Sign\Item\Document $document,
		int $initiatorUserId,
		bool $annul,
		?Sign\Item\Member $member = null,
		?int $annulledMembersCount = null,
	): void
	{
		$eventType = $annul
			? EventData::TYPE_ON_ANNULLED
			: EventData::TYPE_ON_ANNULMENT_CANCELED
		;

		$eventData = new EventData();
		$eventData->setEventType($eventType)
			->setDocumentItem($document)
			->setMemberItem($member)
			->addDataValue(EventData::DATA_KEY_INITIATOR, $initiatorUserId)
		;

		if ($annulledMembersCount !== null)
		{
			$eventData->addDataValue(EventData::DATA_KEY_ANNULLED_MEMBERS_COUNT, $annulledMembersCount);
		}

		$this->createTimelineEvent($eventData);
	}

	/**
	 * @param string|null $previousStatus the status the member held before this callback was applied.
	 *   A caller that knows it lets the events tell a redelivered callback from a real change; a caller
	 *   that does not leaves every event counted as a change.
	 */
	public function handleCurrentMemberStatus(
		Sign\Item\Document $document,
		Sign\Item\Member $member,
		MemberStatusChanged $message,
		?string $previousStatus = null,
	): void
	{
		$eventTypes = $this->isByEmployee($document)
			? $this->getByEmployeeEventTypeForMember($document, $member, $message->getInitiatorUid(), $message->getErrorCode())
			: $this->getEventTypeForMember($document, $member, $message->getInitiatorUid(), $message->getErrorCode())
		;

		if (!$eventTypes)
		{
			return;
		}

		$userId = $this->getInitiatorUserIdByUid($document, $message->getInitiatorUid());

		foreach ($eventTypes as $eventType)
		{
			$eventData = new EventData();
			$eventData
				->setEventType($eventType)
				->setDocumentItem($document)
				->setMemberItem($this->getMemberForEvent($eventType, $document, $member))
				->addDataValue(EventData::DATA_KEY_INITIATOR, $userId)
				->addDataValue(EventData::DATA_KEY_PROVIDER_NAME, $message->getProvider())
				->addDataValue(EventData::DATA_KEY_SES_SIGN, $message->getSesSign())
				->addDataValue(EventData::DATA_KEY_SES_USERNAME, $message->getSesUsername())
				->setMemberStatusChanged($previousStatus === null || $previousStatus !== $member->status)
			;

			$this->createTimelineEvent($eventData);
		}
	}

	private function getMemberForEvent(string $eventType, Sign\Item\Document $document, Sign\Item\Member $eventMember): Sign\Item\Member
	{
		return match ($eventType)
		{
			EventData::TYPE_ON_SIGNED_BY_RESPONSIBILITY_PERSON => $document->isInitiatedByEmployee()
				? $this->memberService->getSigner($document) // signer, on assignee done (by employee)
				: $eventMember // signer, on signer done (by company)
			,
			default => $eventMember,
		};
	}

	/**
	 * Create row of the Document changing in timeline of the (deal/document/any related object)
	 *
	 * @param EventData $eventData
	 *
	 * @return void
	 * @throws ArgumentOutOfRangeException
	 */
	public function createTimelineEvent(EventData $eventData): void
	{
		if (!$this->isAvailable())
		{
			return;
		}

		$eventType = $eventData->getEventType();

		$item = Crm\Service\Container::getInstance()
			->getFactory($eventData->getDocumentItem()->entityTypeId)
			->getItem($eventData->getDocumentItem()->entityId)
		;

		if (!$item)
		{
			return;
		}

		$documentData = $this->prepareDocumentData($item, $eventData);
		$messageData = $this->prepareMessageData($eventData);
		$itemIdentifier = ItemIdentifier::createByItem($item);

		$this->getCreator($eventData->getDocumentItem()->entityTypeId)->createEvent(
			$eventType,
			$itemIdentifier,
			$eventData,
			$documentData,
			$messageData,
		);

		SignDocument::onDocumentUpdate(
			$item->getId(),
		);
	}

	private function getDealRelation(int $smartDocumentId, int $entityTypeId): ?Item
	{
		if ($entityTypeId !== \CCrmOwnerType::SmartDocument)
		{
			return null;
		}

		$itemId = new \Bitrix\Crm\ItemIdentifier(
			$entityTypeId,
			$smartDocumentId,
		);

		$itemId = (new RelationManager)->getParentElements($itemId)[0] ?? null;
		if (
			!$itemId
			|| !$itemId->getEntityId()
			|| $itemId->getEntityTypeId() !== \CCrmOwnerType::Deal
		)
		{
			return null;
		}

		return Crm\Service\Container::getInstance()
			->getFactory(\CCrmOwnerType::Deal)
			->getItem($itemId->getEntityId())
		;
	}

	private function prepareDocumentData(Item $item, EventData $eventData): DocumentData
	{
		$document = $eventData->getDocumentItem();
		$member = $eventData->getMemberItem();

		$deal = $this->getDealRelation($item->getId(), $item->getEntityTypeId());

		$bindings = [];

		if ($deal)
		{
			$bindings[] = [
				'ENTITY_TYPE_ID' => \CCrmOwnerType::Deal,
				'ENTITY_ID'=> $deal->getId(),
			];
		}

		$documentData = DocumentData::createFromArray([
			'documentId' => $document->id,
			'documentHash' => $document->uid,
			'memberHash' => $member?->uid,
			'item' => $item,
			'bindings' => $bindings,
			'initiatorUserId' => $eventData->getInitiatorUserId(),
			'initiatedByType' => $document->initiatedByType->value,
			'annulledMembersCount' => $eventData->getData()[EventData::DATA_KEY_ANNULLED_MEMBERS_COUNT] ?? null,
			'cancelReason' => $this->resolveCancelReason($eventData),
			'processingTaskId' => $eventData->getData()[EventData::DATA_KEY_PROCESSING_TASK_ID] ?? null,
			'processingTaskTitle' => $eventData->getData()[EventData::DATA_KEY_PROCESSING_TASK_TITLE] ?? null,
		]);

		if ($member?->channelValue)
		{
			$documentData->addSigner(Signer::createFromArray([
					'title' => $member->channelValue,
					'hash' => $member->uid,
				],
			));
		}

		return $documentData;
	}

	/**
	 * The reason belongs to the record of the decision and to nothing else: carried by every event
	 * of the same document, it would end up in the settings of records that say nothing about it.
	 *
	 * The text reaches crm as the representative typed it - trimming it or escaping it here would
	 * store one text and show another.
	 */
	private function resolveCancelReason(EventData $eventData): ?string
	{
		if ($eventData->getEventType() !== EventData::TYPE_ON_CANCELED_BY_REPRESENTATIVE)
		{
			return null;
		}

		return $eventData->getDocumentItem()->cancelReason;
	}

	/**
	 * @param EventData $eventData
	 * @return MessageData|null
	 */
	private function prepareMessageData(EventData $eventData): ?MessageData
	{
		$member = $eventData->getMemberItem();
		$document = $eventData->getDocumentItem();
		if (!$member)
		{
			return null;
		}

		$type = match ($member->channelType) {
			ChannelType::PHONE => Crm\Timeline\SignDocument\Channel::TYPE_SMS,
			ChannelType::IDLE => $this->memberService->skipChatInvitationForMember($member, $document)
				? Crm\Timeline\SignDocument\Channel::TYPE_B24
				: Crm\Timeline\SignDocument\Channel::TYPE_CHAT
			,
			default => Crm\Timeline\SignDocument\Channel::TYPE_EMAIL,
		};

		$emptyName = Loc::getMessage('SIGN_CONTROLLER_INTEGRATION_TITLE_EMPTY');
		$emptyName = $emptyName ?: 'Recipient';

		$title = $member->role === Role::ASSIGNEE
			? ($document->initiator ?? $member->channelValue ?? $emptyName)
			: ($member->name ?? $member->channelValue)
		;

		return MessageData::createFromArray([
			'recipient' => [
				'title' => $title ?: $emptyName,
				'hash' => $member->uid,
			],
			'channel' => [
				'type' => $type,
				'identifier' => $member->channelValue,
			],
			'subject' => $eventData->getData()['subject'] ?? '',
			'author' => $eventData->getData()['author'] ?? '',
			'integrityState' => $eventData->getData()['integrityState'] ?? '',
			'error' => $eventData?->getError(),
			'provider' => [
				'name' =>  $eventData->getData()[$eventData::DATA_KEY_PROVIDER_NAME] ?? null,
				'goskey' => [
					'orderId' => $eventData->getData()[$eventData::DATA_KEY_GOSKEY_ORDER_ID] ?? null,
				],
				'ses' => [
					'username' => $eventData->getData()[$eventData::DATA_KEY_SES_USERNAME] ?? null,
					'sign' => $eventData->getData()[$eventData::DATA_KEY_SES_SIGN] ?? null,
				],
			],
		]);
	}

	private function getCreator(int $entityTypeId): B2bEventCreator|B2eEventCreator
	{
		return match ($entityTypeId) {
			\CCrmOwnerType::SmartDocument => new B2bEventCreator(),
			\CCrmOwnerType::SmartB2eDocument => new B2eEventCreator(),
		};
	}

	/**
	 * @return array<string>
	 */
	private function getEventTypeForMember(
		Sign\Item\Document $document,
		Sign\Item\Member $member,
		string $initiatorUid = '',
		string $errorCode = '',
	): array
	{
		$event = match ($member->role)
		{
			Role::SIGNER => $this->getEventTypeForSigner($member, $initiatorUid, $errorCode),
			Role::ASSIGNEE => $this->getEventTypeForAssignee($member, $errorCode),
			Role::REVIEWER => $this->getEventTypeForReviewer($document, $member),
			Role::EDITOR => $this->getEventTypeForEditor($member),
			default => null,
		};
		return $event !== null ? [$event] : [];
	}

	/**
	 * @return array<string>
	 */
	private function getByEmployeeEventTypeForMember(
		Sign\Item\Document $document,
		Sign\Item\Member $member,
		string $initiatorUid = '',
		string $errorCode = '',
	): array
	{
		// in byCompany scenario assignee->done fired TYPE_ON_ASSIGNEE_DONE
		if ($member->role === Role::ASSIGNEE && $member->status === Sign\Type\MemberStatus::DONE)
		{
			return [
				EventData::TYPE_ON_SIGNED_BY_RESPONSIBILITY_PERSON,
				EventData::TYPE_ON_ASSIGNEE_DONE,
			];
		}

		// in byCompany scenario signer->ready fired TYPE_ON_SIGNED_BY_RESPONSIBILITY_PERSON event
		if (
			$member->role === Role::SIGNER
			&& in_array($member->status, [Sign\Type\MemberStatus::READY, Sign\Type\MemberStatus::STOPPABLE_READY], true)
		)
		{
			return [];
		}

		return $this->getEventTypeForMember($document, $member, $initiatorUid, $errorCode);
	}

	private function getEventTypeForAssignee(Sign\Item\Member $member, string $errorCode = ''): ?string
	{
		return match ($member->status)
		{
			Sign\Type\MemberStatus::STOPPED => EventData::TYPE_ON_CANCELED_BY_RESPONSIBILITY_PERSON,
			Sign\Type\MemberStatus::DONE => EventData::TYPE_ON_ASSIGNEE_DONE,
			Sign\Type\MemberStatus::WAIT => $this->getAssigneeWaitEvent($errorCode),
			default => null,
		};
	}

	/**
	 * Unlike the signer branch, other wait reasons stay eventless for the assignee: they had no event before.
	 */
	private function getAssigneeWaitEvent(string $errorCode): ?string
	{
		return Sign\Type\B2eErrorCode::isDocumentPreparationFailure($errorCode)
			? EventData::TYPE_ON_ERROR_DOCUMENT_PREPARATION_FAILED
			: null
		;
	}

	private function getEventTypeForSigner(Sign\Item\Member $member, string $initiatorUid = '', string $errorCode = ''): ?string
	{
		return match ($member->status)
		{
			Sign\Type\MemberStatus::REFUSED => EventData::TYPE_ON_CANCELED_BY_EMPLOYEE,
			Sign\Type\MemberStatus::STOPPABLE_READY,
			Sign\Type\MemberStatus::READY => EventData::TYPE_ON_SIGNED_BY_RESPONSIBILITY_PERSON,
			Sign\Type\MemberStatus::DONE => EventData::TYPE_ON_SIGNED_BY_EMPLOYEE,
			/** Wait status for delayed goskey provider errors and for document preparation failures */
			Sign\Type\MemberStatus::WAIT => $this->getSignerWaitEvent($errorCode),
			Sign\Type\MemberStatus::STOPPED => $this->getSignerStoppedEvent($member, $initiatorUid),
			default => null,
		};
	}

	private function getSignerStoppedEvent(Sign\Item\Member $member, string $initiatorUid): ?string
	{
		$initiator = $initiatorUid ? $this->memberService->getByUid($initiatorUid) : null;

		if (!$initiator || $initiator->documentId !== $member->documentId)
		{
			return null;
		}

		return match ($initiator->role)
		{
			Role::ASSIGNEE => EventData::TYPE_ON_MEMBER_STOPPED_BY_ASSIGNEE,
			Role::REVIEWER => EventData::TYPE_ON_MEMBER_STOPPED_BY_REVIEWER,
			Role::EDITOR => EventData::TYPE_ON_MEMBER_STOPPED_BY_EDITOR,
			default => null,
		};
	}

	private function getSignerWaitEvent(string $errorCode): string
	{
		if (Sign\Type\B2eErrorCode::isDocumentPreparationFailure($errorCode))
		{
			return EventData::TYPE_ON_ERROR_DOCUMENT_PREPARATION_FAILED;
		}

		return match ($errorCode)
		{
			Sign\Type\B2eErrorCode::EXPIRED => EventData::TYPE_ON_ERROR_SIGNING_EXPIRED,
			Sign\Type\B2eErrorCode::SNILS_NOT_FOUND => EventData::TYPE_ON_ERROR_SNILS_NOT_FOUND,
			default => EventData::TYPE_ON_ERROR_REQUEST_ERROR,
		};
	}

	private function getEventTypeForEditor(Sign\Item\Member $member): ?string
	{
		if (
			$member->status === Sign\Type\MemberStatus::DONE
			&& $this->isDocumentMustBeStopped($member->documentId)
		)
		{
			return null;
		}

		return match ($member->status)
		{
			Sign\Type\MemberStatus::REFUSED => EventData::TYPE_ON_CANCELED_BY_EDITOR,
			Sign\Type\MemberStatus::DONE => EventData::TYPE_ON_SIGNED_BY_EDITOR,
			default => null,
		};
	}

	private function getEventTypeForReviewer(Sign\Item\Document $document, Sign\Item\Member $member): ?string
	{
		if ($member->documentId === null)
		{
			return null;
		}

		if ($document->id === null)
		{
			return null;
		}

		if ($document->id !== $member->documentId)
		{
			return null;
		}

		if (
			$member->status === Sign\Type\MemberStatus::DONE
			&& $this->isDocumentMustBeStopped($member->documentId)
			&& !$document?->isInitiatedByEmployee()
		)
		{
			return null;
		}

		// the approval of the representative is the decision on the document, recorded by its end
		if (
			$member->status === Sign\Type\MemberStatus::DONE
			&& Sign\Service\Sign\MemberService::isProcessingRepresentativeMember($document, $member)
		)
		{
			return null;
		}

		return match ($member->status)
		{
			Sign\Type\MemberStatus::REFUSED => EventData::TYPE_ON_CANCELED_BY_REVIEWER,
			Sign\Type\MemberStatus::DONE => EventData::TYPE_ON_SIGNED_BY_REVIEWER,
			default => null,
		};
	}

	private function getInitiatorUserIdByUid(Sign\Item\Document $document, string $memberUid): ?int
	{
		$member = $this->memberService->getMemberOfDocument($document, $memberUid);
		if (!$member)
		{
			return null;
		}

		return $this->memberService->getUserIdForMember($member, $document);
	}

	private function isDocumentMustBeStopped(int $documentId): bool
	{
		return $this->memberService->countUnfinishedSigners($documentId) === 0;
	}

	private function isByEmployee(Sign\Item\Document $document): bool
	{
		return $document->initiatedByType === Sign\Type\Document\InitiatedByType::EMPLOYEE;
	}
}
