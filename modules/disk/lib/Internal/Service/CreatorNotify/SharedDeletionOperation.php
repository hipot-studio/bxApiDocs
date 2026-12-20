<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\Storage;
use Bitrix\Disk\SystemUser;
use Bitrix\Main\Application;

/**
 * The snapshot of a shared deletion is taken before the cascade, since the cascade drops sharings and renames objects.
 * It is read in batches, and per recipient keeps only the packed IDs of readable files and a few aggregates.
 * Rights are loaded per batch of the files of one creator, not per batch of the tree, so creators whose files are
 * interleaved by ID cost as many rights loads as on the whole snapshot. Reading is checked for a file under the name
 * it has at the snapshot: a hash of the name is kept with the ID, and a file renamed since never names
 * the notification.
 */
final class SharedDeletionOperation
{
	public const BATCH_SIZE = 500;
	private const NAME_HASH_BYTES = 8;

	/**
	 * Per recipient: packed ascending IDs of readable files with the hashes of their names at the snapshot (a segment
	 * per depth level of the tree), the confirmed count, and the least confirmed file whose name is unchanged.
	 *
	 * @var array<int, array{
	 *     segments: array<int, array{0: string, 1: string}>,
	 *     rootReadable: bool,
	 *     confirmed: int,
	 *     leastConfirmedId: int,
	 *     leastConfirmedName: string,
	 * }>
	 */
	private array $recipients = [];

	/**
	 * Per creator: packed ascending IDs and name hashes of files whose rights are not loaded yet, by depth level,
	 * fewer than a batch.
	 *
	 * @var array<int, array<int, array{0: string, 1: string}>>
	 */
	private array $pending = [];

	/** @var array<int, int> */
	private array $pendingCount = [];

	private function __construct(
		private readonly int $rootId,
		private readonly int $actorId,
		private readonly string $rootName,
		private readonly bool $rootFolder,
	)
	{
	}

	public static function capture(
		BaseObject $root,
		int $actorId,
		?CreatorNotifyPolicy $p = null,
		int $batchSize = self::BATCH_SIZE,
	): ?self
	{
		if (
			Driver::getInstance()->getDeletionNotifyManager()->isMuted()
			|| (int)$root->getDeletedType() !== ObjectTable::DELETED_TYPE_NONE
			|| $root->isLink()
			|| $actorId <= 0
			|| SystemUser::isSystemUserId($actorId)
		)
		{
			return null;
		}

		$storage = $root->getStorage();
		$proxyType = $storage?->getProxyType();
		if (!($proxyType instanceof ProxyType\Common) && !($proxyType instanceof ProxyType\Group))
		{
			return null;
		}

		$p ??= new CreatorNotifyPolicy();
		if (($root instanceof Folder && !$p->mayBeEnabledForAnyone()) || !$p->isEligibleActor($actorId, 0))
		{
			return null;
		}

		$operation = new self(
			(int)$root->getId(),
			$actorId,
			(string)$root->getName(),
			$root instanceof Folder,
		);
		$enabled = [];
		$isEnabled = static function (int $creatorId) use (&$enabled, $p): bool {
			return $enabled[$creatorId] ??= $p->isEnabledFor($creatorId);
		};

		if ($root instanceof File)
		{
			$creatorId = (int)$root->getCreatedBy();
			if ($creatorId > 0 && $creatorId !== $actorId && $isEnabled($creatorId))
			{
				$operation->captureBatch(
					[[(int)$root->getId(), $creatorId, (string)$root->getOriginalName()]],
					0,
					$storage,
					$p,
					1,
				);
			}
		}
		elseif ($root instanceof Folder)
		{
			$batchSize = max(1, $batchSize);
			$maxDepth = $operation->getMaxDepth();
			for ($depth = 1; $depth <= $maxDepth; $depth++)
			{
				$lastId = 0;
				do
				{
					$rows = $operation->readBatch($depth, $lastId, $batchSize);
					$read = count($rows);
					if ($read > 0)
					{
						$lastId = $rows[$read - 1][0];
					}
					$rows = array_values(array_filter(
						$rows,
						static fn(array $row): bool => $isEnabled($row[1]),
					));
					if ($rows !== [])
					{
						$operation->captureBatch($rows, $depth, $storage, $p, $batchSize);
					}
				}
				while ($read === $batchSize);
			}
		}

		foreach (array_keys($operation->pending) as $creatorId)
		{
			$operation->loadPending($creatorId, $storage, $p);
		}

		return $operation->recipients === [] ? null : $operation;
	}

	public function getRootId(): int
	{
		return $this->rootId;
	}

	public function getActorId(): int
	{
		return $this->actorId;
	}

	public function getRootName(): string
	{
		return $this->rootName;
	}

	public function isRootFolder(): bool
	{
		return $this->rootFolder;
	}

	public function isCandidate(int $fileId, int $creatorId): bool
	{
		return $this->findNameHash($fileId, $creatorId) !== null;
	}

	/**
	 * Counts a deleted candidate. The cascade confirms each file once: File::markDeletedInternal() schedules it
	 * only for a file that was not in the trash can before.
	 *
	 * A file renamed since the snapshot is counted but never names the notification: reading was checked for it
	 * under the previous name.
	 *
	 * @param string $name the name of the file before deletion: the cascade may rename a child to keep names unique
	 */
	public function markConfirmed(int $fileId, int $creatorId, string $name): void
	{
		$nameHash = $this->findNameHash($fileId, $creatorId);
		if ($nameHash === null)
		{
			return;
		}

		$recipient = &$this->recipients[$creatorId];
		$recipient['confirmed']++;
		if (
			$nameHash === self::hashName($name)
			&& ($recipient['leastConfirmedId'] === 0 || $fileId < $recipient['leastConfirmedId'])
		)
		{
			$recipient['leastConfirmedId'] = $fileId;
			$recipient['leastConfirmedName'] = $name;
		}
	}

	/**
	 * @return array<int, array{count: int, fileId: int, fileName: string, rootReadable: bool}>
	 */
	public function collectRecipients(): array
	{
		$recipients = [];
		foreach ($this->recipients as $creatorId => $recipient)
		{
			$named = $recipient['leastConfirmedId'] > 0;
			//without a file to name, only the notification about a readable folder can be sent
			if ($recipient['confirmed'] > 0 && ($named || ($this->rootFolder && $recipient['rootReadable'])))
			{
				$recipients[$creatorId] = [
					'count' => $recipient['confirmed'],
					'fileId' => $recipient['leastConfirmedId'],
					'fileName' => $recipient['leastConfirmedName'],
					'rootReadable' => $recipient['rootReadable'],
				];
			}
		}

		return $recipients;
	}

	private function getMaxDepth(): int
	{
		$row = Application::getConnection()->query(
			'SELECT MAX(DEPTH_LEVEL) AS DEPTH FROM ' . ObjectPathTable::getTableName()
			. ' WHERE PARENT_ID = ' . $this->rootId
		)->fetch();

		return (int)($row['DEPTH'] ?? 0);
	}

	/**
	 * Keyset by the path index (PARENT_ID, DEPTH_LEVEL, OBJECT_ID): no batch reads the rows of the previous ones.
	 *
	 * @return list<array{0: int, 1: int, 2: string}> file ID, its creator and name
	 */
	private function readBatch(int $depth, int $lastId, int $batchSize): array
	{
		$connection = Application::getConnection();
		$sql = 'SELECT o.ID, o.CREATED_BY, o.NAME'
			. ' FROM ' . ObjectPathTable::getTableName() . ' p'
			. ' INNER JOIN ' . ObjectTable::getTableName() . ' o ON o.ID = p.OBJECT_ID'
			. ' WHERE p.PARENT_ID = ' . $this->rootId
			. ' AND p.DEPTH_LEVEL = ' . $depth
			. ' AND p.OBJECT_ID > ' . $lastId
			. ' AND o.TYPE = ' . ObjectTable::TYPE_FILE
			. ' AND o.DELETED_TYPE = ' . ObjectTable::DELETED_TYPE_NONE
			. ' AND o.ID = o.REAL_OBJECT_ID'
			. ' AND o.CREATED_BY > 0'
			. ' AND o.CREATED_BY <> ' . $this->actorId
			. ' ORDER BY p.OBJECT_ID'
		;
		$result = $connection->query($connection->getSqlHelper()->getTopSql($sql, $batchSize));

		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[] = [(int)$row['ID'], (int)$row['CREATED_BY'], (string)$row['NAME']];
		}

		return $rows;
	}

	/**
	 * Queues the files of each creator; the rights of a creator are loaded once a batch of his own files is queued,
	 * the root included for a creator who is not a recipient yet.
	 *
	 * @param list<array{0: int, 1: int, 2: string}> $rows ascending by ID
	 */
	private function captureBatch(
		array $rows,
		int $depth,
		Storage $storage,
		CreatorNotifyPolicy $p,
		int $batchSize,
	): void
	{
		$kept = array_flip($p->filterOutsideAttachmentFolders(array_column($rows, 0)));
		foreach ($rows as [$fileId, $creatorId, $name])
		{
			if (!isset($kept[$fileId]))
			{
				continue;
			}

			$queue = &$this->pending[$creatorId][$depth];
			$queue ??= ['', ''];
			$queue[0] .= pack('J', $fileId);
			$queue[1] .= self::hashName($name);
			unset($queue);
			$this->pendingCount[$creatorId] = ($this->pendingCount[$creatorId] ?? 0) + 1;
			$limit = isset($this->recipients[$creatorId]) ? $batchSize : max(1, $batchSize - 1);
			if ($this->pendingCount[$creatorId] >= $limit)
			{
				$this->loadPending($creatorId, $storage, $p);
			}
		}
	}

	/**
	 * Loads the rights of the queued files of a creator in a fresh context, dropped afterwards, and keeps the readable
	 * ones. Queues are loaded in the order of reading, so the segments stay ascending.
	 */
	private function loadPending(int $creatorId, Storage $storage, CreatorNotifyPolicy $p): void
	{
		$queues = $this->pending[$creatorId];
		unset($this->pending[$creatorId], $this->pendingCount[$creatorId]);

		$idsByDepth = array_map(
			static fn(array $queue): array => array_values(unpack('J*', $queue[0])),
			$queues,
		);
		$isNew = !isset($this->recipients[$creatorId]);
		$objectIds = array_merge(...array_values($idsByDepth));
		$context = $p->createSecurityContext($storage, $creatorId);
		$p->preloadReadRights($context, $isNew ? [$this->rootId, ...$objectIds] : $objectIds);
		foreach ($idsByDepth as $depth => $fileIds)
		{
			$ids = '';
			$names = '';
			foreach ($fileIds as $index => $fileId)
			{
				if ($context->canRead($fileId))
				{
					$ids .= pack('J', $fileId);
					$names .= substr($queues[$depth][1], $index * self::NAME_HASH_BYTES, self::NAME_HASH_BYTES);
				}
			}
			if ($ids === '')
			{
				continue;
			}

			$this->recipients[$creatorId] ??= [
				'segments' => [],
				'rootReadable' => (bool)$context->canRead($this->rootId),
				'confirmed' => 0,
				'leastConfirmedId' => 0,
				'leastConfirmedName' => '',
			];
			$segment = &$this->recipients[$creatorId]['segments'][$depth];
			$segment ??= ['', ''];
			$segment[0] .= $ids;
			$segment[1] .= $names;
			unset($segment);
		}
	}

	private function findNameHash(int $fileId, int $creatorId): ?string
	{
		foreach ($this->recipients[$creatorId]['segments'] ?? [] as [$ids, $names])
		{
			$index = self::searchPacked($ids, $fileId);
			if ($index !== null)
			{
				return substr($names, $index * self::NAME_HASH_BYTES, self::NAME_HASH_BYTES);
			}
		}

		return null;
	}

	/**
	 * A truncated SHA-256: unlike a checksum, another name with the same hash cannot be chosen on purpose.
	 */
	private static function hashName(string $name): string
	{
		return substr(hash('sha256', $name, true), 0, self::NAME_HASH_BYTES);
	}

	private static function searchPacked(string $segment, int $id): ?int
	{
		$low = 0;
		$high = intdiv(strlen($segment), 8) - 1;
		while ($low <= $high)
		{
			$middle = ($low + $high) >> 1;
			$value = unpack('J', $segment, $middle * 8)[1];
			if ($value === $id)
			{
				return $middle;
			}
			if ($value < $id)
			{
				$low = $middle + 1;
			}
			else
			{
				$high = $middle - 1;
			}
		}

		return null;
	}
}
