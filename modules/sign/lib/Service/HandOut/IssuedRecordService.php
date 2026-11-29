<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Item\HandOut\IssuedRecord;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridFilter;
use Bitrix\Sign\Item\HandOut\IssuedRecordGridPage;
use Bitrix\Sign\Item\HandOut\IssuedRecordPage;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\HandOut\SourceRepository;
use Bitrix\Sign\Repository\HandOut\IssuedRecordRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;
use Bitrix\Sign\Type\Member;

/**
 * The documents an employee was handed out, read back for their own list of documents.
 *
 * Read off the positions of the operations and not off the query of the grid of personal documents: the
 * member standing for a recipient of a hand-out stays in the state the grid cuts away
 * (`whereNot('SIGNED', MemberStatus::WAIT)`), because a handed-out copy is never signed.
 *
 * A record is one document and not one operation: a kit of five documents is five records of the same
 * day, the way the employee meets them in their list. The page is cut by the positions all the same, so
 * the kit of one hand-out is never split between two pages.
 */
class IssuedRecordService
{
	/**
	 * How many documents of one operation are read at most. Matches the cap the run of a hand-out puts
	 * on the templates of one request: an operation cannot hold more documents than that.
	 */
	private const MAX_KIT_DOCUMENTS = 100;

	/**
	 * How many identifiers one statement carries. The portion the rest of the feature reads in
	 * (`ProfileCache::CHUNK_SIZE`, `UserService::USER_CHUNK_SIZE`): a hand-out to a large department
	 * carries a member per employee of it, and a whole department in one IN-list is a statement no index
	 * helps with.
	 */
	private const CHUNK_SIZE = 300;

	/**
	 * How many records one page holds at most. The page is counted in operations so that the kit of one
	 * hand-out is never split between two of them, but fifty operations of a hundred templates each would
	 * answer with five thousand records - a page has to stay a page whatever the kits behind it are. The
	 * operations stop being added once this many records stand in the answer, and the cursor points at the
	 * last one that got in whole.
	 */
	private const MAX_PAGE_RECORDS = 200;

	/**
	 * How many operations one read of the documents covers. The default page fits into one such read, so
	 * the usual request costs what it did before; a page asking for more is read in a few of them and
	 * stops as soon as the records of the answer reach their cap.
	 */
	private const OPERATION_READ_CHUNK = 20;
	private const POSITION_SCAN_CHUNK = 50;
	private const MAX_POSITION_SCAN = 200;

	private readonly IssuedRecordRepository $issuedRecordRepository;

	public function __construct(
		private readonly HandOutRepository $handOutRepository,
		private readonly DocumentRepository $documentRepository,
		private readonly MemberRepository $memberRepository,
		private readonly EntityFileRepository $entityFileRepository,
		private readonly ?SourceRepository $sourceRepository = null,
		?IssuedRecordRepository $issuedRecordRepository = null,
	)
	{
		$this->issuedRecordRepository = $issuedRecordRepository ?? new IssuedRecordRepository();
	}

	/**
	 * @param int $limit how many operations of the employee the page holds at most; the page also stops at
	 *                   self::MAX_PAGE_RECORDS records, whichever of the two comes first
	 * @param int $beforeId the position the page continues from, 0 for the newest ones
	 */
	public function listByUser(int $userId, int $limit, int $beforeId = 0): IssuedRecordPage
	{
		if ($userId < 1 || $limit < 1)
		{
			return new IssuedRecordPage([], null);
		}

		// one position over the page is read to learn whether a next page exists; it never reaches the
		// answer, so a cursor is never handed out past the last record
		$positionPage = $this->listDeliverablePositions($userId, $limit + 1, $beforeId);
		$positions = $positionPage['positions'];
		$scanCursor = $positionPage['scanCursor'];
		$hasMore = count($positions) > $limit;
		$positionOverflow = $hasMore;
		if ($hasMore)
		{
			$positions = array_slice($positions, 0, $limit);
		}

		if ($positions === [])
		{
			return new IssuedRecordPage([], $scanCursor);
		}

		$issuedByOperationId = $this->listIssuedByOperationId($positions);
		$records = [];
		$lastPosition = null;
		$recordLimitHit = false;
		foreach (array_chunk($positions, self::OPERATION_READ_CHUNK) as $chunk)
		{
			$documents = $this->listDocumentsByOperation($chunk);
			$snapshots = $this->listSnapshotMembers($documents, $userId);
			$pendingRecords = [];
			$sourceDocumentIdsByHandOutId = [];

			foreach ($chunk as $position)
			{
				$positionRecords = [];
				foreach ($documents[$position->handOutId] ?? [] as $document)
				{
					$sourceDocumentId = (int)$document->createdFromDocumentId;
					if (
						$position->status === HandOutItemStatus::Failed
						&& !$position->isDocumentResultSuccessful($sourceDocumentId)
					)
					{
						continue;
					}
					$positionRecords[] = [$position, $document, $sourceDocumentId];
				}
				if (
					count($records) + count($pendingRecords) + count($positionRecords) > self::MAX_PAGE_RECORDS
				)
				{
					$hasMore = true;
					$recordLimitHit = true;

					break;
				}

				$lastPosition = $position;
				foreach ($positionRecords as [$recordPosition, $document, $sourceDocumentId])
				{
					$pendingRecords[] = [$recordPosition, $document, $sourceDocumentId];
					$sourceDocumentIdsByHandOutId[$recordPosition->handOutId][] = $sourceDocumentId;
				}
			}
			$sourceContexts = $this->listSourceContexts($sourceDocumentIdsByHandOutId);
			foreach ($pendingRecords as [$position, $document, $sourceDocumentId])
			{
				$documentId = (int)$document->id;
				$records[] = new IssuedRecord(
					operationId: $position->handOutId,
					documentId: $documentId,
					documentName: trim((string)$document->title),
					dateIssued: $position->dateIssued,
					snapshotMemberId: $snapshots[$documentId] ?? null,
					sourceDocumentId: isset($sourceContexts[$position->handOutId][$sourceDocumentId])
						? $sourceDocumentId
						: null,
					context: $sourceContexts[$position->handOutId][$sourceDocumentId] ?? [],
					issuedById: $issuedByOperationId[$position->handOutId] ?? 0,
				);
			}
			if ($recordLimitHit)
			{
				break;
			}
		}

		if ($scanCursor !== null)
		{
			$hasMore = true;
		}
		$nextCursor = match (true)
		{
			!$hasMore => null,
			$recordLimitHit, $positionOverflow => $lastPosition?->getId(),
			default => $scanCursor,
		};

		return new IssuedRecordPage($records, $nextCursor);
	}

	/**
	 * @param array<int, list<int>> $sourceDocumentIdsByHandOutId
	 * @return array<int, array<int, array<string, int|string|null>>>
	 */
	private function listSourceContexts(array $sourceDocumentIdsByHandOutId): array
	{
		$repository = $this->sourceRepository ?? new SourceRepository();
		$contexts = [];
		foreach ($repository->listByHandOutAndDocumentIds($sourceDocumentIdsByHandOutId) as $source)
		{
			if (!$source->isDocumentSnapshot())
			{
				continue;
			}

			$context = is_array($source->snapshot['context'] ?? null) ? $source->snapshot['context'] : [];
			$contexts[$source->handOutId][$source->sourceDocumentId] = array_intersect_key(
				$context,
				array_flip(['entityType', 'entityTypeId', 'entityId']),
			);
		}

		return $contexts;
	}

	/** @return array{positions: list<HandOutItem>, scanCursor: ?int} */
	private function listDeliverablePositions(int $userId, int $limit, int $beforeId): array
	{
		$positions = [];
		$cursor = $beforeId;
		$scanned = 0;
		$scanCursor = null;
		do
		{
			$asked = min(self::POSITION_SCAN_CHUNK, self::MAX_POSITION_SCAN - $scanned);
			$batch = $this->handOutRepository->listItemsByUser(
				$userId,
				$asked + 1,
				$cursor,
				[HandOutItemStatus::Issued, HandOutItemStatus::Failed],
				true,
			)->toArray();
			$scannedBatch = array_slice($batch, 0, $asked);
			foreach ($scannedBatch as $position)
			{
				if ($position->status === HandOutItemStatus::Issued || $position->hasSuccessfulDocumentResult())
				{
					$positions[] = $position;
				}
			}

			$scanned += count($scannedBatch);
			$nextCursor = $scannedBatch === [] ? 0 : end($scannedBatch)->getId();
			if ($nextCursor < 1 || $nextCursor === $cursor)
			{
				break;
			}
			$cursor = $nextCursor;
			if ($scanned >= self::MAX_POSITION_SCAN && count($batch) > $asked)
			{
				$scanCursor = $cursor;
			}
		}
		while (
			count($positions) < $limit
			&& $scanned < self::MAX_POSITION_SCAN
			&& count($batch) > $asked
		);

		return ['positions' => $positions, 'scanCursor' => $scanCursor];
	}

	public function listGridCandidatesByUser(
		int $userId,
		int $limit,
		int $offset = 0,
		bool $countTotal = true,
		?IssuedRecordGridFilter $filter = null,
	): IssuedRecordGridPage
	{
		if ($userId < 1 || $limit < 1 || $offset < 0)
		{
			return new IssuedRecordGridPage([], 0);
		}

		return $this->issuedRecordRepository->listGridCandidatesByUser(
			$userId,
			ServiceDocumentService::getConfiguredStatuses(),
			$limit,
			$offset,
			$countTotal,
			$filter,
		);
	}

	public function countGridCandidatesByUser(int $userId, ?IssuedRecordGridFilter $filter = null): int
	{
		if ($userId < 1)
		{
			return 0;
		}

		return $this->issuedRecordRepository->countGridCandidatesByUser(
			$userId,
			ServiceDocumentService::getConfiguredStatuses(),
			$filter,
		);
	}

	/**
	 * @param list<int> $documentIds
	 * @return list<IssuedRecord>
	 */
	public function listGridRecordsByDocumentIds(int $userId, array $documentIds): array
	{
		if ($userId < 1 || $documentIds === [])
		{
			return [];
		}

		return $this->issuedRecordRepository->listGridRecordsByDocumentIds(
			$userId,
			ServiceDocumentService::getConfiguredStatuses(),
			$documentIds,
		);
	}

	/**
	 * @param list<HandOutItem> $positions
	 * @return array<int, int> operation author by operation identifier
	 */
	private function listIssuedByOperationId(array $positions): array
	{
		$operationIds = array_values(array_unique(array_map(
			static fn(HandOutItem $position): int => $position->handOutId,
			$positions,
		)));
		$issuedByOperationId = [];
		foreach ($this->handOutRepository->listByIds($operationIds) as $operation)
		{
			$issuedByOperationId[$operation->getId()] = $operation->createdById;
		}

		return $issuedByOperationId;
	}

	/**
	 * The service documents of the given operations, grouped by the operation they belong to. Read in one
	 * query per portion of operations: a page of a dozen operations must not turn into a dozen queries,
	 * and a page of fifty must not read five thousand rows in one.
	 *
	 * Asked for by the statuses of a configured document and not by `ready`: the deadline of the signing
	 * stops a service document of a hand-out like any other, and the copies it gave stay with the
	 * employee (`ServiceDocumentService::getConfiguredStatuses()`).
	 *
	 * @param list<HandOutItem> $positions
	 *
	 * @return array<int, list<Item\Document>> documents by the identifier of their operation
	 */
	private function listDocumentsByOperation(array $positions): array
	{
		$handOutIds = array_values(array_unique(array_map(
			static fn(HandOutItem $position): int => $position->handOutId,
			$positions,
		)));

		$documents = $this->documentRepository->listByCreationSourceEntityIds(
			CreationSourceType::HAND_OUT->toInt(),
			$handOutIds,
			ServiceDocumentService::getConfiguredStatuses(),
			count($handOutIds) * self::MAX_KIT_DOCUMENTS,
		);

		$byOperation = [];
		foreach ($documents as $document)
		{
			// the column of the source entity is shared with the CRM entity types of the other sources,
			// so the kind of the source is asked for along with it
			if (
				$document->id === null
				|| $document->creationSourceEntityId === null
				|| $document->creationSourceType !== CreationSourceType::HAND_OUT
			)
			{
				continue;
			}

			$byOperation[$document->creationSourceEntityId][] = $document;
		}

		return $byOperation;
	}

	/**
	 * Which of those documents the employee still holds a snapshot of, and over which member it is
	 * addressed. A record without a snapshot is still a record - the document was handed out - but no
	 * link is issued over it.
	 *
	 * @param array<int, list<Item\Document>> $documentsByOperation
	 *
	 * @return array<int, int> member holding the snapshot, by the identifier of the document
	 */
	private function listSnapshotMembers(array $documentsByOperation, int $userId): array
	{
		$documentIds = [];
		foreach ($documentsByOperation as $documents)
		{
			foreach ($documents as $document)
			{
				$documentIds[] = (int)$document->id;
			}
		}

		if ($documentIds === [])
		{
			return [];
		}

		$memberByDocument = [];
		foreach (array_chunk($documentIds, self::CHUNK_SIZE) as $chunk)
		{
			$filter = Main\ORM\Query\Query::filter()
				->whereIn('DOCUMENT_ID', $chunk)
				->where('ENTITY_TYPE', Member\EntityType::USER)
				->where('ENTITY_ID', $userId)
				->where('PART', ServiceDocumentService::RECIPIENT_PARTY)
			;

			foreach ($this->memberRepository->listWithFilter($filter) as $member)
			{
				if ($member->id !== null && $member->documentId !== null)
				{
					$memberByDocument[$member->documentId] = (int)$member->id;
				}
			}
		}

		if ($memberByDocument === [])
		{
			return [];
		}

		$withSnapshot = [];
		foreach (array_chunk(array_values($memberByDocument), self::CHUNK_SIZE) as $chunk)
		{
			$entityFiles = $this->entityFileRepository->listByEntityIdsAndCode(
				EntityType::MEMBER,
				$chunk,
				EntityFileCode::ISSUED,
			);
			foreach ($entityFiles as $entityFile)
			{
				if ($entityFile->fileId > 0)
				{
					$withSnapshot[$entityFile->entityId] = true;
				}
			}
		}

		return array_filter(
			$memberByDocument,
			static fn(int $memberId): bool => isset($withSnapshot[$memberId]),
		);
	}
}
