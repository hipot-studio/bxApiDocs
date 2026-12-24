<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\Integration\UI\FileUploaderController\DatasetUploaderController;
use Bitrix\BIConnector\Superset\Logger\AiToolsLogger;
use Bitrix\Disk\File;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Error;
use Bitrix\Main\FileTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * Reads a CSV file of Disk through a copy private to the current process: the copy is checked, hashed and
 * passed to the reader, then deleted, so every call sees the bytes it hashed and nothing is kept between calls.
 */
class DiskCsvFile
{
	public function __construct(private readonly ?string $directory = null)
	{
	}

	/**
	 * @param \Closure(string $path, string $sha256): Result $read
	 */
	public function withCopy(
		CallerContext $caller,
		string $fileReference,
		#[\SensitiveParameter] \Closure $read,
	): Result
	{
		$copy = null;
		try
		{
			$file = $this->load($caller, $fileReference);
			if ($file === null)
			{
				return $this->refused();
			}
			$copy = $this->copy((int)$file->getFileId());
			if ($copy === null || !$this->isCsv($copy))
			{
				return $this->refused();
			}

			return $read($copy, hash_file('sha256', $copy));
		}
		catch (\Throwable $exception)
		{
			AiToolsLogger::logErrors([new Error('Disk CSV read failed.')], [
				'correlationId' => $caller->correlationId, 'cause' => 'disk_csv', 'exception' => $exception::class,
			]);

			return $this->refused()->setData(['status' => 'failed', 'correlationId' => $caller->correlationId]);
		}
		finally
		{
			if ($copy !== null && is_file($copy))
			{
				unlink($copy);
			}
		}
	}

	private function load(CallerContext $caller, string $fileReference): ?File
	{
		if (
			preg_match('~\A[1-9][0-9]*\z~', $fileReference) !== 1 || (string)(int)$fileReference !== $fileReference
			|| !Loader::includeModule('disk') || !Loader::includeModule('ui')
		)
		{
			return null;
		}
		$file = File::loadById((int)$fileReference);
		if ($file === null || (int)$file->getType() !== ObjectTable::TYPE_FILE || $file->isDeleted())
		{
			return null;
		}
		$storage = $file->getStorage();
		if (
			$storage === null || !$file->canRead($storage->getSecurityContext($caller->userId))
			|| strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) !== 'csv'
			|| $file->getSize() <= 0 || $file->getSize() > $this->maxFileSize()
		)
		{
			return null;
		}

		return $file;
	}

	private function copy(int $fileId): ?string
	{
		$stored = FileTable::query()->setSelect(['ID', 'HANDLER_ID'])->where('ID', $fileId)->fetchObject();
		if ($stored === null)
		{
			return null;
		}
		$source = \CFile::MakeFileArray($fileId);
		$path = is_array($source) && is_string($source['tmp_name'] ?? null) ? $source['tmp_name'] : null;
		try
		{
			if ($path === null || str_contains($path, '://') || !is_file($path) || !is_readable($path))
			{
				return null;
			}
			$copy = tempnam($this->directory ?? sys_get_temp_dir(), 'bi_dc_csv_');
			if ($copy === false)
			{
				throw new \RuntimeException('Temporary file is unavailable.');
			}
			if (!copy($path, $copy))
			{
				unlink($copy);

				throw new \RuntimeException('Disk file could not be copied.');
			}

			return $copy;
		}
		finally
		{
			// A file of a cloud storage is downloaded to a temporary path of its own.
			if ($path !== null && $stored->get('HANDLER_ID') > 0 && is_file($path))
			{
				unlink($path);
			}
		}
	}

	private function isCsv(#[\SensitiveParameter] string $path): bool
	{
		$size = filesize($path);
		if ($size === false || $size === 0 || $size > $this->maxFileSize())
		{
			return false;
		}
		$type = function_exists('mime_content_type')
			? \CFile::GetContentType($path, true) : 'application/octet-stream'
		;
		// The type guessed from content takes a CSV row like "[] started" or a JSON document named .csv for JSON.
		if (!in_array($type, [
			'text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream',
			'application/json',
		], true))
		{
			return false;
		}
		$handle = fopen($path, 'rb');
		try
		{
			$prefix = fread($handle, 65536);
			$encoding = match (substr($prefix, 0, 2)) {
				"\xFF\xFE" => 'UTF-16LE',
				"\xFE\xFF" => 'UTF-16BE',
				default => null,
			};
			$block = $prefix;
			do
			{
				$text = $encoding === null ? $block : mb_convert_encoding($block, 'UTF-8', $encoding);
				if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1)
				{
					return false;
				}
				$block = fread($handle, 65536);
			}
			while ($block !== '' && $block !== false);
		}
		finally
		{
			fclose($handle);
		}
		$prefix = $encoding === null ? $prefix : mb_convert_encoding($prefix, 'UTF-8', $encoding);
		$prefix = ltrim(str_starts_with($prefix, "\xEF\xBB\xBF") ? substr($prefix, 3) : $prefix);
		// A JSON document named .csv is read by the common reader, as the form does; only markup is refused here.
		return !(
			$prefix === ''
			|| preg_match('/^<(?:(?:!doctype|html|head|body|script|svg)\b|\?)/i', $prefix) === 1
			|| preg_match('/^<([a-z][a-z0-9]*)\b[^>]*>.*<\/\1\s*>/is', $prefix) === 1
		);
	}

	private function maxFileSize(): int
	{
		return (new DatasetUploaderController())->getConfiguration()->getMaxFileSize() ?? PHP_INT_MAX;
	}

	private function refused(): Result
	{
		return (new Result())->addError(new Error('Input is unavailable.', DataConnectionError::ERROR_UNAVAILABLE));
	}
}
