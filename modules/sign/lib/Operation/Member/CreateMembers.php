<?php

namespace Bitrix\Sign\Operation\Member;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Integration\Bitrix24\B2eTariff;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Member\Reminder;
use Bitrix\Sign\Item\MemberCollection;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\HumanResources\HcmLinkService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Type\Member\ChannelType;
use Bitrix\Sign\Type\Member\ChannelValue;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Notification\ReminderType;
use Bitrix\Sign\Type\Member\Role;

final class CreateMembers implements Contract\Operation
{
	/**
	 * @param ReminderType $reminderType frequency of reminders the signer role of the document
	 * already has: it is set for the role as a whole, so members added to that role later inherit it.
	 */
	public function __construct(
		private readonly Document $document,
		private readonly int $party,
		private readonly array $userIds,
		private readonly ReminderType $reminderType = ReminderType::NONE,
		private ?HcmLinkService $hcmLinkService = null,
		private ?MemberService $memberService = null,
		private ?MemberRepository $memberRepository = null,
		private ?AcceptedDocumentGuard $acceptedDocumentGuard = null,
	)
	{
		$this->hcmLinkService ??= Container::instance()->getHcmLinkService();
		$this->memberService ??= Container::instance()->getMemberService();
		$this->memberRepository ??= Container::instance()->getMemberRepository();
		$this->acceptedDocumentGuard ??= new AcceptedDocumentGuard();
	}

	public function launch(): Result
	{
		$prepareResult = $this->prepare();
		if (!$prepareResult->isSuccess())
		{
			return $prepareResult;
		}

		return $this->launchPrepared($prepareResult->getData()['members']);
	}

	public function prepare(): Result
	{
		if ($this->document->id === null)
		{
			throw new SystemException('Document ID must be set');
		}
		$editableResult = $this->acceptedDocumentGuard->checkEditable($this->document);
		if (!$editableResult->isSuccess())
		{
			return $editableResult;
		}

		if ($this->userIds === [])
		{
			return (new Result())->setData(['members' => new MemberCollection()]);
		}

		$memberCollection = new MemberCollection();
		foreach ($this->userIds as $userId)
		{
			$memberCollection->add(
				new \Bitrix\Sign\Item\Member(
					documentId: $this->document->id,
					party: $this->party,
					channelType: ChannelType::IDLE,
					channelValue: ChannelValue::IDLE_VALUE,
					entityType: EntityType::USER,
					entityId: $userId,
					role: Role::SIGNER,
					reminder: new Reminder(
						lastSendDate: null,
						plannedNextSendDate: null,
						type: $this->reminderType,
					),
				),
			);
		}

		if ($this->document->representativeId === null)
		{
			return (new Result())->addError(new Error('Representative ID is not set'));
		}

		$this->hcmLinkService->fillOneLinkedMembersWithEmployeeId(
			$this->document,
			$memberCollection,
			$this->document->representativeId,
		);

		return (new Result())->setData(['members' => $memberCollection]);
	}

	public function launchPrepared(MemberCollection $memberCollection): Result
	{
		if ($this->document->id === null)
		{
			throw new SystemException('Document ID must be set');
		}

		$reportedFailure = null;
		$result = $this->acceptedDocumentGuard->withDocumentLocks(
			[$this->document->id],
			function() use ($memberCollection, &$reportedFailure): Result {
				return $this->createMembers($memberCollection, $reportedFailure);
			},
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $reportedFailure ?? $result;
	}

	private function createMembers(MemberCollection $memberCollection, ?Result &$reportedFailure): Result
	{
		$tariffRestrictionCheckResult = $this->checkTariffLimitations($this->document, $memberCollection);
		if (!$tariffRestrictionCheckResult->isSuccess())
		{
			$cleanupResult = $this->memberService->cleanByDocumentId($this->document->id);
			if (!$cleanupResult->isSuccess())
			{
				return $cleanupResult;
			}

			$reportedFailure = $tariffRestrictionCheckResult;

			return new Result();
		}

		return $this->memberRepository->addMany($memberCollection);
	}

	/**
	 * @throws SystemException
	 */
	private function checkTariffLimitations(Document $document, MemberCollection $memberCollection): Result
	{
		if ($document->id === null)
		{
			throw new SystemException('Document ID must be set');
		}

		$result = new Result();

		$currentSignersCount = $this->memberRepository->countMembersByDocumentIdAndRoleAndStatus($document->id, [], Role::SIGNER);
		$uniqSignersCount = $currentSignersCount + $memberCollection->count();
		if (B2eTariff::instance()->isB2eSignersCountRestricted($uniqSignersCount))
		{
			$result->addError(B2eTariff::instance()->getSignersCountAccessError());
		}

		return $result;
	}
}
