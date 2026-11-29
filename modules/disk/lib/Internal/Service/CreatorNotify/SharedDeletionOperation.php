<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\CreatorNotify;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Disk\SystemUser;

final class SharedDeletionOperation
{
	/** @var array<int, array{files: array<int, string>, rootReadable: bool}> */
	private array $recipients = [];
	/** @var array<int, true> */
	private array $candidateIds = [];
	/** @var array<int, true> */
	private array $confirmedIds = [];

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
		if (!$p->isEligibleActor($actorId, 0))
		{
			return null;
		}

		$enabled = [];
		$isEnabled = static function (int $creatorId) use (&$enabled, $p): bool {
			return $enabled[$creatorId] ??= $p->isEnabledFor($creatorId);
		};

		/** @var array<int, array{0: string, 1: int}> $files */
		$files = [];
		if ($root instanceof File)
		{
			$creatorId = (int)$root->getCreatedBy();
			if ($creatorId > 0 && $creatorId !== $actorId && $isEnabled($creatorId))
			{
				$files[(int)$root->getId()] = [(string)$root->getName(), $creatorId];
			}
		}
		elseif ($root instanceof Folder)
		{
			$rows = ObjectTable::query()
				->setSelect(['ID', 'NAME', 'CREATED_BY'])
				->where('PATH_CHILD.PARENT_ID', $root->getId())
				->where('TYPE', ObjectTable::TYPE_FILE)
				->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
				->whereColumn('ID', 'REAL_OBJECT_ID')
				->where('CREATED_BY', '>', 0)
				->whereNot('CREATED_BY', $actorId)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$creatorId = (int)$row['CREATED_BY'];
				if ($isEnabled($creatorId))
				{
					$files[(int)$row['ID']] = [(string)$row['NAME'], $creatorId];
				}
			}
		}

		if ($files === [])
		{
			return null;
		}

		$fileIds = $p->filterOutsideAttachmentFolders(array_keys($files));
		if ($fileIds === [])
		{
			return null;
		}

		$filesByCreator = [];
		foreach ($fileIds as $fileId)
		{
			[$name, $creatorId] = $files[$fileId];
			$filesByCreator[$creatorId][$fileId] = $name;
		}

		$operation = new self(
			(int)$root->getId(),
			$actorId,
			(string)$root->getName(),
			$root instanceof Folder,
		);
		foreach ($filesByCreator as $creatorId => $ownFiles)
		{
			$objectIds = array_values(array_unique([$operation->rootId, ...array_keys($ownFiles)]));
			$storage->getSecurityContext($creatorId)->preloadOperationsForObjectIds($objectIds);
			$readableFiles = [];
			foreach ($ownFiles as $fileId => $name)
			{
				$operation->candidateIds[$fileId] = true;
				if ($p->canReadId($storage, $fileId, $creatorId))
				{
					$readableFiles[$fileId] = $name;
				}
			}
			ksort($readableFiles, SORT_NUMERIC);
			$operation->recipients[$creatorId] = [
				'files' => $readableFiles,
				'rootReadable' => $p->canReadId($storage, $operation->rootId, $creatorId),
			];
		}

		return $operation;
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

	public function isCandidate(int $fileId): bool
	{
		return isset($this->candidateIds[$fileId]);
	}

	public function markConfirmed(int $fileId): void
	{
		if ($this->isCandidate($fileId))
		{
			$this->confirmedIds[$fileId] = true;
		}
	}

	/** @return array<int, array{files: array<int, string>, rootReadable: bool}> */
	public function collectRecipients(): array
	{
		$recipients = [];
		foreach ($this->recipients as $creatorId => $recipient)
		{
			$recipient['files'] = array_intersect_key($recipient['files'], $this->confirmedIds);
			if ($recipient['files'] !== [])
			{
				$recipients[$creatorId] = $recipient;
			}
		}

		return $recipients;
	}
}
