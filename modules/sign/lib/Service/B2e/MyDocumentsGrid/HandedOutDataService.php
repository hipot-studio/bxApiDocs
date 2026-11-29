<?php

namespace Bitrix\Sign\Service\B2e\MyDocumentsGrid;

use Bitrix\Sign\Item\HandOut\IssuedRecord;
use Bitrix\Sign\Item\HandOut\IssuedRecordFeedPosition;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridFilter;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridPage;
use Bitrix\Sign\Item\MyDocumentsGrid\HandedOutRow;
use Bitrix\Sign\Item\MyDocumentsGrid\Member;
use Bitrix\Sign\Item\MyDocumentsGrid\RowCollection;
use Bitrix\Sign\Operation\HandOut\GetIssuedFileUrl;
use Bitrix\Sign\Service\HandOut\IssuedRecordService;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;

class HandedOutDataService
{
	public function __construct(
		private readonly IssuedRecordService $issuedRecordService,
		private readonly UserService $userService,
	)
	{
	}

	public function listCandidates(
		int $userId,
		int $limit,
		int $offset = 0,
		bool $countTotal = true,
		?IssuedRecordGridFilter $filter = null,
	): IssuedRecordGridPage
	{
		return $this->issuedRecordService->listGridCandidatesByUser($userId, $limit, $offset, $countTotal, $filter);
	}

	public function countCandidates(int $userId, ?IssuedRecordGridFilter $filter = null): int
	{
		return $this->issuedRecordService->countGridCandidatesByUser($userId, $filter);
	}

	/**
	 * The rows behind the positions of a page, in no particular order: the caller lays them out.
	 *
	 * @param list<IssuedRecordFeedPosition> $positions
	 */
	public function loadRowsByFeedPositions(int $userId, array $positions): RowCollection
	{
		if ($positions === [])
		{
			return new RowCollection();
		}

		$documentIds = array_map(
			static fn(IssuedRecordFeedPosition $position): int => $position->documentId,
			$positions,
		);

		$records = $this->issuedRecordService->listGridRecordsByDocumentIds($userId, $documentIds);

		return $this->loadRows($userId, $records);
	}

	/**
	 * @param list<IssuedRecord> $records
	 */
	public function loadRows(int $userId, array $records): RowCollection
	{
		$presentations = $this->loadUserPresentations($userId, $records);
		$recipient = $this->makeMember($userId, $userId, $presentations);
		$rows = [];
		foreach ($records as $record)
		{
			$rows[] = new HandedOutRow(
				"{$record->operationId}:{$record->documentId}",
				$record->documentName,
				$record->dateIssued,
				$this->makeMember($record->issuedById, $userId, $presentations),
				$recipient,
				$this->makeDownloadUrl($record->snapshotMemberId, $userId),
			);
		}

		return new RowCollection(...$rows);
	}

	/**
	 * @param list<IssuedRecord> $records
	 * @return array<int, array{fullName: string, icon: ?string}>
	 */
	private function loadUserPresentations(int $userId, array $records): array
	{
		$userIds = [$userId => $userId];
		foreach ($records as $record)
		{
			if ($record->issuedById > 0)
			{
				$userIds[$record->issuedById] = $record->issuedById;
			}
		}

		$presentations = [];
		foreach ($this->userService->listByIds(array_values($userIds)) as $user)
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
	 * @param array<int, array{fullName: string, icon: ?string}> $presentations
	 */
	private function makeMember(int $userId, int $currentUserId, array $presentations): Member
	{
		$presentation = $presentations[$userId] ?? ['fullName' => '', 'icon' => ''];

		return new Member(
			isCurrentUser: $userId === $currentUserId,
			isStopped: false,
			userId: $userId,
			fullName: $presentation['fullName'],
			icon: $presentation['icon'],
		);
	}

	private function makeDownloadUrl(?int $snapshotMemberId, int $userId): ?string
	{
		if ($snapshotMemberId === null)
		{
			return null;
		}

		$result = (new GetIssuedFileUrl(
			IssuedFileSubject::ItemDocument,
			$snapshotMemberId,
			$userId,
		))->launch();

		return $result->isSuccess() ? ($result->getData()['url'] ?? null) : null;
	}
}
