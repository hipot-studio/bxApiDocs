<?php

namespace Bitrix\Sign\Service\B2e\MyDocumentsGrid;

use Bitrix\Sign\Access\DocumentAnnulPermission;
use Bitrix\Sign\FeatureResolver;
use Bitrix\Sign\Item\HandOut\IssuedRecordFeedPosition;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridFilter;
use Bitrix\Sign\Item\Member;
use Bitrix\Sign\Item\Document;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\MemberStatus;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Item\MemberCollection;
use Bitrix\Sign\Item\DocumentCollection;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\HandOut\IssuedRecordRepository;
use Bitrix\Sign\Repository\MyDocumentsGrid\FeedRepository;
use Bitrix\Sign\Service\HandOut\ServiceDocumentService;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Service\Sign\DocumentService;
use Bitrix\Sign\Item\MyDocumentsGrid\Row;
use Bitrix\Sign\Item\MyDocumentsGrid\Grid;
use Bitrix\Sign\Item\MyDocumentsGrid\HandedOutRow;
use Bitrix\Sign\Item\MyDocumentsGrid\MemberFeedPosition;
use Bitrix\Sign\Item\MyDocumentsGrid\MyDocumentsFilter;
use Bitrix\Sign\Item\MyDocumentsGrid\RowCollection;
use Bitrix\Sign\Item\MyDocumentsGrid\RowFiles;
use Bitrix\Sign\Type\MyDocumentsGrid\ActorRole;
use Bitrix\Sign\Type\MyDocumentsGrid\FilterStatus;

class DataService
{
	private const NO_FILTER_CACHE_KEY = 'no-filter';
	private const HANDED_OUT_CACHE_KEY = 'handed-out';

	private readonly MemberRepository $memberRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly MemberService $memberService;
	private readonly DocumentService $documentService;
	private readonly ActionStatusService $actionStatusService;
	private readonly UserService $userService;
	private readonly SignedFileService $signedFileService;
	private readonly HandedOutDataService $handedOutDataService;
	private readonly FeedRepository $feedRepository;

	/**
	 * Memoizes {@see self::getKedoTotalCount()} and {@see self::getHandedOutTotalCount()} within the
	 * lifetime of this instance. The instance outlives a single hit in the service locator, so the memory
	 * has to be reset explicitly - {@see self::resetTotalCountCache()} - by any code path that changes
	 * member rows and then reads the count in the same hit.
	 *
	 * User id is the outer key rather than part of a flat one so that dropping a single user costs
	 * one unset: the counter fan-out resets and then reads once per member, and on a document with
	 * thousands of signers a scan of the whole map per member would be quadratic.
	 *
	 * @var array<int, array<string, int>>
	 */
	private array $totalCountCache = [];

	public function __construct(
		?HandedOutDataService $handedOutDataService = null,
		?FeedRepository $feedRepository = null,
	)
	{
		$this->memberRepository = Container::instance()->getMemberRepository();
		$this->documentRepository = Container::instance()->getDocumentRepository();
		$this->memberService = Container::instance()->getMemberService();
		$this->documentService = Container::instance()->getDocumentService();
		$this->actionStatusService = Container::instance()->getActionStatusService();
		$this->userService = Container::instance()->getUserService();
		$this->signedFileService = Container::instance()->getMyDocumentsGridSignedFileService();
		$this->handedOutDataService = $handedOutDataService
			?? Container::instance()->getMyDocumentsGridHandedOutDataService()
		;
		$this->feedRepository = $feedRepository
			?? new FeedRepository($this->memberRepository, new IssuedRecordRepository())
		;
	}

	/**
	 * @param bool $statuslessFilterCoversHandedOut whether a filter naming no status reaches the handed-out
	 *                                              documents too; only a caller rendering such rows asks for it.
	 *                                              No filter at all and the "handed out" status reach them anyway.
	 */
	public function getGridData(
		int $limit,
		int $offset,
		int $userId,
		?MyDocumentsFilter $filter = null,
		bool $statuslessFilterCoversHandedOut = false,
	): Grid
	{
		if ($limit < 1 || $offset < 0 || $userId < 1)
		{
			return new Grid(new RowCollection(), 0, []);
		}

		$handedOutFilter = $this->makeHandedOutFilter($filter, $statuslessFilterCoversHandedOut);
		if (!$this->readsKedo($filter))
		{
			return $handedOutFilter === null
				? new Grid(new RowCollection(), 0, [])
				: $this->getHandedOutGridData($limit, $offset, $userId, $handedOutFilter)
			;
		}

		$kedoFilter = $filter?->withoutStatus(FilterStatus::HANDED_OUT);
		if ($handedOutFilter === null)
		{
			return $this->getKedoGridData($limit, $offset, $userId, $kedoFilter);
		}

		return $this->getMergedGridData($limit, $offset, $userId, $kedoFilter, $handedOutFilter);
	}

	/**
	 * The statuses of the filter are joined by OR: the KEDO part is read unless "handed out" is the only
	 * status asked for.
	 */
	private function readsKedo(?MyDocumentsFilter $filter): bool
	{
		if ($filter === null || !$filter->containsHandedOut())
		{
			return true;
		}

		return count($filter->withoutStatus(FilterStatus::HANDED_OUT)->statuses) > 0;
	}

	/**
	 * The conditions the handed-out part is read with, or null when the filter leaves no handed-out
	 * document in the grid: another status is asked for without "handed out", or a field is set that a
	 * handed-out document has no value for.
	 */
	private function makeHandedOutFilter(
		?MyDocumentsFilter $filter,
		bool $statuslessFilterCoversHandedOut,
	): ?IssuedRecordGridFilter
	{
		if ($filter === null)
		{
			return new IssuedRecordGridFilter();
		}

		$reachesHandedOut = $filter->containsHandedOut()
			|| ($statuslessFilterCoversHandedOut && $filter->statuses === [])
		;
		if (!$reachesHandedOut || $filter->hasFieldsUndefinedForHandedOut())
		{
			return null;
		}

		return new IssuedRecordGridFilter(
			text: $filter->text,
			dateIssuedFrom: $filter->dateModifyFrom,
			dateIssuedTo: $filter->dateModifyTo,
			issuedByIds: $filter->initiators,
			representativeIds: $filter->assignees,
			companyIds: $filter->companies,
		);
	}

	private function getKedoGridData(
		int $limit,
		int $offset,
		int $userId,
		?MyDocumentsFilter $filter = null,
		?MemberCollection $members = null,
		?int $totalCount = null,
	): Grid
	{
		$userIds = [];
		$rows = new RowCollection();
		// Resolve the annul owner scope once per grid render and reuse per row,
		// but only when the feature is on; otherwise canAnnul stays the DTO
		// default (false) and no permission/department queries are issued.
		$annulPermission = FeatureResolver::instance()->released('kedoDocumentAnnul')
			? DocumentAnnulPermission::forUser($userId)
			: null
		;
		$members ??= $this->getMembersForCurrentUser(
			$userId,
			$limit,
			$offset,
			$filter,
		);
		$documents = $this->getDocuments($members);
		$secondSideMembersMap = $this->getSecondSideMembersForEmployeeMap($members, $documents, $userId);
		$fromEmployeeRoleMembersMap = $this->getFromEmployeeRoleMembersMap(
			$members,
			$documents,
			$secondSideMembersMap,
			$userId,
		);
		$signedFiles = $this->signedFileService->listByMemberIds(
			$this->collectSignedFileMemberIds($members, $secondSideMembersMap, $fromEmployeeRoleMembersMap),
		);
		$userPresentations = $this->loadUserPresentations(
			$this->collectPageUserIds($members, $documents, $secondSideMembersMap, $userId),
		);
		$documentIdsWithSuccessfulSigners = $this->loadDocumentIdsWithSuccessfulSigners($members, $documents);
		$decisionDueDocumentIds = $this->loadDocumentIdsWithProcessingDecisionDue($documents);

		foreach ($members as $myMemberInProcess)
		{
			$document = $documents->getById((int)$myMemberInProcess->documentId);
			if (!$document)
			{
				continue;
			}

			$member = $this->resolveDisplayedMember($myMemberInProcess, $document, $secondSideMembersMap, $userId);

			if ($document->isInitiatedByEmployee() && DocumentStatus::isFinalByDocument($document))
			{
				$rowFiles = $this->getFromEmployeeFileLink(
					$document,
					$myMemberInProcess,
					$member,
					$signedFiles,
					$fromEmployeeRoleMembersMap,
				);
			}
			else
			{
				$relevantMember = !$document->isInitiatedByEmployee() || $document->status === DocumentStatus::DONE
					? $member
					: $myMemberInProcess
				;
				$rowFiles = $this->getFileData($relevantMember, $signedFiles);
			}

			$dateSend = $member->dateSend ?? $myMemberInProcess->dateSend;
			$initiatorData = $this->buildMemberData(
				$document,
				$member,
				$userId,
				$userPresentations,
				true,
			);

			$memberData = $this->buildMemberData($document, $member, $userId, $userPresentations);
			if ($this->isDocumentStoppedForEmployee($myMemberInProcess, $document))
			{
				$stoppedUserPresentation = $this->getUserPresentation($userPresentations, $document->stoppedById);
				$memberData = new \Bitrix\Sign\Item\MyDocumentsGrid\Member(
					isCurrentUser: $document->stoppedById === $userId,
					isStopped: true,
					userId: $document->stoppedById,
					fullName: $stoppedUserPresentation['fullName'],
					icon: $stoppedUserPresentation['icon'],
				);
			}

			if (!in_array($memberData->userId, $userIds, true))
			{
				$userIds[] = $memberData->userId;
			}

			if (!in_array($initiatorData->userId, $userIds, true))
			{
				$userIds[] = $initiatorData->userId;
			}

			$isDocumentHasSuccessfulSigners = $document->status === DocumentStatus::STOPPED
				? isset($documentIdsWithSuccessfulSigners[$document->id])
				: null
			;
			$rowDocument = new \Bitrix\Sign\Item\MyDocumentsGrid\Document(
				$document->id,
				$this->documentService->getComposedTitleByDocument($document),
				$document->providerCode,
				$this->getSignDate($myMemberInProcess, $document),
				$dateSend,
				$this->getEditDate($myMemberInProcess),
				$this->getApprovedDate($myMemberInProcess),
				$this->getCancelledDate($myMemberInProcess, $document),
				$document->status,
				$initiatorData,
				$document->initiatedByType,
				$document->stoppedById,
				$isDocumentHasSuccessfulSigners,
				isAnnulled: $myMemberInProcess->annulled,
				canAnnul: $annulPermission?->canAnnulDocumentOwnedBy($document->createdById) ?? false,
				processingMethod: $document->processingMethod,
				cancelReason: $document->cancelReason,
				uid: $document->uid,
				isMyProcessingDecision: $this->isProcessingDecisionOf($myMemberInProcess, $document),
				isProcessingDecisionDue: isset($decisionDueDocumentIds[$document->id]),
			);

			$rows->add(
				new Row(
					$myMemberInProcess->id,
					$rowDocument,
					new \Bitrix\Sign\Item\MyDocumentsGrid\MemberCollection(...[$memberData]),
					$this->buildMemberData(
						$document,
						$myMemberInProcess,
						$userId,
						$userPresentations,
					),
					$rowFiles,
					$this->actionStatusService->getActionStatus(
						$document,
						$myMemberInProcess,
						$userId,
					),
				)
			);
		}

		return new Grid(
			$rows,
			$totalCount ?? $this->getKedoTotalCount($userId, $filter),
			$userIds,
		);
	}

	private function getHandedOutGridData(
		int $limit,
		int $offset,
		int $userId,
		IssuedRecordGridFilter $filter,
	): Grid
	{
		$page = $this->handedOutDataService->listCandidates($userId, $limit, $offset, false, $filter);
		$rows = $this->handedOutDataService->loadRows($userId, $page->records);

		return new Grid(
			$rows,
			$this->getHandedOutTotalCount($userId, $filter),
			$this->collectHandedOutUserIds($rows),
		);
	}

	/**
	 * The database merges both sources and cuts the page out of the merge
	 * ({@see FeedRepository::listPage()}), so the page comes back as the keys of its own rows only, and the
	 * full rows - snapshots and links included - are read for them alone.
	 */
	private function getMergedGridData(
		int $limit,
		int $offset,
		int $userId,
		?MyDocumentsFilter $kedoFilter,
		IssuedRecordGridFilter $handedOutFilter,
	): Grid
	{
		$positions = $this->feedRepository->listPage(
			$userId,
			$limit,
			$offset,
			$kedoFilter,
			$handedOutFilter,
			ServiceDocumentService::getConfiguredStatuses(),
		);

		$selectedMemberIds = [];
		$selectedHandedOutPositions = [];
		foreach ($positions as $position)
		{
			if ($position instanceof MemberFeedPosition)
			{
				$selectedMemberIds[] = $position->memberId;
			}
			else
			{
				$selectedHandedOutPositions[] = $position;
			}
		}

		$kedoGrid = $selectedMemberIds === []
			? new Grid(new RowCollection(), 0, [])
			: $this->getKedoGridData(
				count($selectedMemberIds),
				0,
				$userId,
				null,
				$this->memberRepository->listByIds($selectedMemberIds),
				0,
			)
		;
		$handedOutRows = $selectedHandedOutPositions === []
			? new RowCollection()
			: $this->handedOutDataService->loadRowsByFeedPositions($userId, $selectedHandedOutPositions)
		;
		$rowsByGridId = [];
		foreach ([...$kedoGrid->rows->toArray(), ...$handedOutRows->toArray()] as $row)
		{
			$rowsByGridId[$row->getGridId()] = $row;
		}

		$rows = new RowCollection();
		foreach ($positions as $position)
		{
			$row = $rowsByGridId[$this->getFeedPositionGridId($position)] ?? null;
			if ($row !== null)
			{
				$rows->add($row);
			}
		}

		return new Grid(
			$rows,
			$this->getKedoTotalCount($userId, $kedoFilter) + $this->getHandedOutTotalCount($userId, $handedOutFilter),
			array_values(array_unique([
				...$kedoGrid->userIds,
				...$this->collectHandedOutUserIds($handedOutRows),
			])),
		);
	}

	private function getFeedPositionGridId(MemberFeedPosition|IssuedRecordFeedPosition $position): string
	{
		return $position instanceof MemberFeedPosition
			? (string)$position->memberId
			: "hand-out:{$position->operationId}:{$position->documentId}"
		;
	}

	/**
	 * @return list<int>
	 */
	private function collectHandedOutUserIds(RowCollection $rows): array
	{
		$userIds = [];
		foreach ($rows as $row)
		{
			if (!$row instanceof HandedOutRow)
			{
				continue;
			}

			$userIds[$row->issuer->userId] = $row->issuer->userId;
			$userIds[$row->recipient->userId] = $row->recipient->userId;
		}

		return array_values($userIds);
	}

	/**
	 * @param array<int, RowFiles> $signedFiles
	 */
	private function getFileData(?Member $member, array $signedFiles): RowFiles
	{
		if ($member?->id === null)
		{
			return new RowFiles();
		}

		return $signedFiles[$member->id] ?? new RowFiles();
	}

	/**
	 * @psalm-param array<int, array<int, Member>> $secondSideMembersMap
	 * @psalm-param array<int, array<string, Member>> $fromEmployeeRoleMembersMap
	 * @return list<int>
	 */
	private function collectSignedFileMemberIds(
		MemberCollection $members,
		array $secondSideMembersMap,
		array $fromEmployeeRoleMembersMap,
	): array
	{
		$memberIds = [];
		foreach ($members as $member)
		{
			if ($member->id !== null)
			{
				$memberIds[$member->id] = $member->id;
			}
		}

		foreach ($secondSideMembersMap as $secondSideMembers)
		{
			foreach ($secondSideMembers as $secondSideMember)
			{
				if ($secondSideMember->id !== null)
				{
					$memberIds[$secondSideMember->id] = $secondSideMember->id;
				}
			}
		}

		foreach ($fromEmployeeRoleMembersMap as $roleMembers)
		{
			foreach ($roleMembers as $roleMember)
			{
				if ($roleMember->id !== null)
				{
					$memberIds[$roleMember->id] = $roleMember->id;
				}
			}
		}

		return array_values($memberIds);
	}

	/**
	 * @psalm-param array<int, array<int, Member>> $secondSideMembersMap
	 */
	private function resolveDisplayedMember(
		Member $myMemberInProcess,
		Document $document,
		array $secondSideMembersMap,
		int $userId,
	): Member
	{
		if ($this->isSecondSideMemberForEmployee($myMemberInProcess, $document, $userId))
		{
			$secondSideMember = $secondSideMembersMap[$document->id] ?? null;
			if ($secondSideMember != null)
			{
				return $secondSideMember[0];
			}
		}

		return $myMemberInProcess;
	}

	/**
	 * Collects every user shown on the page, so that they are read in a single query.
	 *
	 * @psalm-param array<int, array<int, Member>> $secondSideMembersMap
	 * @return list<int>
	 */
	private function collectPageUserIds(
		MemberCollection $members,
		DocumentCollection $documents,
		array $secondSideMembersMap,
		int $userId,
	): array
	{
		$userIds = [];
		foreach ($members as $myMemberInProcess)
		{
			$document = $documents->getById((int)$myMemberInProcess->documentId);
			if (!$document)
			{
				continue;
			}

			$member = $this->resolveDisplayedMember($myMemberInProcess, $document, $secondSideMembersMap, $userId);
			$rowUserIds = [
				$document->createdById,
				$this->memberService->getUserIdForMember($member, $document),
				$this->memberService->getUserIdForMember($myMemberInProcess, $document),
			];
			if ($this->isDocumentStoppedForEmployee($myMemberInProcess, $document))
			{
				$rowUserIds[] = $document->stoppedById;
			}

			foreach ($rowUserIds as $rowUserId)
			{
				if ($rowUserId !== null && $rowUserId > 0)
				{
					$userIds[$rowUserId] = $rowUserId;
				}
			}
		}

		return array_values($userIds);
	}

	/**
	 * Reads in a single query which stopped documents of the page already have a successful signer.
	 *
	 * @return array<int, true> set of document ids, keyed for lookup by row
	 */
	private function loadDocumentIdsWithSuccessfulSigners(
		MemberCollection $members,
		DocumentCollection $documents,
	): array
	{
		$documentIds = [];
		foreach ($members as $member)
		{
			$document = $documents->getById((int)$member->documentId);
			if ($document?->status === DocumentStatus::STOPPED)
			{
				$documentIds[$document->id] = $document->id;
			}
		}

		return array_fill_keys(
			$this->memberService->listDocumentIdsWithSuccessfulSigners(array_values($documentIds)),
			true,
		);
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, array{fullName: string, icon: ?string}>
	 */
	private function loadUserPresentations(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		$presentations = [];
		foreach ($this->userService->listByIds($userIds) as $user)
		{
			if ($user->id === null)
			{
				continue;
			}

			$presentations[$user->id] = [
				'fullName' => $this->userService->getUserName($user),
				'icon' => $this->userService->getUserAvatar($user),
			];
		}

		return $presentations;
	}

	/**
	 * @param array<int, array{fullName: string, icon: ?string}> $userPresentations
	 * @return array{fullName: string, icon: ?string}
	 */
	private function getUserPresentation(array $userPresentations, ?int $userId): array
	{
		$presentation = $userId === null ? null : ($userPresentations[$userId] ?? null);

		return $presentation ?? ['fullName' => '', 'icon' => ''];
	}

	/**
	 * @param array<int, array{fullName: string, icon: ?string}> $userPresentations
	 */
	private function buildMemberData(
		Document $document,
		Member $member,
		int $currentUserId,
		array $userPresentations,
		bool $isInitiator = false,
	): ?\Bitrix\Sign\Item\MyDocumentsGrid\Member
	{
		$userIdForMember = $this->memberService->getUserIdForMember($member, $document);
		$shownUserId = $isInitiator ? $document->createdById : $userIdForMember;
		$presentation = $this->getUserPresentation($userPresentations, $shownUserId);
		$isCurrentUser = $userIdForMember === $currentUserId;

		return new \Bitrix\Sign\Item\MyDocumentsGrid\Member(
			isCurrentUser: $isCurrentUser,
			isStopped: $isInitiator ? null : false,
			userId: $shownUserId,
			fullName: $presentation['fullName'],
			icon: $presentation['icon'],
			id: $isInitiator ? null : $member->id,
			role: $isInitiator ? 'initiator' : $member->role,
			status: $isInitiator ? null : $member->status,
		);
	}

	private function getMembersForCurrentUser(
		int $userId,
		int $limit = 10,
		int $offset = 10,
		?MyDocumentsFilter $filter = null,
	): MemberCollection
	{
		// the grid reads its total through getKedoTotalCount(), never through getQueryTotal()
		return $this->memberRepository->listB2eMembersForMyDocumentsGrid(
			$userId,
			$limit,
			$offset,
			$filter,
			countTotal: false,
		);
	}

	/**
	 * @param bool $statuslessFilterCoversHandedOut {@see self::getGridData()}
	 */
	public function getTotalCountMembers(
		int $userId,
		?MyDocumentsFilter $filter = null,
		bool $statuslessFilterCoversHandedOut = false,
	): int
	{
		$handedOutFilter = $this->makeHandedOutFilter($filter, $statuslessFilterCoversHandedOut);
		$totalCount = $handedOutFilter === null ? 0 : $this->getHandedOutTotalCount($userId, $handedOutFilter);
		if ($this->readsKedo($filter))
		{
			$totalCount += $this->getKedoTotalCount($userId, $filter?->withoutStatus(FilterStatus::HANDED_OUT));
		}

		return $totalCount;
	}

	private function getKedoTotalCount(
		int $userId,
		?MyDocumentsFilter $filter = null,
	): int
	{
		$cacheKey = $this->buildTotalCountCacheKey($filter);
		if (array_key_exists($cacheKey, $this->totalCountCache[$userId] ?? []))
		{
			return $this->totalCountCache[$userId][$cacheKey];
		}

		$count = $this->memberRepository->getTotalMemberCollectionCountWithNotWaitStatus($userId, $filter);
		$this->totalCountCache[$userId][$cacheKey] = $count;

		return $count;
	}

	private function getHandedOutTotalCount(int $userId, IssuedRecordGridFilter $filter): int
	{
		$cacheKey = self::HANDED_OUT_CACHE_KEY . $filter->getCacheKey();
		if (array_key_exists($cacheKey, $this->totalCountCache[$userId] ?? []))
		{
			return $this->totalCountCache[$userId][$cacheKey];
		}

		$count = $this->handedOutDataService->countCandidates($userId, $filter);
		$this->totalCountCache[$userId][$cacheKey] = $count;

		return $count;
	}

	/**
	 * Drops the memoized totals of one user, or of every user
	 * when `$userId` is omitted. Safe to call even when nothing is memoized yet.
	 */
	public function resetTotalCountCache(?int $userId = null): void
	{
		if ($userId === null)
		{
			$this->totalCountCache = [];

			return;
		}

		unset($this->totalCountCache[$userId]);
	}

	/**
	 * "No filter at all" gets a marker of its own instead of the empty string: a filter key is always
	 * a JSON object, so it can never be confused with this marker or with the handed-out one.
	 */
	private function buildTotalCountCacheKey(?MyDocumentsFilter $filter): string
	{
		return $filter?->getCacheKey() ?? self::NO_FILTER_CACHE_KEY;
	}

	private function getDocuments(MemberCollection $members): DocumentCollection
	{
		$documentIds = [];
		foreach ($members as $member)
		{
			$documentIds[$member->documentId] = $member->documentId;
		}

		if (empty($documentIds))
		{
			return new DocumentCollection();
		}

		return $this->documentRepository->listByIds($documentIds);
	}

	/**
	 * @psalm-return array<int, array<int, Member>>
	 */
	private function getSecondSideMembersForEmployeeMap(
		MemberCollection $membersForCurrentUser,
		DocumentCollection $documents,
		int $userId,
	): array
	{
		$memberIds = [];
		$documentIds = [];

		foreach ($membersForCurrentUser as $member)
		{
			$document = $documents->getById((int)$member->documentId);
			if (!$document)
			{
				continue;
			}

			if ($this->isSecondSideMemberForEmployee($member, $document, $userId))
			{
				$documentIds[] = $document->id;
				$memberIds[] = $member->id;
			}
		}

		if ($documentIds === [])
		{
			return [];
		}

		$secondSideMembers = $this->memberRepository->getSecondSideMembersForMyDocumentsGrid(
			$documentIds,
			$memberIds
		);

		$secondSideMembersMap = [];
		foreach ($secondSideMembers as $member)
		{
			$documentId = $member->documentId;
			$secondSideMembersMap[$documentId][] = $member;
		}

		return $secondSideMembersMap;
	}

	public function isSignedExists(int $userId): bool
	{
		return $this->memberRepository->isAnyMyDocumentsGridInSignedStatus($userId);
	}

	public function isInProgressExists(int $userId): bool
	{
		return $this->memberRepository->isAnyMyDocumentsGridInProgressStatus($userId);
	}

	public function getTotalCountNeedAction(int $userId): int
	{
		$filter = new MyDocumentsFilter(
			statuses: [FilterStatus::NEED_ACTION],
		);

		return $this->getTotalCountMembers($userId, $filter);
	}

	public function getCountNeedActionForSentDocumentsByEmployee(int $userId): int
	{
		$filter = new MyDocumentsFilter(
			role: ActorRole::INITIATOR,
			statuses: [FilterStatus::NEED_ACTION],
		);
		return $this->getTotalCountMembers($userId, $filter);
	}

	/**
	 * Reads the assignee and the signer of the from-employee documents whose row looks into the map, in a
	 * single query, keeping the first member by id per role, as the per-document read did.
	 *
	 * @psalm-param array<int, array<int, Member>> $secondSideMembersMap
	 * @psalm-return array<int, array<string, Member>>
	 */
	private function getFromEmployeeRoleMembersMap(
		MemberCollection $members,
		DocumentCollection $documents,
		array $secondSideMembersMap,
		int $userId,
	): array
	{
		$documentIds = [];
		foreach ($members as $member)
		{
			$document = $documents->getById((int)$member->documentId);
			if (!$document?->isInitiatedByEmployee() || !DocumentStatus::isFinalByDocument($document))
			{
				continue;
			}

			if ($this->readsFromEmployeeRoleMembers($member, $document, $secondSideMembersMap, $userId))
			{
				$documentIds[$document->id] = $document->id;
			}
		}

		if ($documentIds === [])
		{
			return [];
		}

		$roleMembers = $this->memberRepository->listByDocumentIdListAndRoles(
			array_values($documentIds),
			[Role::ASSIGNEE, Role::SIGNER],
			loadEntityNames: false,
		);

		$map = [];
		foreach ($roleMembers as $roleMember)
		{
			if ($roleMember->documentId === null || $roleMember->role === null)
			{
				continue;
			}

			$known = $map[$roleMember->documentId][$roleMember->role] ?? null;
			if ($known === null || (int)$roleMember->id < (int)$known->id)
			{
				$map[$roleMember->documentId][$roleMember->role] = $roleMember;
			}
		}

		return $map;
	}

	/**
	 * The branches of getFromEmployeeFileLink that look into the role members map. A row outside them takes
	 * no file from the map, so its document does not belong to the query.
	 *
	 * @psalm-param array<int, array<int, Member>> $secondSideMembersMap
	 */
	private function readsFromEmployeeRoleMembers(
		Member $myMemberInProcess,
		Document $document,
		array $secondSideMembersMap,
		int $userId,
	): bool
	{
		if ($myMemberInProcess->role === Role::SIGNER)
		{
			return true;
		}

		$displayedMember = $this->resolveDisplayedMember(
			$myMemberInProcess,
			$document,
			$secondSideMembersMap,
			$userId,
		);

		return $displayedMember->status === MemberStatus::STOPPED && $document->status === DocumentStatus::STOPPED;
	}

	/**
	 * @param array<int, RowFiles> $signedFiles
	 * @psalm-param array<int, array<string, Member>> $fromEmployeeRoleMembersMap
	 */
	private function getFromEmployeeFileLink(
		Document $document,
		Member $initiator,
		Member $myMemberInProcess,
		array $signedFiles,
		array $fromEmployeeRoleMembersMap,
	): RowFiles
	{
		$documentStatusIsFinal = DocumentStatus::isFinalByDocument($document);

		if ($document->initiatedByType == InitiatedByType::EMPLOYEE && $documentStatusIsFinal)
		{
			$roleMembers = $fromEmployeeRoleMembersMap[$document->id] ?? [];
			if ($initiator->role === Role::SIGNER)
			{
				$resultFiles = $this->getFileData($roleMembers[Role::ASSIGNEE] ?? null, $signedFiles);

				// the displayed member stays the one the signed file comes from, as it was with a single file
				if ($resultFiles->signed === null)
				{
					return $this->getFileData($roleMembers[Role::SIGNER] ?? null, $signedFiles);
				}

				return $resultFiles;
			}

			if ($myMemberInProcess->status === MemberStatus::STOPPED && $document->status === DocumentStatus::STOPPED)
			{
				return $this->getFileData($roleMembers[Role::SIGNER] ?? null, $signedFiles);
			}

			if ($myMemberInProcess->role === Role::ASSIGNEE)
			{
				return new RowFiles();
			}
		}

		return new RowFiles();
	}

	private function getEditDate(Member $member): ?DateTime
	{
		if ($member->status === MemberStatus::DONE && $member->role === Role::EDITOR)
		{
			return $member->dateStatusChanged ?? $member->dateSigned;
		}

		return null;
	}

	private function getApprovedDate(Member $member): ?DateTime
	{
		if ($member->status === MemberStatus::DONE && $member->role === Role::REVIEWER)
		{
			return $member->dateStatusChanged ?? $member->dateSigned;
		}

		return null;
	}

	private function getCancelledDate(Member $member, Document $document): ?DateTime
	{
		return match ($member->status)
		{
			MemberStatus::REFUSED, MemberStatus::STOPPED => $member->dateStatusChanged,
			MemberStatus::DONE => $document->isInitiatedByEmployee() ? $this->getDocumentStopDate($document) : null,
			default => $this->getDocumentStopDate($document),
		};
	}

	private function getDocumentStopDate(Document $document): ?DateTime
	{
		return $document->status === DocumentStatus::STOPPED ? $document->dateStatusChanged : null;
	}

	private function getSignDate(Member $member, Document $document): ?DateTime
	{
		return $document->isInitiatedByEmployee() && $member->role === Role::SIGNER && $document->dateSign
			? $document->dateSign
			: $member->dateSigned
			;
	}

	private function isSecondSideMemberForEmployee(
		Member $member,
		Document $document,
		int $userId,
	): bool
	{
		return $this->memberService->getUserIdForMember($member, $document) === $userId
			&& $document->isInitiatedByEmployee()
			&& $member->status !== MemberStatus::STOPPABLE_READY
			&& $member->role === Role::SIGNER;
	}

	/**
	 * Reviewed documents of the page whose queue has reached the representative, read in one query
	 * for the whole page. Everyone who sees the row reads the same status from it.
	 *
	 * @return array<int, int> ids of the documents keyed by themselves
	 */
	private function loadDocumentIdsWithProcessingDecisionDue(DocumentCollection $documents): array
	{
		$reviewedDocuments = [];
		foreach ($documents as $document)
		{
			if (
				$document->isInitiatedByEmployee()
				&& $document->processingMethod === ProcessingMethod::REVIEW
				&& !DocumentStatus::isFinalByDocument($document)
			)
			{
				$reviewedDocuments[(int)$document->id] = $document;
			}
		}

		if ($reviewedDocuments === [])
		{
			return [];
		}

		$reviewers = $this->memberRepository->listByDocumentIdListAndRoles(
			array_keys($reviewedDocuments),
			[Role::REVIEWER],
			loadEntityNames: false,
		);

		$result = [];
		foreach ($reviewers as $reviewer)
		{
			$document = $reviewedDocuments[(int)$reviewer->documentId] ?? null;
			if (
				$document !== null
				&& MemberService::isProcessingRepresentativeMember($document, $reviewer)
				&& MemberStatus::isReadyForSigning($reviewer->status)
			)
			{
				$result[(int)$document->id] = (int)$document->id;
			}
		}

		return $result;
	}

	/**
	 * The member takes the decision on a reviewed document instead of the company signature.
	 */
	private function isProcessingDecisionOf(Member $member, Document $document): bool
	{
		return MemberService::isProcessingRepresentativeMember($document, $member);
	}

	private function isDocumentStoppedForEmployee(
		Member $myMemberInProcess,
		Document $document,
	): bool
	{
		return $document->isInitiatedByEmployee()
			&& $document->status === DocumentStatus::STOPPED
			&& $document->stoppedById != null
			&& $myMemberInProcess->role !== Role::REVIEWER;
	}
}
