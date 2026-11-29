<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Puts the bytes the Markdown editor sent into the upload folder as a file ready to become a version.
 *
 * A failure is one error with the code of its stage and a raw text: the warnings of the step and the state of the
 * folders involved. The text may carry paths and names; {@see WriteFailureLogger} masks it.
 */
class ContentStager
{
	public const STAGE_TEMP_FILE = 'prepare_temp_file';
	public const STAGE_UPLOAD = 'prepare_stage';

	private const MIME_TYPE = 'text/markdown';
	private const TEMPORARY_PREFIX = 'disk-md-save-';
	private const CAUGHT_LEVELS = E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE;

	private readonly \Closure $writeTemporary;
	private readonly \Closure $saveFile;

	/**
	 * @param callable(string): (string|false)|null $writeTemporary the path of the temporary file with the bytes
	 * @param callable(array): int|null $saveFile the id of the staged file, <= 0 on a refusal
	 */
	public function __construct(?callable $writeTemporary = null, ?callable $saveFile = null)
	{
		$this->writeTemporary = $writeTemporary !== null
			? \Closure::fromCallable($writeTemporary)
			: self::writeTemporaryFile(...)
		;
		$this->saveFile = $saveFile !== null
			? \Closure::fromCallable($saveFile)
			: static fn(array $fileArray): int => (int)\CFile::saveFile(
				$fileArray,
				Driver::INTERNAL_MODULE_ID,
				true,
				true,
			)
		;
	}

	/**
	 * On success the caller owns the temporary file and the staged file.
	 *
	 * @return Result data: 'temporaryFile' string, 'stagedFileId' int, 'stagedFileArray' array
	 */
	public function prepare(string $bytes, File $file): Result
	{
		$size = strlen($bytes);
		$warnings = [];
		$temporaryFile = null;
		$stagedFileId = 0;
		$prepared = false;
		try
		{
			$temporaryFile = $this->catchWarnings(fn(): mixed => ($this->writeTemporary)($bytes), $warnings);
			if (!is_string($temporaryFile) || $temporaryFile === '')
			{
				$temporaryFile = null;

				return $this->fail(self::STAGE_TEMP_FILE, $warnings);
			}

			$stagedFileArray = $this->catchWarnings(
				function () use ($temporaryFile, $file, $size, &$stagedFileId): array|false {
					$stagedFileId = $this->stage($temporaryFile, $file, $size);

					return $stagedFileId > 0 ? \CFile::getFileArray($stagedFileId) : false;
				},
				$warnings,
			);
			if (!$stagedFileArray)
			{
				return $this->fail(self::STAGE_UPLOAD, $warnings);
			}
			$stagedFileArray['FILE_SIZE'] = $size;
			$prepared = true;

			return (new Result())->setData([
				'temporaryFile' => $temporaryFile,
				'stagedFileId' => $stagedFileId,
				'stagedFileArray' => $stagedFileArray,
			]);
		}
		finally
		{
			if (!$prepared)
			{
				if ($stagedFileId > 0)
				{
					\CFile::delete($stagedFileId);
				}
				if ($temporaryFile !== null && is_file($temporaryFile))
				{
					unlink($temporaryFile);
				}
			}
		}
	}

	private function stage(string $path, File $file, int $size): int
	{
		$fileArray = \CFile::makeFileArray($path);
		if (!is_array($fileArray))
		{
			return 0;
		}
		$fileArray['name'] = $file->getName();
		$fileArray['type'] = self::MIME_TYPE;
		$fileArray['size'] = $size;
		// The clouds module takes the size of an empty upload from here.
		$fileArray['file_size'] = $size;
		$fileArray['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;

		return (int)($this->saveFile)($fileArray);
	}

	/**
	 * @param string[] $warnings gets the text of every warning the step raised
	 */
	private function catchWarnings(callable $step, array &$warnings): mixed
	{
		$previous = null;
		$previous = set_error_handler(
			static function (int $level, string $message, string $file = '', int $line = 0) use (
				&$warnings,
				&$previous,
			): bool {
				if ($level & self::CAUGHT_LEVELS)
				{
					$warnings[] = $message;

					return true;
				}

				return is_callable($previous) && (bool)$previous($level, $message, $file, $line);
			}
		);
		try
		{
			return $step();
		}
		finally
		{
			restore_error_handler();
		}
	}

	/**
	 * @param string[] $warnings
	 */
	private function fail(string $stage, array $warnings): Result
	{
		$warnings[] = $this->describeFolders();

		return (new Result())->addError(new Error(implode('; ', $warnings), $stage));
	}

	/**
	 * The state of the folders as facts with no path in them.
	 */
	private function describeFolders(): string
	{
		$uploadDir = rtrim((string)Application::getDocumentRoot(), '/')
			. '/' . Option::get('main', 'upload_dir', 'upload')
		;
		$folders = [
			'tempDir' => sys_get_temp_dir(),
			'uploadDir' => $uploadDir,
			'uploadDiskDir' => $uploadDir . '/' . Driver::INTERNAL_MODULE_ID,
		];

		clearstatcache();
		$facts = [];
		foreach ($folders as $name => $path)
		{
			$state = is_dir($path)
				? 'exists,' . (is_writable($path) ? 'writable' : 'notWritable')
				: 'missing'
			;
			$facts[] = $name . '=' . $state;
		}

		return implode('; ', $facts);
	}

	private static function writeTemporaryFile(string $bytes): string|false
	{
		$path = tempnam(sys_get_temp_dir(), self::TEMPORARY_PREFIX);
		if (!is_string($path))
		{
			return false;
		}
		if (file_put_contents($path, $bytes) === false)
		{
			if (is_file($path))
			{
				unlink($path);
			}

			return false;
		}

		return $path;
	}
}
