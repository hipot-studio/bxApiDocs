<?php

namespace Bitrix\Sign\Operation\Document\Template;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Contract\Operation;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\Member;
use Bitrix\Sign\Item\MemberCollection;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Integration\HumanResources\StructureNodeService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Type\Member\EntityType;
use Bitrix\Sign\Type\Member\Role;

class SetupTemplateMembers implements Operation
{
	// The code doubles as the phrase code; the text names the role and the employee for a person only
	public const ERROR_CODE_MEMBER_WITH_ROLE_NOT_FOUND = 'SIGN_B2E_SETUP_TEMPLATE_MEMBER_WITH_ROLE_NOT_FOUND';

	private readonly MemberService $memberService;
	private readonly MemberRepository $memberRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly StructureNodeService $structureNodeService;

	public function __construct(
		private readonly Document $document,
		private readonly ?int $sendFromUserId = null,
		private readonly ?int $representativeUserId = null,
		private readonly ?MemberCollection $memberList = null,
		private readonly bool $excludeRejected = true,
		private readonly bool $hasSetupSigners = true,
	)
	{
		$this->memberService = Container::instance()->getMemberService();
		$this->memberRepository = Container::instance()->getMemberRepository();
		$this->documentRepository = Container::instance()->getDocumentRepository();
		$this->structureNodeService = Container::instance()->getHumanResourcesStructureNodeService();
	}

	public function launch(): Main\Result
	{
		$document = $this->document;
		$members = $this->getMemberList($document);
		$signerMember = $members->filter(fn (Member $member): bool => $member->role === Role::SIGNER)->getFirst();

		if ($signerMember === null && $this->hasSetupSigners)
		{
			return (new Main\Result())->addError(new Error('Signer member not found'));
		}

		if ($this->hasSetupSigners)
		{
			foreach ($members as $member)
			{
				if ($member === null)
				{
					continue;
				}

				$prepareDataResult = $this->prepareMemberData($member, $document, $signerMember);
				if (!$prepareDataResult->isSuccess())
				{
					return $prepareDataResult;
				}
			}
		}

		if ($this->representativeUserId !== null)
		{
			$document->representativeId = $this->representativeUserId;
		}

		$members = $this->applyProcessingMethod($document, $members);
		$legacyPartyCount = $this->hasSetupSigners ? $this->countParties($members) : 0;

		$partyPlanResult = Container::instance()
			->getCompanyInitiatedPartyPlanService()
			->plan($document, $members)
		;
		if (!$partyPlanResult->isSuccess())
		{
			return $partyPlanResult;
		}

		// the plan names a decision only on the branch that rebuilt the composition, so the party count
		// follows the composition that was actually written instead of asking the feature a second time
		$isCompositionPlanned = $partyPlanResult->manualFillingDecision !== null;
		$members = $partyPlanResult->members;

		$result = $this->memberService->setupB2eMembers(
			documentUid: $document->uid,
			memberCollection: $members,
			representativeId: $document->representativeId,
			skipPermissionCheck: true,
			excludeRejected: $this->excludeRejected,
		);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$document->parties = $isCompositionPlanned ? $this->countParties($members) : $legacyPartyCount;

		return $this->documentRepository->update($document);
	}

	/**
	 * The member of the company side depends on how the company processes the document: the
	 * representative reviews it in the party the assignee would have taken, or the document is
	 * accepted without a company member at all. The template keeps the assignee it was set up
	 * with, so only the document sent from it is composed anew.
	 *
	 * The representative is read from the document, so the structure role of the template is
	 * already resolved to a user here.
	 *
	 * @see \Bitrix\Sign\Service\Sign\MemberService::getProcessingRepresentative() reads the member back
	 */
	private function applyProcessingMethod(Document $document, MemberCollection $members): MemberCollection
	{
		if (
			$document->isTemplated()
			|| !$document->isInitiatedByEmployee()
			|| $document->processingMethod === ProcessingMethod::SIGN
		)
		{
			return $members;
		}

		$result = new MemberCollection();
		foreach ($members as $member)
		{
			if ($member === null)
			{
				continue;
			}

			if ($member->role !== Role::ASSIGNEE)
			{
				$result->add($member);

				continue;
			}

			if ($document->processingMethod === ProcessingMethod::REVIEW)
			{
				$result->add(
					new Member(
						documentId: $document->id,
						party: $member->party,
						entityType: EntityType::USER,
						entityId: (int)$document->representativeId,
						role: Role::REVIEWER,
					),
				);
			}
		}

		return $result;
	}

	private function countParties(MemberCollection $members): int
	{
		$parties = [];
		foreach ($members as $member)
		{
			if ($member === null)
			{
				continue;
			}

			$parties[] = $member->party;
		}

		return count(array_unique($parties));
	}

	private function getMemberList(Document $document): MemberCollection
	{
		$templateMembers = $this->memberRepository->listByDocumentIdExcludeRoles($document->id, Role::SIGNER);
		if ($document->initiatedByType === InitiatedByType::EMPLOYEE)
		{
			$templateMembers->add(
				new Member(
					party: 1,
					entityType: EntityType::USER,
					entityId: $this->sendFromUserId,
					role: Role::SIGNER,
				),
			);
		}

		if ($this->memberList === null)
		{
			return $templateMembers;
		}

		$signerList = $this->memberList->filter(fn (Member $member): bool => $member->role === Role::SIGNER);
		$isOnlySignersAdded = $this->memberList->count() === $signerList->count();

		$result = [];
		$currentParty = ($document->initiatedByType === InitiatedByType::EMPLOYEE) ? 2 : 1;
		foreach (Role::getAll() as $role)
		{
			$memberListByRole = $this->memberList->filter(fn (Member $member): bool => $member->role === $role);
			if ($memberListByRole->count() === 0 && ($isOnlySignersAdded || $role === Role::ASSIGNEE))
			{
				$memberListByRole = $templateMembers->filter(fn (Member $member): bool => $member->role === $role);
			}

			if ($memberListByRole->count() === 0)
			{
				continue;
			}

			foreach ($memberListByRole as $member)
			{
				if ($member === null)
				{
					continue;
				}

				$member->party = ($role === Role::SIGNER) ? $currentParty : $currentParty++;
			}

			$result = array_merge($result, $memberListByRole->toArray());
		}

		return new MemberCollection(...$result);
	}

	private function prepareMemberData(Member $member, Document $document, Member $firstSignerMember): Main\Result
	{
		$result = new Main\Result();
		$member->id = null;
		if ($member->entityType !== EntityType::ROLE)
		{
			return $result;
		}

		$roleId = (int)($member->role === Role::ASSIGNEE ? $document->representativeId : $member->entityId);
		if ($roleId < 1)
		{
			return $result->addError(new Error('Invalid role id'));
		}

		$userIdFromRole = $this->structureNodeService->getNearestUserIdByEmployeeUserIdAndRoleId(
			(int)$firstSignerMember->entityId,
			$roleId,
		);

		if ($userIdFromRole < 1)
		{
			$userName = $this->memberService->getUserRepresentedName($firstSignerMember->entityId);
			return $result->addError(new Error(
				Loc::getMessage(
					self::ERROR_CODE_MEMBER_WITH_ROLE_NOT_FOUND,
					[
						'#ROLE#' => mb_strtolower((string)$this->structureNodeService->getRoleTitleById($roleId)),
						'#NAME#' => trim($userName),
					]
				) ?? '',
				self::ERROR_CODE_MEMBER_WITH_ROLE_NOT_FOUND,
			));
		}

		if ($member->role === Role::ASSIGNEE)
		{
			$document->representativeId = $userIdFromRole;
		}
		else
		{
			$member->entityId = $userIdFromRole;
		}

		$member->entityType = $member->role === Role::ASSIGNEE ? EntityType::COMPANY : EntityType::USER;

		return $result;
	}
}
