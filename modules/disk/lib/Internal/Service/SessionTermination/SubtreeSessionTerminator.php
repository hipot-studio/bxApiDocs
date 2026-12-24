<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SessionTermination;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\Models\DocumentInfoTable;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\BoundedSessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\Document\SessionTerminationServiceFactory;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeTerminationCursor;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;
use Bitrix\Main\DB\PgsqlConnection;
use Bitrix\Main\Type\DateTime;

/**
 * Ends the sessions of editing of an object and of the documents inside it in passes bounded in time. Heirs tell
 * which sessions are ended ({@see self::terminateBy()}), which subtree is walked - the live one or the one in the
 * trash ({@see self::walksTrash()}) - whether a pass may go on at all ({@see self::mayGoOn()}) and which agent takes
 * over what a pass leaves open ({@see self::scheduleRetry()}, {@see self::settleRetry()}).
 *
 * A pass is bounded in time, since every drop the document server does not answer costs a network timeout: the
 * time is asked before every drop, not only before every object, and a document with many sessions is left in
 * the middle when it runs out. Whatever a pass leaves open is handed to an agent: the rest of the subtree, from the
 * document left in the middle on, is gone over shortly after, and a round over the subtree which ended with a drop
 * failed is repeated later, until a round passes with no drop failed. A repeat goes over the documents of the subtree
 * with sessions left waiting for a repeated drop only (see {@see self::findPendingDocumentIdsInside()}): one drop
 * failing for long does not make the agent read the whole subtree again and again.
 *
 * The documents of the subtree are read in portions from the cursor on - a depth after another, by id at a depth -
 * and the time of a pass counts the reading as well: a pass of a large subtree reads no more than it gets to go
 * over, and a round reads every row of the subtree once. A document moved during the round to a depth gone over
 * already is found at the end of the round by the time of its move.
 *
 * The sessions of the documents of a portion are looked for by one query, made again for the rest of the portion
 * when a slow drop has aged it: a document with no session costs no query and no service of an engine, so the work
 * of a pass grows with the documents being edited and the time of the drops, not with the size of the subtree
 * (Bitrix24 task 783431).
 *
 * A new round starts with the documents of the subtree being edited in the editor server, found by one query from
 * the keys being edited: the rest of a large subtree may be left to the agent, a minute later at the earliest, and
 * an editor without the right must not take edits all that time (Bitrix24 task 794050). They take half of the
 * budget, and the walk the rest of it, half of it at least: slow drops among them leave the walk its share, the pass
 * lasts about its budget, and the walk finds again whatever they left open or the query missed.
 */
abstract class SubtreeSessionTerminator
{
	protected const JOB_PRIORITY = Application::JOB_PRIORITY_LOW;

	/**
	 * Seconds after which the first pass starts no new object nor drop. It runs after the response has been sent,
	 * where the whole subtree used to be gone over with no limit at all, so it is limited generously: only a subtree
	 * whose drops time out one after another is left to the agent. A network wait is not counted by
	 * max_execution_time on Linux, so the limit of the worker is no reason to keep the pass shorter.
	 *
	 * The limit is asked before a drop, so a pass may go past it by one drop the server does not answer: by the
	 * timeouts of the client of the command service, up to about fifteen seconds.
	 */
	public const FIRST_PASS_TIME_BUDGET = 30;

	/**
	 * Seconds after which a pass of the agent starts no new object nor drop, going past it by one drop at most the
	 * same way; the agent runs on the hits of the portal.
	 */
	public const AGENT_PASS_TIME_BUDGET = 10;

	/**
	 * Rows of the subtree read at once. A pass reads the next portion only while it has time left.
	 */
	public const PORTION_SIZE = 100;

	/**
	 * Seconds after which the sessions read for the rest of a portion are read again before its next object. Only
	 * a drop the document server is slow to answer makes the pass wait that long; a pass reads the sessions of a
	 * portion no more often than once in this time, whatever the sessions of its documents.
	 */
	public const PORTION_SESSIONS_MAX_AGE = 1;

	/**
	 * How long ago a key being edited last heard from the editor server and is still gone over before the subtree, in
	 * seconds. A callback of an open document refreshes its key at every connection and every save, so a key silent
	 * for longer is left to the walk, which reaches it anyway; the window keeps the query to the keys of today.
	 */
	public const EDITED_KEY_WINDOW = 86400;

	/**
	 * The ids of the objects of the portion being gone over, keyed by themselves.
	 *
	 * @var array<int, int>
	 */
	private array $portionObjectIds = [];

	/**
	 * The engines of the active sessions of the objects of the portion not gone over yet, read when the first of
	 * them is asked of; null until then. Why a session opened on the portion after that read is none of the pass's
	 * business is told by the heirs. A session may turn active again with no new opening of the editor, though - a
	 * person who left the editor comes back to it - so a read older than self::PORTION_SESSIONS_MAX_AGE is made
	 * again: the rest of the portion is asked of at about the time it is gone over, as when every document was asked
	 * of by itself.
	 *
	 * @var array<int, DocumentService[]>|null
	 */
	private ?array $portionServices = null;

	/** The time self::$portionServices was read at. */
	private float $portionReadAt = 0.0;

	/**
	 * Goes over the object and the documents inside it from the cursor on: a depth after another, by id at a depth.
	 *
	 * @return RightsRevokeTerminationCursor|null null when a whole round over the subtree has passed with no drop
	 *     failed, or when the pass may not go on any more ({@see self::mayGoOn()}); otherwise where to go on: after
	 *     the last object gone over when the time ran out, or a new round when this one has ended with a drop failed
	 */
	public function terminateAll(
		BaseObject $object,
		?RightsRevokeTerminationCursor $from = null,
		int $timeBudget = self::AGENT_PASS_TIME_BUDGET,
	): ?RightsRevokeTerminationCursor
	{
		if (!$this->mayGoOn($object))
		{
			return null;
		}

		$isContinuation = $from !== null && $from->isContinuation();
		$hasFailures = $isContinuation && $from->hasFailures;
		// a cursor put before the depth was kept tells no place in the order of depths: its round starts afresh
		$isResumed = $isContinuation && $from->resumeDepth !== null && $from->roundStartedAt !== null;
		// a new round after a round with drops failed goes over the documents waiting for a repeated drop only
		$isRepeat = $isResumed
			? $from->resumeDepth === RightsRevokeTerminationCursor::PENDING
			: $from !== null && !$isContinuation && $from->hasFailures
		;
		$resumeDepth = $isResumed ? $from->resumeDepth : ($isRepeat ? RightsRevokeTerminationCursor::PENDING : 0);
		$resumeAfterId = $isResumed ? $from->resumeAfterId : 0;
		$roundStartedAt = $isResumed ? $from->roundStartedAt : $this->getRoundStartTime();

		// what an earlier pass of the same service has read of its sessions is not taken for this one
		$this->startPortion([]);

		// an original reached again through a link of a later portion is not gone over twice in the pass
		$seen = [];
		$startedAt = $this->getTime();
		$edited = !$isResumed && !$isRepeat && $object instanceof Folder
			? $this->findEditedDocumentsInside($object, $this->getPortionSize())
			: []
		;
		if ($edited !== [])
		{
			// half of the time: slow drops among them leave the walk below at least the other half of it
			$editedDeadline = $startedAt + $timeBudget / 2;
			$mayStartEditedDrop = $this->limitDrops($editedDeadline);
			$this->startPortion($edited);
			foreach ($edited as $item)
			{
				$isInterrupted = false;
				if (!$this->terminate($item, $mayStartEditedDrop, $editedDeadline, $isInterrupted))
				{
					$hasFailures = true;
				}
				if ($isInterrupted)
				{
					// the walk finds the sessions of the document not ended yet again
					break;
				}
				$seen[(int)$item->getId()] = true;
			}
		}

		$deadline = $edited === []
			? $startedAt + $timeBudget
			: max($startedAt + $timeBudget, $this->getTime() + $timeBudget / 2)
		;
		$mayStartDrop = $this->limitDrops($deadline);

		$last = null;
		$isStopped = false;
		// the reads of the subtree count in the time of the pass; a portion read before its first object is gone
		// over is read whatever the time, so that every pass moves on. The pass is asked again whether it may go on
		// before every portion: an object restored in the middle of the pass leaves the rest of its subtree live.
		$mayRead = function () use (&$last, &$isStopped, $deadline, $object): bool {
			if ($last !== null && $this->getTime() >= $deadline)
			{
				return false;
			}
			if (!$this->mayGoOn($object))
			{
				$isStopped = true;

				return false;
			}

			return true;
		};

		$objects = $isRepeat
			? $this->walkPendingObjects($object, $resumeAfterId, $mayRead)
			: $this->walkObjects(
				$object,
				$resumeDepth,
				$resumeAfterId,
				!$isResumed,
				$roundStartedAt,
				$mayRead,
			)
		;
		foreach ($objects as $position => $item)
		{
			[$depth, $id] = $position;
			$realObjectId = (int)$item->getId();
			if (isset($seen[$realObjectId]))
			{
				$last = [$depth, $id];

				continue;
			}
			// the first object is gone over whatever the time, so that every pass moves on
			if ($last !== null && $this->getTime() >= $deadline)
			{
				return new RightsRevokeTerminationCursor($last[1], $hasFailures, true, $last[0], $roundStartedAt);
			}

			$isInterrupted = false;
			if (!$this->terminate($item, $mayStartDrop, $deadline, $isInterrupted))
			{
				$hasFailures = true;
			}
			if ($isInterrupted)
			{
				// the next pass starts with this very object: the sessions it has not ended yet are found again
				return new RightsRevokeTerminationCursor($id - 1, $hasFailures, true, $depth, $roundStartedAt);
			}
			$seen[$realObjectId] = true;
			$last = [$depth, $id];
		}

		if ($isStopped)
		{
			// the round is over: what is left of the subtree is none of the pass's business any more
			return null;
		}
		if (!$objects->getReturn())
		{
			// the time ran out before the next portion
			return new RightsRevokeTerminationCursor($last[1], $hasFailures, true, $last[0], $roundStartedAt);
		}

		// the repeat goes over the documents left waiting, not over the whole subtree again
		return $hasFailures ? new RightsRevokeTerminationCursor(0, true, false) : null;
	}

	/**
	 * Ends the sessions of the given documents until the deadline, outside of any round: what is left open is found by
	 * the round of whoever goes over their subtree. The sessions of the documents are read at once, and the first
	 * document and the first drop are gone over whatever the time.
	 *
	 * @param BaseObject[] $documents
	 */
	protected function terminateDocuments(array $documents, float $deadline): void
	{
		$mayStartDrop = $this->limitDrops($deadline);
		$this->startPortion($documents);
		$isFirst = true;
		foreach ($documents as $document)
		{
			if (!$isFirst && $this->getTime() >= $deadline)
			{
				break;
			}
			$isFirst = false;

			$isInterrupted = false;
			$this->terminate($document, $mayStartDrop, $deadline, $isInterrupted);
			if ($isInterrupted)
			{
				break;
			}
		}
		$this->startPortion([]);
	}

	/**
	 * The first drop is made whatever the time, so that every pass moves on.
	 *
	 * @return \Closure `fn(): bool`, asked before every drop
	 */
	private function limitDrops(float $deadline): \Closure
	{
		$hasDropped = false;

		return function () use (&$hasDropped, $deadline): bool {
			if ($hasDropped && $this->getTime() >= $deadline)
			{
				return false;
			}
			$hasDropped = true;

			return true;
		};
	}

	/**
	 * Ends the sessions of the object which the service of an engine holds.
	 */
	abstract protected function terminateBy(SessionTerminationService $service): void;

	/**
	 * Puts the agent of the object which goes on from the cursor; the run tells the passes of one object apart.
	 */
	abstract protected function scheduleRetry(int $objectId, RightsRevokeTerminationCursor $cursor, int $run): void;

	/**
	 * @param RightsRevokeTerminationCursor|null $cursor what the pass of the run has left open, null for nothing
	 */
	abstract protected function settleRetry(int $objectId, int $run, ?RightsRevokeTerminationCursor $cursor): void;

	/**
	 * The subtree in the trash is walked instead of the live one: the documents deleted with the object, by
	 * themselves and not through links, and no documents moved during the round, since nothing in the trash moves.
	 */
	protected function walksTrash(): bool
	{
		return false;
	}

	/**
	 * Asked before a pass and again before every portion of it: false makes the pass go over nothing more and end
	 * as complete.
	 */
	protected function mayGoOn(BaseObject $object): bool
	{
		return true;
	}

	/**
	 * Asked right before the sessions of every engine of an object of the pass found with sessions are ended: false
	 * leaves them and those of the engines after it.
	 */
	protected function mayTerminate(BaseObject $object): bool
	{
		return true;
	}

	/**
	 * The services of the engines whose sessions the object has: none, and no query, for an object of the portion
	 * without a session.
	 *
	 * @return SessionTerminationService[]
	 */
	protected function createTerminationServices(BaseObject $object): array
	{
		$objectId = (int)$object->getId();
		$services = $this->getActiveServices($objectId);
		$this->leavePortion($objectId);

		return $services === [] ? [] : $this->createTerminationServicesFor($object, $services);
	}

	/**
	 * @param DocumentService[] $services the engines of the active sessions of the object
	 * @return SessionTerminationService[]
	 */
	protected function createTerminationServicesFor(BaseObject $object, array $services): array
	{
		return (new SessionTerminationServiceFactory($object))->createForServices($services);
	}

	/**
	 * @param int[] $objectIds
	 * @return array<int, DocumentService[]> the engines of the active sessions by the id of the object
	 */
	protected function findActiveServices(array $objectIds): array
	{
		return SessionTerminationServiceFactory::findActiveServicesByObjectIds($objectIds);
	}

	protected function getTime(): float
	{
		return microtime(true);
	}

	/**
	 * @param int[] $ids
	 * @return BaseObject[]
	 */
	protected function loadRealObjects(array $ids): array
	{
		return BaseObject::loadBatchById($ids);
	}

	/**
	 * The subtree is walked without the rights of the operator: a file he may not read is still edited by
	 * those who reach it through the folder, and nothing found here goes back to him.
	 *
	 * The query runs along the index of the paths (PARENT_ID, DEPTH_LEVEL, OBJECT_ID): one depth, after the
	 * cursor, up to the limit, so that a portion reads the rows after the cursor only and no sort is made.
	 *
	 * @return BaseObject[] files and links to them at the depth, by id in ascending order
	 */
	protected function findDocumentsInside(Folder $folder, int $depth, int $afterId, int $limit): array
	{
		// The order of IX_DISK_OP_1 either way. PostgreSQL is asked by the primary key of the object, equal to the
		// object of the path: an order by the path is written `ASC NULLS FIRST`, which no index gives, and the sort
		// of its own reads the whole rest of the level for every portion. MySQL takes the order of the path only.
		$order = Application::getConnection() instanceof PgsqlConnection
			? ['ID' => 'ASC']
			: ['PATH_CHILD.OBJECT_ID' => 'ASC']
		;
		$filter = [
			'=TYPE' => ObjectTable::TYPE_FILE,
			'=PATH_CHILD.DEPTH_LEVEL' => $depth,
			'>PATH_CHILD.OBJECT_ID' => $afterId,
			// the same bound on the object: PostgreSQL does not carry it over the join, and a merge join
			// would read the primary key from its start
			'>ID' => $afterId,
		];
		if ($this->walksTrash())
		{
			// it takes the place of the filter getDescendants() puts by default, the live objects only. Files of
			// any type: the editors open a csv or an xlsm as well, and the sessions of a portion are read by one
			// query, so a file without sessions costs a row of the portion only.
			$filter['!=DELETED_TYPE'] = ObjectTable::DELETED_TYPE_NONE;
		}
		else
		{
			$filter['@TYPE_FILE'] = [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF];
		}

		return $folder->getDescendants(
			Driver::getInstance()->getFakeSecurityContext(),
			[
				'filter' => $filter,
				'order' => $order,
				'limit' => $limit,
			],
			null,
		);
	}

	/**
	 * The originals of the documents of the subtree which the editor server holds open for editing, see
	 * self::findEditedDocumentIdsInside().
	 *
	 * @return BaseObject[]
	 */
	protected function findEditedDocumentsInside(Folder $folder, int $limit): array
	{
		$folderId = (int)$folder->getId();
		$ids = $this->findEditedDocumentIdsInside([$folderId], $limit)[$folderId] ?? [];

		return $ids === [] ? [] : $this->loadRealObjects($ids);
	}

	/**
	 * The ids of the originals of the documents of the subtrees which the editor server holds open for editing: their
	 * keys are being edited, heard of within {@see self::EDITED_KEY_WINDOW} and have a live editing session. The
	 * query reads a range of IX_DISK_DOCUMENT_INFO_STATUS_TIME per state, so it reads the keys being edited on the
	 * portal today, not the subtrees and not the history; the session and the subtrees are probes per key. Many
	 * folders are asked of by one query, so that the keys of the portal are read once for all of them; the documents
	 * found are told apart by their folders by one more query, made for more than one folder only.
	 *
	 * A key never heard of is left out: a row of the state of the content is written for every session of every
	 * editor, viewing included, and the initial state is left only by a callback of OnlyOffice, so it is the history
	 * of the portal. No order is asked for: an order over several ranges of the index would turn the limit into a
	 * limit on the output only, and the documents taken are gone over in any order. The count of the participants
	 * is not asked about: the end of a session told by the page zeroes it while the editor may still be open.
	 *
	 * @param int[] $folderIds
	 * @param int $limit the documents taken for all the folders together
	 * @return array<int, int[]> the ids of the documents by the id of a folder holding them
	 */
	protected function findEditedDocumentIdsInside(array $folderIds, int $limit): array
	{
		$folderIds = array_values(array_unique(array_map('intval', $folderIds)));
		if ($folderIds === [])
		{
			return [];
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$parentIds = implode(', ', $folderIds);
		$liveStatuses = implode(', ', [
			DocumentInfoTable::CONTENT_STATUS_EDITING,
			DocumentInfoTable::CONTENT_STATUS_FORCE_SAVED_WITH_ERROR,
			DocumentInfoTable::CONTENT_STATUS_FORCE_SAVED,
		]);
		$info = DocumentInfoTable::getTableName();
		$session = DocumentSessionTable::getTableName();
		$objectTable = ObjectTable::getTableName();
		$path = ObjectPathTable::getTableName();
		$service = $helper->forSql(DocumentService::OnlyOffice->value);
		$limit = max(1, $limit);
		$heardSince = $helper->convertToDbDateTime(DateTime::createFromTimestamp(time() - self::EDITED_KEY_WINDOW));
		// in the trash the documents themselves: a link deleted with the subtree leads to a live original
		$objectOfKey = $this->walksTrash()
			? 'O.ID = I.OBJECT_ID AND O.DELETED_TYPE <> ' . ObjectTable::DELETED_TYPE_NONE
			: 'O.REAL_OBJECT_ID = I.OBJECT_ID'
		;

		$rows = $connection->query("
			SELECT I.OBJECT_ID
			FROM {$info} I
			WHERE I.CONTENT_STATUS IN ({$liveStatuses})
				AND I.UPDATE_TIME >= {$heardSince}
				AND EXISTS (
					SELECT 1 FROM {$session} S
					WHERE S.EXTERNAL_HASH = I.EXTERNAL_HASH
						AND S.SERVICE = '{$service}'
						AND S.TYPE = " . DocumentSessionTable::TYPE_EDIT . "
						AND S.STATUS = " . DocumentSessionTable::STATUS_ACTIVE . "
				)
				AND EXISTS (
					SELECT 1 FROM {$objectTable} O
					INNER JOIN {$path} P ON P.OBJECT_ID = O.ID AND P.PARENT_ID IN ({$parentIds})
					WHERE {$objectOfKey}
				)
			LIMIT {$limit}
		");
		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[(int)$row['OBJECT_ID']] = (int)$row['OBJECT_ID'];
		}
		if ($ids === [])
		{
			return [];
		}
		if (count($folderIds) === 1)
		{
			return [$folderIds[0] => array_values($ids)];
		}

		// the documents found, a few at most, by their folders; a document inside two of the folders, one inside the
		// other, goes to the nearest one. Many folders are asked of by the walk of the trash only: in a live subtree
		// a document would go to the folder holding a link to it as well.
		$keyObject = $this->walksTrash() ? 'O.ID' : 'O.REAL_OBJECT_ID';
		$trashOnly = $this->walksTrash() ? ' AND O.DELETED_TYPE <> ' . ObjectTable::DELETED_TYPE_NONE : '';
		$keyIds = implode(', ', $ids);
		$rows = $connection->query("
			SELECT {$keyObject} KEY_OBJECT_ID, P.PARENT_ID
			FROM {$objectTable} O
			INNER JOIN {$path} P ON P.OBJECT_ID = O.ID AND P.PARENT_ID IN ({$parentIds})
			WHERE {$keyObject} IN ({$keyIds}){$trashOnly}
			ORDER BY P.DEPTH_LEVEL ASC
		");
		$byFolder = [];
		$placed = [];
		while ($row = $rows->fetch())
		{
			$objectId = (int)$row['KEY_OBJECT_ID'];
			if (isset($placed[$objectId]))
			{
				continue;
			}
			$placed[$objectId] = true;
			$byFolder[(int)$row['PARENT_ID']][] = $objectId;
		}

		return $byFolder;
	}

	/**
	 * The documents of the subtree with sessions waiting for a repeated drop. The query reads a range of the index of
	 * the statuses of the sessions, so it reads the sessions waiting on the portal, not the subtree; the membership in
	 * the subtree is a probe per session. A session of a link is one of its original, as {@see self::walkObjects()}
	 * goes over it; in the trash the documents deleted with the object themselves.
	 *
	 * @return int[] the ids of the documents in ascending order
	 */
	protected function findPendingDocumentIdsInside(Folder $folder, int $afterId, int $limit): array
	{
		$connection = Application::getConnection();
		$session = DocumentSessionTable::getTableName();
		$objectTable = ObjectTable::getTableName();
		$path = ObjectPathTable::getTableName();
		$folderId = (int)$folder->getId();
		$statuses = implode(', ', DocumentSessionTable::DROP_PENDING_STATUSES);
		$objectOfSession = $this->walksTrash()
			? 'O.ID = S.OBJECT_ID AND O.DELETED_TYPE <> ' . ObjectTable::DELETED_TYPE_NONE
			: 'O.REAL_OBJECT_ID = S.OBJECT_ID AND O.DELETED_TYPE = ' . ObjectTable::DELETED_TYPE_NONE
		;
		$limit = max(1, $limit);

		$rows = $connection->query("
			SELECT S.OBJECT_ID
			FROM {$session} S
			WHERE S.STATUS IN ({$statuses})
				AND S.OBJECT_ID > {$afterId}
				AND EXISTS (
					SELECT 1 FROM {$objectTable} O
					INNER JOIN {$path} P ON P.OBJECT_ID = O.ID AND P.PARENT_ID = {$folderId}
					WHERE {$objectOfSession}
				)
			GROUP BY S.OBJECT_ID
			ORDER BY S.OBJECT_ID
			LIMIT {$limit}
		");
		$ids = [];
		while ($row = $rows->fetch())
		{
			$ids[] = (int)$row['OBJECT_ID'];
		}

		return $ids;
	}

	/**
	 * @return int|null the depth nearest below the given one at which the folder holds anything
	 */
	protected function findNextDepth(Folder $folder, int $depth): ?int
	{
		$row = ObjectPathTable::query()
			->setSelect(['DEPTH_LEVEL'])
			->where('PARENT_ID', (int)$folder->getId())
			->where('DEPTH_LEVEL', '>', $depth)
			->setOrder(['DEPTH_LEVEL' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['DEPTH_LEVEL'] : null;
	}

	/**
	 * The documents of the subtree moved since the round started: a move marks the moved object and everything
	 * inside it with the time of the move (ObjectTable::updateSyncTime()). The query runs along an index of that
	 * time, so it reads the objects changed since the round started only, and the membership in the subtree is
	 * a probe per row.
	 * A second is taken off the start: the time of the move is kept in whole seconds.
	 *
	 * @return BaseObject[] files and links to them, by id in ascending order
	 */
	protected function findMovedDocumentsInside(Folder $folder, int $since, int $afterId, int $limit): array
	{
		return $folder->getDescendants(
			Driver::getInstance()->getFakeSecurityContext(),
			[
				'filter' => [
					'=TYPE' => ObjectTable::TYPE_FILE,
					'@TYPE_FILE' => [TypeFile::FLIPCHART, TypeFile::DOCUMENT, TypeFile::PDF],
					'>=SYNC_UPDATE_TIME' => DateTime::createFromTimestamp($since - 1),
					'>ID' => $afterId,
				],
				'order' => ['ID' => 'ASC'],
				'limit' => $limit,
				'subtree_check' => ObjectTable::SUBTREE_CHECK_EXISTS,
			],
			null,
		);
	}

	protected function getPortionSize(): int
	{
		return self::PORTION_SIZE;
	}

	protected function getRoundStartTime(): int
	{
		return time();
	}

	/**
	 * The sessions of a portion are read when the first of its objects is asked of, and again for the rest of it
	 * once the read has aged, see self::$portionServices; an object out of the portion is read by itself.
	 *
	 * @return DocumentService[]
	 */
	private function getActiveServices(int $objectId): array
	{
		if (!isset($this->portionObjectIds[$objectId]))
		{
			return $this->findActiveServices([$objectId])[$objectId] ?? [];
		}

		$isAged = $this->getTime() - $this->portionReadAt >= self::PORTION_SESSIONS_MAX_AGE;
		if ($this->portionServices !== null && $isAged)
		{
			$this->portionServices = null;
		}
		if ($this->portionServices === null)
		{
			$this->portionServices = $this->findActiveServices(array_values($this->portionObjectIds));
			$this->portionReadAt = $this->getTime();
		}

		return $this->portionServices[$objectId] ?? [];
	}

	/**
	 * @param BaseObject[] $objects
	 */
	private function startPortion(array $objects): void
	{
		$this->portionObjectIds = [];
		foreach ($objects as $object)
		{
			$objectId = (int)$object->getId();
			$this->portionObjectIds[$objectId] = $objectId;
		}
		$this->portionServices = null;
	}

	/**
	 * The object is gone over: a read of the sessions made again for the portion leaves it out.
	 */
	private function leavePortion(int $objectId): void
	{
		unset($this->portionObjectIds[$objectId]);
	}

	/**
	 * @param \Closure $mayStartDrop `fn(): bool`, asked before every drop of the document server
	 * @param float $deadline the time $mayStartDrop asks against, which bounds the waits of a drop started in time
	 * @param bool $isInterrupted set when the time ran out with sessions of the object not gone over yet
	 * @return bool false when a drop the server did not take left a session open
	 */
	private function terminate(
		BaseObject $object,
		\Closure $mayStartDrop,
		float $deadline,
		bool &$isInterrupted,
	): bool
	{
		$isComplete = true;
		foreach ($this->createTerminationServices($object) as $sessionTerminationService)
		{
			// asked before every engine: a slow drop of one leaves time to restore the file and open it in another
			if (!$this->mayTerminate($object))
			{
				return true;
			}
			if (!$sessionTerminationService instanceof BoundedSessionTerminationService)
			{
				$this->terminateBy($sessionTerminationService);

				continue;
			}

			// the record of a session the server did not drop is what the next pass finds it by
			$sessionTerminationService->keepSessionsOnFailedDrop();
			$sessionTerminationService->limitDropsBy($mayStartDrop, $deadline);
			$this->terminateBy($sessionTerminationService);
			if ($sessionTerminationService->hasSessionsLeftOpen())
			{
				$isComplete = false;
			}
			if ($sessionTerminationService->wasInterrupted())
			{
				$isInterrupted = true;
			}
		}

		return $isComplete;
	}

	/**
	 * The object and the documents inside it from the cursor on, a depth after another and by id at a depth;
	 * the object itself is the depth 0, and the documents moved since the round started come last. The documents
	 * are read a portion at a time, and a portion is read only when the pass lets it: the generator returns false
	 * when it stops for that, true when it has gone through.
	 *
	 * @param bool $isNewRound the object itself is gone over whatever the cursor
	 * @param \Closure $mayRead `fn(): bool`, asked before every portion
	 * @return \Generator<array{0: int, 1: int}, BaseObject, mixed, bool> keyed by the depth and the id of the row
	 */
	private function walkObjects(
		BaseObject $object,
		int $depth,
		int $afterId,
		bool $isNewRound,
		int $roundStartedAt,
		\Closure $mayRead,
	): \Generator
	{
		if ($depth === 0)
		{
			$objectId = (int)$object->getId();
			if ($isNewRound || $objectId > $afterId)
			{
				$this->startPortion([$object]);
				yield [0, $objectId] => $object;
			}
			$afterId = 0;
		}
		// a walk of the trash has no step of the moved documents: a cursor put there ends its round
		if (!$object instanceof Folder || ($depth === RightsRevokeTerminationCursor::MOVED && $this->walksTrash()))
		{
			return true;
		}

		$portionSize = $this->getPortionSize();
		$isDepthDone = $depth === 0;
		while (true)
		{
			if ($isDepthDone)
			{
				if ($depth === RightsRevokeTerminationCursor::MOVED)
				{
					return true;
				}
				// a probe of one entry of the index; a pass makes one more of them than the portions it reads at most
				$nextDepth = $this->findNextDepth($object, $depth);
				if ($nextDepth === null && $this->walksTrash())
				{
					return true;
				}
				$depth = $nextDepth ?? RightsRevokeTerminationCursor::MOVED;
				$afterId = 0;
			}

			if (!$mayRead())
			{
				return false;
			}
			$descendants = $depth === RightsRevokeTerminationCursor::MOVED
				? $this->findMovedDocumentsInside($object, $roundStartedAt, $afterId, $portionSize)
				: $this->findDocumentsInside($object, $depth, $afterId, $portionSize)
			;
			$realObjects = $this->resolveRealObjects($descendants);
			$this->startPortion($realObjects);
			foreach ($realObjects as $id => $realObject)
			{
				yield [$depth, $id] => $realObject;
			}

			$isDepthDone = count($descendants) < $portionSize;
			$lastDescendant = end($descendants);
			if ($lastDescendant instanceof BaseObject)
			{
				$afterId = (int)$lastDescendant->getId();
			}
		}
	}

	/**
	 * The object and the documents inside it with sessions waiting for a repeated drop, after the id and by id in
	 * ascending order, a portion at a time as {@see self::walkObjects()} reads them: the work of a repeat grows with
	 * the drops left waiting, not with the size of the subtree.
	 *
	 * @param \Closure $mayRead `fn(): bool`, asked before every portion
	 * @return \Generator<array{0: int, 1: int}, BaseObject, mixed, bool> keyed by self::PENDING and the id
	 */
	private function walkPendingObjects(BaseObject $object, int $afterId, \Closure $mayRead): \Generator
	{
		if (!$object instanceof Folder)
		{
			$objectId = (int)$object->getId();
			if ($objectId > $afterId)
			{
				$this->startPortion([$object]);
				yield [RightsRevokeTerminationCursor::PENDING, $objectId] => $object;
			}

			return true;
		}

		$portionSize = $this->getPortionSize();
		while (true)
		{
			if (!$mayRead())
			{
				return false;
			}
			$ids = $this->findPendingDocumentIdsInside($object, $afterId, $portionSize);
			$documents = [];
			foreach ($ids === [] ? [] : $this->loadRealObjects($ids) as $document)
			{
				$documents[(int)$document->getId()] = $document;
			}
			ksort($documents);
			$this->startPortion($documents);
			foreach ($documents as $id => $document)
			{
				yield [RightsRevokeTerminationCursor::PENDING, $id] => $document;
			}
			if (count($ids) < $portionSize)
			{
				return true;
			}
			$afterId = (int)end($ids);
		}
	}

	/**
	 * The originals of the links of a portion are read at once, and an original found twice in the portion is gone
	 * over once; a link whose original is gone is left out.
	 *
	 * @param BaseObject[] $descendants
	 * @return array<int, BaseObject> the originals by the id of the first row of the portion leading to each
	 */
	private function resolveRealObjects(array $descendants): array
	{
		if ($this->walksTrash())
		{
			$descendants = array_filter(
				$descendants,
				static fn(BaseObject $descendant): bool => !$descendant->isLink(),
			);
		}

		$realObjectIds = [];
		foreach ($descendants as $descendant)
		{
			if ($descendant->isLink())
			{
				$realObjectIds[(int)$descendant->getRealObjectId()] = (int)$descendant->getRealObjectId();
			}
		}

		$realObjects = [];
		if ($realObjectIds)
		{
			foreach ($this->loadRealObjects(array_values($realObjectIds)) as $realObject)
			{
				$realObjects[(int)$realObject->getId()] = $realObject;
			}
		}

		$objects = [];
		$seen = [];
		foreach ($descendants as $descendant)
		{
			$realObject = $descendant;
			if ($descendant->isLink())
			{
				$realObject = $realObjects[(int)$descendant->getRealObjectId()] ?? null;
				if (!$realObject instanceof BaseObject)
				{
					continue;
				}
				$descendant->primeRealObject($realObject);
			}

			$realObjectId = (int)$realObject->getId();
			if (!isset($seen[$realObjectId]))
			{
				$seen[$realObjectId] = true;
				$objects[(int)$descendant->getId()] = $realObject;
			}
		}

		return $objects;
	}
}
