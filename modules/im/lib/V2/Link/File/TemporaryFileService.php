<?php

namespace Bitrix\Im\V2\Link\File;

use Bitrix\Disk\File;
use Bitrix\Disk\Internals\AttachedObjectTable;
use Bitrix\Disk\SystemUser;
use Bitrix\Im\Model\FileTemporaryTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;

class TemporaryFileService
{
	public const TASK_SOURCE = 'TASK';
	public const DICTATION_SOURCE = 'DICTATION';

	protected const SOURCE_MUST_BE_ATTACHED = [self::TASK_SOURCE];
	protected const SOURCE_MUST_BE_DELETED_BY_AGE = [self::DICTATION_SOURCE];
	protected const LIMIT_SELECT_UNATTACHED_FILES = 200;
	protected const LIMIT_SELECT_EXPIRED_BY_AGE_FILES = 200;
	protected const EXPIRY_INTERVAL = '-12 hours';
	protected const DICTATION_EXPIRY_INTERVAL = '-1 hours';
	protected const LOGGER_ID = 'im.TemporaryFileService';

	protected DateTime $dateExpired;
	protected DateTime $dateExpiredBySource;

	public function __construct()
	{
		$this->dateExpired = (new DateTime())->add(self::EXPIRY_INTERVAL);
		$this->dateExpiredBySource = (new DateTime())->add(self::DICTATION_EXPIRY_INTERVAL);
	}

	public static function cleanAgent(): string
	{
		(new self())->clean();

		return __METHOD__. '();';
	}

	public function clean(): void
	{
		if (!Loader::includeModule('disk'))
		{
			return;
		}

		$this->deleteUnattachedFiles();
		$this->deleteExpiredBySource();
		$this->cleanExpired();
	}

	protected function deleteUnattachedFiles(): void
	{
		$subQuery = AttachedObjectTable::query()
			->setSelect(['ID'])
			->where('OBJECT_ID', new \Bitrix\Main\DB\SqlExpression('%s'))
		;

		$unattachedFiles = FileTemporaryTable::query()
			->setSelect(['DISK_FILE_ID'])
			->where('DATE_CREATE', '<', $this->dateExpired)
			->whereIn('SOURCE', self::SOURCE_MUST_BE_ATTACHED)
			->whereExpr("NOT EXISTS ({$subQuery->getQuery()})", ['DISK_FILE_ID'])
			->setLimit(self::LIMIT_SELECT_UNATTACHED_FILES)
			->fetchAll()
		;

		$diskFilesIds = array_column($unattachedFiles, 'DISK_FILE_ID');

		if (empty($diskFilesIds))
		{
			return;
		}

		$diskFiles = File::getModelList(['filter' => Query::filter()->whereIn('ID', $diskFilesIds)]);

		foreach ($diskFiles as $diskFile)
		{
			$this->deleteDiskFile($diskFile);
		}
	}

	/**
	 * A source nothing ever attaches goes by age alone, and its row leaves only together with its
	 * file: the row is the only handle the file is found by, so a row dropped over a file that
	 * stayed leaves the record in the storage of its author forever. A file already gone counts as
	 * deleted - its row has nothing left to point at.
	 *
	 * A file the disk refuses to delete (an exclusive lock, an audit that did not go through) would
	 * otherwise hold its place in every page of the sweep forever. The oldest rows are taken first,
	 * so such a row goes back to the tail of the queue instead: its DATE_CREATE moves to the current
	 * moment, the window of the sweep stops taking it for an hour and the rows behind it get their
	 * turn. The row keeps the only handle to the file, so the next runs try the deletion again.
	 */
	protected function deleteExpiredBySource(): void
	{
		$expiredRows = FileTemporaryTable::query()
			->setSelect(['ID', 'DISK_FILE_ID'])
			->where('DATE_CREATE', '<', $this->dateExpiredBySource)
			->whereIn('SOURCE', self::SOURCE_MUST_BE_DELETED_BY_AGE)
			->setOrder(['DATE_CREATE' => 'ASC', 'ID' => 'ASC'])
			->setLimit(static::LIMIT_SELECT_EXPIRED_BY_AGE_FILES)
			->fetchAll()
		;

		if (empty($expiredRows))
		{
			return;
		}

		$rowsByDiskFileId = [];
		foreach ($expiredRows as $expiredRow)
		{
			$rowsByDiskFileId[(int)$expiredRow['DISK_FILE_ID']][] = $expiredRow;
		}

		$diskFiles = File::getModelList([
			'filter' => Query::filter()->whereIn('ID', array_keys($rowsByDiskFileId)),
		]);

		$postponedRowIds = [];

		foreach ($diskFiles as $diskFile)
		{
			$diskFileId = (int)$diskFile->getId();

			if ($this->deleteDiskFile($diskFile))
			{
				continue;
			}

			$this->getLogger()?->warning(
				'Temporary file is not deleted, its row goes to the tail of the sweep',
				['diskFileId' => $diskFileId],
			);

			$postponedRowIds = array_merge(
				$postponedRowIds,
				array_column($rowsByDiskFileId[$diskFileId] ?? [], 'ID'),
			);
			unset($rowsByDiskFileId[$diskFileId]);
		}

		$this->postponeRows($postponedRowIds);

		$deletedRowIds = array_map(
			static fn(array $row): int => (int)$row['ID'],
			array_merge([], ...array_values($rowsByDiskFileId)),
		);

		if (empty($deletedRowIds))
		{
			return;
		}

		FileTemporaryTable::deleteByFilter(['@ID' => $deletedRowIds]);
	}

	/**
	 * Sources swept by age keep their rows until their files are gone. The sweep by age takes a
	 * page of rows at a time, so a tail longer than that page lives past its own expiry: dropping
	 * it here by the twelve-hour border would take away the only handle its files are found by.
	 */
	protected function cleanExpired(): void
	{
		FileTemporaryTable::deleteByFilter([
			'<DATE_CREATE' => $this->dateExpired,
			'!@SOURCE' => self::SOURCE_MUST_BE_DELETED_BY_AGE,
		]);
	}

	protected function deleteDiskFile(File $diskFile): bool
	{
		return $diskFile->delete(SystemUser::SYSTEM_USER_ID);
	}

	/**
	 * @param int[]|string[] $rowIds
	 */
	protected function postponeRows(array $rowIds): void
	{
		if (empty($rowIds))
		{
			return;
		}

		FileTemporaryTable::updateMulti(
			array_map('intval', $rowIds),
			['DATE_CREATE' => new DateTime()],
			true,
		);
	}

	protected function getLogger(): ?LoggerInterface
	{
		return (new LoggerFactory())->createById(self::LOGGER_ID, [], false);
	}
}