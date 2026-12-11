<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Repository;

use Closure;
use Bitrix\Main\Type\Collection;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFileCollection;

class InMemoryDiskFileRepository implements DiskFileRepositoryInterface
{
	private DiskFileRepositoryInterface $diskFileRepository;

	private DiskFileCollection $cache;

	/** @var array<int, int> attachmentId => objectId */
	private array $attachmentToObjectCache = [];

	public function __construct(DiskFileRepository $diskFileRepository)
	{
		$this->diskFileRepository = $diskFileRepository;
		$this->cache = new DiskFileCollection();
	}

	public function getByIds(array $ids): DiskFileCollection
	{
		return $this->getFromCache(
			$ids,
			fn (array $ids): DiskFileCollection => $this->diskFileRepository->getByIds($ids),
		);
	}

	public function getByAttachmentContext(AttachmentContext $context): DiskFileCollection
	{
		return $this->diskFileRepository->getByAttachmentContext($context);
	}

	private function getFromCache(array $ids, Closure $loader): DiskFileCollection
	{
		$files = DiskFileCollection::mapFromIds(ids: $ids, idKey: 'serverFileId');
		$stored = $this->cache->findAllByIds($ids);

		$notStoredIds = $files->diff($stored)->getIdList();

		if (empty($notStoredIds))
		{
			return $stored;
		}

		$files = $loader($notStoredIds);

		$this->cache->merge($files);

		return $this->cache->findAllByIds($ids);
	}

	public function getObjectIdsByAttachmentIds(array $attachmentIds): array
	{
		Collection::normalizeArrayValuesByInt($attachmentIds, false);

		$notStored = array_diff($attachmentIds, array_keys($this->attachmentToObjectCache));

		if (!empty($notStored))
		{
			$attachmentMap = $this->diskFileRepository->getObjectIdsByAttachmentIds($notStored);
			foreach ($attachmentMap as $objectId => $attachmentId)
			{
				$this->attachmentToObjectCache[(int)$attachmentId] = (int)$objectId;
			}
		}

		$objectToAttachmentMap = [];
		foreach ($attachmentIds as $attachmentId)
		{
			if (isset($this->attachmentToObjectCache[$attachmentId]))
			{
				$objectToAttachmentMap[$this->attachmentToObjectCache[$attachmentId]] = $attachmentId;
			}
		}

		return $objectToAttachmentMap;
	}

	public function getOwnerIdsByFileIds(array $fileIds, int $taskId): array
	{
		return $this->diskFileRepository->getOwnerIdsByFileIds($fileIds, $taskId);
	}

	public function getUniqueAttachmentIdsByObjectIds(array $attachmentIds): array
	{
		return $this->diskFileRepository->getUniqueAttachmentIdsByObjectIds($attachmentIds);
	}
}
