<?php

namespace Bitrix\StaffTrack\Internal\Integration\Disk;

use Bitrix\Main\DB\Connection;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Mobile\Config\Feature;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\PendingFileCollection;
use Bitrix\UI\FileUploader\TempFileTable;
use Bitrix\UI\FileUploader\UploaderController;

class CheckInUploadController extends UploaderController
{
	public function __construct(array $options = [])
	{
		parent::__construct($options);
	}

	public function isAvailable(): bool
	{
		return (int)CurrentUser::get()->getId() > 0
			&& Loader::includeModule('disk')
			&& Loader::includeModule('mobile')
			&& Feature::isEnabled(CheckInFeature::class);
	}

	public function getConfiguration(): Configuration
	{
		return new Configuration();
	}

	public function canUpload(?UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		return $this->isAvailable();
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{
	}

	/**
	 * @param string[] $tokens
	 * @return array<string, int>|null
	 */
	public function lockOwnedReadyFiles(
		PendingFileCollection $pending,
		array $tokens,
		int $actorId,
		Connection $connection,
	): ?array
	{
		return $this->findOwnedReadyFiles($pending, $tokens, $actorId, $connection);
	}

	/**
	 * @param string[] $tokens
	 * @return array<string, int>|null
	 */
	public function findOwnedReadyFiles(
		PendingFileCollection $pending,
		array $tokens,
		int $actorId,
		?Connection $lockingConnection = null,
	): ?array
	{
		$guidByToken = [];
		foreach ($tokens as $token)
		{
			$guid = $pending->get($token)?->getGuid();
			if ($guid === null)
			{
				return null;
			}

			$guidByToken[$token] = $guid;
		}

		if ($guidByToken === [])
		{
			return [];
		}

		$query = TempFileTable::query()
			->setSelect(['GUID', 'FILE_ID'])
			->whereIn('GUID', array_values(array_unique($guidByToken)))
			->where('CREATED_BY', $actorId)
			->where('UPLOADED', true)
			->setOrder(['GUID' => 'ASC']);
		$rows = $lockingConnection === null
			? $query->exec()
			: $lockingConnection->query($query->getQuery() . ' FOR UPDATE')
		;
		$fileByGuid = [];
		while ($row = $rows->fetch())
		{
			$fileByGuid[$row['GUID']] = (int)$row['FILE_ID'];
		}

		$fileByToken = [];
		foreach ($guidByToken as $token => $guid)
		{
			$fileId = $fileByGuid[$guid] ?? 0;
			if ($fileId <= 0 || $fileId !== $pending->get($token)?->getFileId())
			{
				return null;
			}

			$fileByToken[$token] = $fileId;
		}

		return $fileByToken;
	}

	public function canView(): bool
	{
		return false;
	}

	public function canRemove(): bool
	{
		return false;
	}
}
