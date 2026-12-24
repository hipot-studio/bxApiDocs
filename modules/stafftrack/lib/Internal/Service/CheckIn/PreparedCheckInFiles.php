<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Disk\CheckInUploadController;
use Bitrix\StaffTrack\Internal\Integration\Disk\FileSaver;
use Bitrix\StaffTrack\Internal\Integration\Disk\UploadedFileSet;
use Bitrix\UI\FileUploader\TempFileTable;
use Bitrix\UI\FileUploader\Uploader;

/** @phpstan-import-type PreparedPoster from FileSaver */
final class PreparedCheckInFiles
{
	public const MAX_ATTACHMENTS = 100;
	public const ERROR_ATTACHMENT_COUNT = 'STAFFTRACK_CHECK_IN_ATTACHMENT_COUNT_EXCEEDED';
	public const ERROR_UNAVAILABLE = 'ATTACHMENT_UNAVAILABLE';

	/** @return array<string, PreparedPoster> */
	public function preparePosters(UploadedFileSet $uploaded, int $actorId, int $directFileCount): array
	{
		$posterTokens = $uploaded->getPosterTokens();
		if (
			$posterTokens === [] || $actorId <= 0
			|| count($uploaded->getAttachmentTokens()) + $directFileCount > self::MAX_ATTACHMENTS
			|| !Loader::includeModule('ui') || !Loader::includeModule('disk')
		)
		{
			return [];
		}

		$controller = new CheckInUploadController();
		$tokens = $uploaded->getAllTokens();
		$pending = (new Uploader($controller))->getPendingFiles($tokens);
		$files = $controller->findOwnedReadyFiles($pending, $tokens, $actorId);
		if ($files === null)
		{
			return [];
		}

		$saver = new FileSaver();
		$configuration = $controller->getConfiguration();
		$posters = [];
		foreach (array_unique($posterTokens) as $token)
		{
			$fileId = $files[$token];
			$posters[$token] = [
				'fileId' => $fileId,
				'validation' => $saver->validateReadyPoster($fileId, $configuration),
			];
		}

		return $posters;
	}

	/**
	 * Stage attachments inside the same transaction that will write the check-in and promote the uploads.
	 *
	 * @param array<string, PreparedPoster> $preparedPosters
	 */
	public function prepare(
		UploadedFileSet $uploaded,
		array $directIds,
		int $actorId,
		array $preparedPosters = [],
	): Result
	{
		$tokens = $uploaded->getAttachmentTokens();
		if (count($tokens) + count($directIds) > self::MAX_ATTACHMENTS)
		{
			return (new Result())->addError(new Error(
				'Check-in attachment count exceeds the limit of ' . self::MAX_ATTACHMENTS,
				self::ERROR_ATTACHMENT_COUNT,
			));
		}

		if ($tokens === [] && $directIds === [])
		{
			return (new Result())->setData(['fileIds' => []]);
		}

		if ($actorId <= 0 || !Loader::includeModule('disk') || !Loader::includeModule('ui'))
		{
			return $this->unavailable();
		}

		$connection = Application::getConnection();
		if (!$this->isUploadTransaction($connection))
		{
			return $this->unavailable();
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			return $this->stageInTransaction($uploaded, $directIds, $actorId, $connection, $preparedPosters);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * Transfer the b_files to Disk as the last step in the transaction that writes the check-in.
	 * On rollback the upload rows return and continue to reference their original b_files.
	 */
	public function promote(UploadedFileSet $uploaded, int $actorId, Connection $connection): Result
	{
		$tokens = array_values(array_unique($uploaded->getAttachmentTokens()));
		if ($tokens === [])
		{
			return new Result();
		}

		if (!Loader::includeModule('ui') || !$this->isUploadTransaction($connection))
		{
			return $this->unavailable();
		}

		$controller = new CheckInUploadController();
		$pending = (new Uploader($controller))->getPendingFiles($tokens);
		$files = $controller->lockOwnedReadyFiles($pending, $tokens, $actorId, $connection);
		if ($files === null)
		{
			return $this->unavailable();
		}

		$guids = [];
		foreach ($tokens as $token)
		{
			$file = $pending->get($token);
			if ($file === null)
			{
				return $this->unavailable();
			}

			$guids[] = $file->getGuid();
			$file->makePersistent();
		}

		return TempFileTable::getCount(['@GUID' => $guids]) === 0 ? new Result() : $this->unavailable();
	}

	private function isUploadTransaction(Connection $connection): bool
	{
		return $connection === TempFileTable::getEntity()->getConnection()
			&& method_exists($connection, 'isTransactionActive')
			&& $connection->isTransactionActive();
	}

	/** @param array<string, PreparedPoster> $preparedPosters */
	private function stageInTransaction(
		UploadedFileSet $uploaded,
		array $directIds,
		int $actorId,
		Connection $connection,
		array $preparedPosters,
	): Result
	{
		$saver = new FileSaver();
		$directFiles = $saver->verifyDirectFiles($directIds, $actorId);
		if ($directFiles === null)
		{
			return $this->unavailable();
		}

		$controller = new CheckInUploadController();
		$tokens = $uploaded->getAllTokens();
		$pending = (new Uploader($controller))->getPendingFiles($tokens);
		$files = $controller->lockOwnedReadyFiles($pending, $tokens, $actorId, $connection);
		if ($files === null)
		{
			return $this->unavailable();
		}

		$attachmentFileIds = [];
		$posters = [];
		foreach ($uploaded->getAttachmentTokens() as $token)
		{
			$fileId = $files[$token];
			$attachmentFileIds[] = $fileId;
			$posterToken = $uploaded->getPosterTokenFor($token);
			if ($posterToken !== null)
			{
				$poster = $preparedPosters[$posterToken] ?? null;
				if ($poster === null || $poster['fileId'] !== $files[$posterToken])
				{
					return $this->unavailable();
				}
				$posters[$fileId] ??= $poster;
			}
		}

		$staged = $saver->stageReadyFiles($attachmentFileIds, $actorId, $posters);
		if (!$staged->isSuccess())
		{
			return $this->unavailable();
		}

		return (new Result())->setData([
			'fileIds' => array_merge($directFiles, $staged->getData()['fileIds']),
		]);
	}

	private function unavailable(): Result
	{
		return (new Result())->addError(new Error('Check-in attachment is unavailable', self::ERROR_UNAVAILABLE));
	}
}
