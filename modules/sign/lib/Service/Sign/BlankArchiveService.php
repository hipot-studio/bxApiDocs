<?php

namespace Bitrix\Sign\Service\Sign;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Sign\ArchiveEntry;
use Bitrix\Sign\Result\Service\Sign\CreateBlankArchiveResult;
use Bitrix\Sign\Result\Service\Sign\CreateFileArchiveResult;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Util\Filename;

class BlankArchiveService
{
	// Public because the single file download path answers a vanished file with the same code.
	public const ERROR_CODE_BLANK_FILE_NOT_FOUND = 'BLANK_FILE_NOT_FOUND';

	private const FALLBACK_DOWNLOAD_FILENAME = 'blank';

	private readonly FileArchiveService $fileArchiveService;

	public function __construct(?FileArchiveService $fileArchiveService = null)
	{
		$this->fileArchiveService = $fileArchiveService ?? Container::instance()->getSignFileArchiveService();
	}

	public function createFromBlank(Item\Blank $blank): Main\Result|CreateBlankArchiveResult
	{
		return $this->createFromBlanks([['blank' => $blank, 'entryBaseName' => null]]);
	}

	/**
	 * @param list<array{blank: Item\Blank, entryBaseName: string|null}> $entries
	 */
	public function createFromBlanks(
		array $entries,
		?string $archiveTitle = null,
	): Main\Result|CreateBlankArchiveResult
	{
		$entries = array_values($entries);
		if ($entries === [] || $this->hasBlankWithoutFiles($entries))
		{
			return (new Main\Result())->addError(new Error('Blank has no files', 'BLANK_NO_FILES'));
		}

		$archiveEntries = [];
		foreach ($entries as $entry)
		{
			foreach ($entry['blank']->fileCollection as $file)
			{
				$archiveEntries[] = new ArchiveEntry(
					(int)$file->id,
					Filename::compose($file->name, $entry['entryBaseName'] ?? null),
				);
			}
		}

		$firstBlank = $entries[0]['blank'];
		$result = $this->fileArchiveService->createFromEntries(
			$archiveEntries,
			$archiveTitle ?? $firstBlank->title,
			'blank_' . $firstBlank->id,
			self::FALLBACK_DOWNLOAD_FILENAME,
		);

		if ($result instanceof CreateFileArchiveResult)
		{
			return new CreateBlankArchiveResult($result->filePath, $result->fileName);
		}

		return $this->mapFileArchiveErrors($result);
	}

	/**
	 * @param list<array{blank: Item\Blank, entryBaseName: string|null}> $entries
	 */
	private function hasBlankWithoutFiles(array $entries): bool
	{
		foreach ($entries as $entry)
		{
			$fileCollection = $entry['blank']->fileCollection;
			if ($fileCollection === null || $fileCollection->count() === 0)
			{
				return true;
			}
		}

		return false;
	}

	private function mapFileArchiveErrors(Main\Result $result): Main\Result
	{
		$mapped = new Main\Result();
		foreach ($result->getErrors() as $error)
		{
			$code = $error->getCode();
			if ($code === FileArchiveService::ERROR_CODE_FILE_NOT_FOUND)
			{
				$mapped->addError(new Error('Blank file not found', self::ERROR_CODE_BLANK_FILE_NOT_FOUND));
				continue;
			}

			$mapped->addError($error);
		}

		return $mapped;
	}
}
