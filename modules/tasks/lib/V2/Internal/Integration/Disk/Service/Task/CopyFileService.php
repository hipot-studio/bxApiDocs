<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Service\Task;

use Bitrix\Disk\Driver;
use Bitrix\Main\Loader;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Service\FileBbCodeService;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Service\FileIdService;

class CopyFileService
{
	public function __construct(
		private readonly FileIdService $fileIdService,
		private readonly FileBbCodeService $fileBbCodeService,
	)
	{
	}

	public function copyAttachments(string $description, int $userId, array $fileIds): array
	{
		if (empty($fileIds) || !Loader::includeModule('disk'))
		{
			return [$fileIds, $description];
		}

		[$attachedFileIds, $diskFileIds] = $this->fileIdService->separateIdsByType($fileIds);

		$clonedIdMap = $this->cloneAttachedFiles($attachedFileIds, $userId);

		$finalFileIds = $this->buildAttachmentList($diskFileIds, $clonedIdMap);

		$attachedIdToDiskIdMap = $this->fileIdService->buildAttachedIdToDiskIdMap($attachedFileIds);
		$oldToNewFileIdMap = $this->buildOldToNewIdMap($diskFileIds, $clonedIdMap, $attachedIdToDiskIdMap);
		$updatedDescription = $this->fileBbCodeService->replaceIds($description, $oldToNewFileIdMap);
		$detachedFileIds = array_diff($attachedFileIds, array_keys($clonedIdMap));
		$storedFileIds = array_flip($finalFileIds);
		$detachedFileIds = array_filter(
			$detachedFileIds,
			static fn (int|string $attachedFileId): bool => !isset($storedFileIds[$attachedIdToDiskIdMap[(string)$attachedFileId] ?? null]),
		);
		$updatedDescription = $this->fileBbCodeService->stripDetachedBbCodes(
			$updatedDescription,
			$detachedFileIds,
		);

		return [$finalFileIds, $updatedDescription];
	}

	protected function cloneAttachedFiles(array $attachedFileIds, int $userId): array
	{
		if (empty($attachedFileIds))
		{
			return [];
		}

		$userFieldManager = Driver::getInstance()->getUserFieldManager();

		return $userFieldManager->cloneUfValuesFromAttachedObject($attachedFileIds, $userId) ?? [];
	}

	private function buildAttachmentList(array $diskFileIds, array $clonedIdMap): array
	{
		$clonedIds = array_values($clonedIdMap);

		$finalFileIds = array_merge($diskFileIds, $clonedIds);

		return array_values(array_unique($finalFileIds));
	}

	private function buildOldToNewIdMap(array $diskFileIds, array $clonedIdMap, array $attachedIdToDiskIdMap): array
	{
		$oldToNewIdMap = array_combine($diskFileIds, $diskFileIds) ?: [];

		$oldToNewIdMap += $clonedIdMap;

		foreach ($attachedIdToDiskIdMap as $oldAttachedId => $oldDiskId)
		{
			if (!isset($clonedIdMap[$oldAttachedId]))
			{
				continue;
			}

			$newAttachedId = $clonedIdMap[$oldAttachedId];

			$oldToNewIdMap[$oldDiskId] = $newAttachedId;
		}

		return $oldToNewIdMap;
	}
}
