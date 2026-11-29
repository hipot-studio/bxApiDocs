<?php

namespace Bitrix\Sign\Operation\Member;

use Bitrix\HumanResources\Contract\Service\NodeMemberService;
use Bitrix\HumanResources\Item\Collection\NodeMemberCollection;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\Sign\Repository\MemberNodeRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\Sign\Wizard\AcceptedDocumentGuard;
use Bitrix\Sign\Service\SignersListService;
use Bitrix\Sign\Type;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Main;
use Bitrix\Sign\Type\Member\Notification\ReminderType;
use Bitrix\Sign\Type\Member\Role;

/**
 * @see GetMembersFromUserPartyEntities
 */
final class SyncDepartmentsPage implements Contract\Operation
{
	private const DEPT_SYNC_PAGE_SIZE = 500;

	private readonly MemberService $memberService;
	private readonly MemberNodeRepository $memberNodeRepository;
	private readonly MemberRepository $memberRepository;
	private readonly SignersListService $signersListService;
	private readonly AcceptedDocumentGuard $acceptedDocumentGuard;

	public function __construct(
		private readonly Item\Document $document,
		private readonly int $party,
		private readonly NodeMemberService $hrNodeMemberService,
		private readonly bool $excludeRejectedSigners = true,
		?MemberService $memberService = null,
		?MemberNodeRepository $memberNodeRepository = null,
		?MemberRepository $memberRepository = null,
		?SignersListService $signersListService = null,
		?AcceptedDocumentGuard $acceptedDocumentGuard = null,
	)
	{
		$this->memberService = $memberService ?? Container::instance()->getMemberService();
		$this->memberNodeRepository = $memberNodeRepository ?? Container::instance()->getMemberNodeRepository();
		$this->memberRepository = $memberRepository ?? Container::instance()->getMemberRepository();
		$this->signersListService = $signersListService ?? Container::instance()->getSignersListService();
		$this->acceptedDocumentGuard = $acceptedDocumentGuard ?? new AcceptedDocumentGuard();
	}

	public function launch(): Main\Result
	{
		if ($this->document->id === null)
		{
			return (new Main\Result())->addError(new Main\Error('Document ID must be set'));
		}
		$editableResult = $this->acceptedDocumentGuard->checkEditable($this->document);
		if (!$editableResult->isSuccess())
		{
			return $editableResult;
		}

		return $this->syncPage();
	}

	private function syncPage(): Main\Result
	{
		if (!Type\DocumentScenario::isB2EScenario($this->document->scenario))
		{
			return (new Main\Result())->addError(
				new Main\Error('Wrong document scenario'),
			);
		}

		$signerReminderType = $this->getSavedSignerReminderType();

		$syncedEmployees = 0;
		while ($syncedEmployees < self::DEPT_SYNC_PAGE_SIZE)
		{
			$syncNode = $this->getDepartmentForSync();

			if ($syncNode === null)
			{
				return (new Main\Result())->setData(['syncFinished' => true]);
			}

			$offset = $syncNode->page * self::DEPT_SYNC_PAGE_SIZE;
			$employees = $this->hrNodeMemberService->getPagedEmployees(
				nodeId: $syncNode->nodeId,
				withAllChildNodes: !$syncNode->isFlat,
				offset: $offset,
				limit: self::DEPT_SYNC_PAGE_SIZE,
			);

			if ($this->excludeRejectedSigners)
			{
				$rejectedUsers = $this->signersListService->listRejectedSigners();
				foreach ($employees as $employee)
				{
					if (in_array($employee->entityId, $rejectedUsers->getUserIds(), true))
					{
						$employees->remove($employee);
					}
				}
			}

			$fetchedEmployeesCount = $employees->count();
			$syncedEmployees += $fetchedEmployeesCount;
			$pageUniqueUserIds = $this->getUniqUserIdsFromNodeMemberCollection($employees);
			$createMembers = new CreateMembers(
				$this->document,
				$this->party,
				$pageUniqueUserIds,
				$signerReminderType,
			);
			$prepareMembersResult = $createMembers->prepare();
			if (!$prepareMembersResult->isSuccess())
			{
				return $prepareMembersResult;
			}
			$reportedFailure = null;
			$applyResult = $this->acceptedDocumentGuard->withDocumentLocks(
				[$this->document->id],
				function() use (
					$syncNode,
					$employees,
					$createMembers,
					$prepareMembersResult,
					&$reportedFailure,
				): Main\Result {
					return $this->applyPage(
						$syncNode,
						$employees,
						$createMembers,
						$prepareMembersResult->getData()['members'],
						$reportedFailure,
					);
				},
			);
			if (!$applyResult->isSuccess())
			{
				return $applyResult;
			}
			if ($reportedFailure !== null)
			{
				return $reportedFailure;
			}
		}

		return (new Main\Result())->setData(['syncFinished' => false]);
	}

	private function applyPage(
		Item\Hr\NodeSync $syncNode,
		NodeMemberCollection $employees,
		CreateMembers $createMembers,
		Item\MemberCollection $preparedMembers,
		?Main\Result &$reportedFailure,
	): Main\Result
	{
		$currentSyncNode = $this->getDepartmentForSync();
		if (
			$currentSyncNode === null
			|| $currentSyncNode->id !== $syncNode->id
			|| $currentSyncNode->page !== $syncNode->page
		)
		{
			return (new Main\Result())->addError(new Main\Error('Department synchronization state changed'));
		}

		$fetchedEmployeesCount = $employees->count();

			if ($fetchedEmployeesCount === 0)
			{
				$updateResult = $this->memberNodeRepository->updateSyncStatus(
					$syncNode->createUpdated(Type\Hr\NodeSyncStatus::Done, $syncNode->page),
				);

				if (!$updateResult->isSuccess())
				{
					return $updateResult;
				}

				return new Main\Result();
			}

			// start sync
			$syncNode = $syncNode->createUpdated(Type\Hr\NodeSyncStatus::Sync, $syncNode->page);
			$updateResult = $this->memberNodeRepository->updateSyncStatus($syncNode);

			if (!$updateResult->isSuccess())
			{
				return $updateResult;
			}

			// create a list of uniq userIds obtained from the department hierarchy
			$pageUniqueUserIds = $this->getUniqUserIdsFromNodeMemberCollection($employees);

			// separate into new and existing users
			$existingMembers = $this->memberNodeRepository->getSignerMembersByUsers($this->document->id, $pageUniqueUserIds);
			$usersToMember = (new Item\Hr\UsersToMembersMap())->addCollection($existingMembers);
			$existingUsers = array_keys($usersToMember->toArray());
			$newUniqUsersForDocument = array_diff($pageUniqueUserIds, $existingUsers);

			// HR API returns users along with nested departments, but we create links with the department selected in the UI
			// exclude member-node pairs that already have a mapping with selected department
			$nodeRelations = $this->memberNodeRepository->getRelationsByDocumentIdAndNodeSyncId($this->document->id, $syncNode->id);
			$alreadyMappedUsers = $nodeRelations->getUserIds();
			$usersForMapping = array_diff($pageUniqueUserIds, $alreadyMappedUsers);

			// create new Members
			$newMembersToCreate = $preparedMembers->filter(
				static fn(Item\Member $member): bool => in_array(
					$member->entityId,
					$newUniqUsersForDocument,
					true,
				),
			);
			$addResult = $createMembers->launchPrepared($newMembersToCreate);
			if (!$addResult->isSuccess())
			{
				return $this->cleanCompositionAndReport($addResult, $reportedFailure);
			}

			// fetch id's for created members and feed them to the map
			$newMembers = $this->memberNodeRepository->getSignerMembersByUsers($this->document->id, $newUniqUsersForDocument);
			$usersToMember->addCollection($newMembers);

			// create relations
			$addResult = $this->createMemberNodeRelations($syncNode->id, $usersForMapping, $usersToMember);
			if (!$addResult->isSuccess())
			{
				return $this->cleanCompositionAndReport($addResult, $reportedFailure);
			}

			// update current page
			$syncNode = $syncNode->createUpdated(Type\Hr\NodeSyncStatus::Sync, $syncNode->page + 1);
			$updateResult = $this->memberNodeRepository->updateSyncStatus($syncNode);
			if (!$updateResult->isSuccess())
			{
				return $this->cleanCompositionAndReport($updateResult, $reportedFailure);
			}

		return new Main\Result();
	}

	private function cleanCompositionAndReport(
		Main\Result $failure,
		?Main\Result &$reportedFailure,
	): Main\Result
	{
		$cleanupResult = $this->memberService->cleanByDocumentId($this->document->id);
		if (!$cleanupResult->isSuccess())
		{
			return $cleanupResult;
		}

		$reportedFailure = $failure;

		return new Main\Result();
	}

	/**
	 * Employees of the departments become members of the signer role, and the frequency of reminders
	 * is set for that role as a whole: a document that already has one (a copy of a template) must not
	 * get members without it. Read once per launch — the loop below walks the pages of every
	 * department of the document.
	 *
	 * A document whose signers are only departments has no member of that role left to read it from:
	 * the parties step deletes the members and creates none for a department. The frequency of a copy
	 * is then taken from the document it was copied from. Only a template is asked that question —
	 * copying has to keep what the source carries, while sending a document starts from the defaults.
	 */
	private function getSavedSignerReminderType(): ReminderType
	{
		$reminderType = $this->getSignerReminderTypeOfDocument($this->document->id);
		if ($reminderType !== null)
		{
			return $reminderType;
		}

		if (!$this->document->isTemplated() || $this->document->createdFromDocumentId === null)
		{
			return ReminderType::NONE;
		}

		return $this->getSignerReminderTypeOfDocument($this->document->createdFromDocumentId) ?? ReminderType::NONE;
	}

	private function getSignerReminderTypeOfDocument(int $documentId): ?ReminderType
	{
		$reminderTypes = $this->memberRepository->listReminderTypesByDocumentIdIndexedByRole($documentId);

		return $reminderTypes[Role::SIGNER] ?? null;
	}

	private function getDepartmentForSync(): ?Item\Hr\NodeSync
	{
		$current = $this->memberNodeRepository->getNodeForSync(
			$this->document->id,
			Type\Hr\NodeSyncStatus::Sync,
		);

		if ($current)
		{
			return $current;
		}

		$next = $this->memberNodeRepository->getNodeForSync(
			$this->document->id,
			Type\Hr\NodeSyncStatus::Waiting,
		);

		if ($next)
		{
			return $next;
		}

		return null;
	}

	/**
	 * @param int $nodeId
	 * @param int[] $userIds
	 * @param Item\Hr\UsersToMembersMap $userMember
	 *
	 * @return Main\Result
	 */
	private function createMemberNodeRelations(int $nodeSyncId, array $userIds, Item\Hr\UsersToMembersMap $userMember): Main\Result
	{
		// prepare relations for department members
		$memberRelations = new Item\Hr\MemberNodeCollection();
		foreach ($userIds as $userId)
		{
			$memberId = $userMember->getMemberId($userId);

			if ($memberId === null)
			{
				return (new Main\Result())->addError(
					new Main\Error('Department synchronization error: member not found by userId'),
				);
			}

			$memberRelations->add(
				new Item\Hr\MemberNode(
					documentId: $this->document->id,
					memberId: $memberId,
					nodeSyncId: $nodeSyncId,
					userId: $userId,
				),
			);
		}

		// create relations
		return $this->memberNodeRepository->addRelationMultiple($memberRelations);
	}

	/**
	 * @return int[]
	 */
	private function getUniqUserIdsFromNodeMemberCollection(NodeMemberCollection $employees): array
	{
		$pageUniqueUserIds = [];
		/** @var NodeMember $employee */
		foreach ($employees as $employee)
		{
			$pageUniqueUserIds[$employee->entityId] = true;
		}

		return array_keys($pageUniqueUserIds);
	}
}
