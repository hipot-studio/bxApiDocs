<?php

namespace Bitrix\Main\Localization;

use Bitrix\Main;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\IO;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Localization\Internal\JsLangFileCodec;
use Bitrix\Main\Localization\Internal\LangFileCodec;
use Bitrix\Main\Localization\Internal\PhpLangFileCodec;
use Bitrix\Main\Result;

/**
 * Language file of messages, stored as a PHP file or as a JS file of the same name:
 * <ext>/lang/de/config.php or <ext>/lang/de/config.js.
 * The file is identified by its PHP path whatever format it is stored in.
 * If both files exist, the JS file is used: a translation delivered as JS replaces the PHP file left
 * by an earlier version. A foreign script does not, the PHP file is used then.
 * Messages are read without executing the file.
 * A script other than a JS language file in place of the JS file cannot be read, and it is never
 * overwritten, deleted or listed.
 */
final class LangFile
{
	public const ERROR_INVALID_MESSAGES = 'LANG_FILE_INVALID_MESSAGES';
	public const ERROR_WRITE = 'LANG_FILE_WRITE';
	public const ERROR_DELETE = 'LANG_FILE_DELETE';

	private const SOURCE_LANGUAGE = 'ru';

	private ?LangFileFormat $format = null;
	private bool $isFormatDetected = false;
	/** Only a PHP path has the JS counterpart. */
	private readonly ?string $jsPath;

	private function __construct(
		private readonly string $path,
		private readonly string $language,
		private readonly string $sourcePath,
	)
	{
		$this->jsPath = str_ends_with($path, '.php') ? substr($path, 0, -4) . '.js' : null;
	}

	/**
	 * Returns the language file by its PHP path. The path is moved into the translation repository if it is used,
	 * the same way as Loc does when it loads messages.
	 *
	 * @param string $path PHP path of the language file, e.g. <ext>/lang/de/config.php.
	 * @param string $language Language of the file.
	 * @param bool $normalize False only for the path already normalized by IO\Path::normalize().
	 * @return self
	 */
	public static function get(string $path, string $language, bool $normalize = true): self
	{
		if ($normalize)
		{
			$path = Path::normalize($path);
		}

		$repositoryPath = Translation::convertLangPath($path, $language);
		if ($repositoryPath !== $path)
		{
			$repositoryPath = Path::normalize($repositoryPath);
		}

		return new self($repositoryPath, $language, $path);
	}

	/**
	 * Returns the language file stored in the physical file: a PHP file or a JS language file.
	 *
	 * @param string $path Path of the stored file.
	 * @param string $language Language of the file.
	 * @return self|null Null if the path is neither a PHP file nor a JS language file.
	 */
	public static function getByPhysicalPath(string $path, string $language): ?self
	{
		$path = Path::normalize($path);
		if (str_ends_with($path, '.php'))
		{
			return new self($path, $language, $path);
		}

		$phpPath = self::getPhpPathOfJs($path);
		if ($phpPath === null || !self::isJsLangFile($path))
		{
			return null;
		}

		return new self($phpPath, $language, $phpPath);
	}

	/**
	 * Returns language files of the folder, not including subfolders, ordered by PHP paths.
	 * Scripts other than JS language files are skipped.
	 *
	 * @param string $folder Physical path of the folder.
	 * @param string $language Language of the files.
	 * @return self[]
	 */
	public static function getListInFolder(string $folder, string $language): array
	{
		$folder = Path::normalize($folder);
		$names = is_dir($folder) ? scandir($folder) : false;
		if ($names === false)
		{
			return [];
		}

		$files = [];
		foreach ($names as $name)
		{
			$path = $folder . '/' . $name;
			$file = is_file($path) ? self::getByPhysicalPath($path, $language) : null;
			if ($file !== null)
			{
				$files[$file->getPath()] = $file;
			}
		}
		ksort($files, SORT_STRING);

		return array_values($files);
	}

	/**
	 * Returns the PHP path of the file, in the translation repository if it is used.
	 *
	 * @return string
	 */
	public function getPath(): string
	{
		return $this->path;
	}

	/**
	 * Returns the language of the file.
	 *
	 * @return string
	 */
	public function getLanguage(): string
	{
		return $this->language;
	}

	/**
	 * Returns the format the file is stored in.
	 *
	 * @return LangFileFormat|null Null if the file does not exist.
	 */
	public function getFormat(): ?LangFileFormat
	{
		if (!$this->isFormatDetected)
		{
			$this->format = $this->detectFormat();
			$this->isFormatDetected = true;
		}

		return $this->format;
	}

	/**
	 * Checks that the file is stored in any format.
	 *
	 * @return bool
	 */
	public function exists(): bool
	{
		return $this->getFormat() !== null;
	}

	/**
	 * Returns the path of the stored file or, if the file does not exist, of the file write() would create.
	 *
	 * @return string
	 */
	public function getPhysicalPath(): string
	{
		return match ($this->getFormat())
		{
			LangFileFormat::Php => $this->path,
			LangFileFormat::Js => $this->jsPath,
			null => $this->getNewFilePath(),
		};
	}

	/**
	 * Checks that the file is in the translation or the developer repository instead of the site folders.
	 *
	 * @return bool
	 */
	public function isInRepository(): bool
	{
		$repositories = [Translation::getTranslationRepositoryPath(), Translation::getDeveloperRepositoryPath()];
		foreach ($repositories as $repository)
		{
			if ($repository !== null && str_starts_with($this->path, $repository . '/'))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns messages defined in the file. The file is parsed, never executed,
	 * so messages of the files it includes are not returned.
	 *
	 * @return array|null Message texts by codes, empty if the file does not exist.
	 * 	Null if the file cannot be read or has code other than message definitions.
	 */
	public function read(): ?array
	{
		$format = $this->getFormat();
		if ($format === null)
		{
			return [];
		}

		$content = file_get_contents($this->getPhysicalPath());
		if ($content === false)
		{
			return null;
		}

		return self::getCodec($format)->decode($content);
	}

	/**
	 * Replaces messages of the file. The file keeps its format; a new file gets the format of the file
	 * of the source language (ru) with the same name, or PHP. A foreign script in place of the JS file
	 * is kept, the messages are written into the PHP file.
	 *
	 * @param array $messages Message texts by codes.
	 * @return Result
	 */
	public function write(array $messages): Result
	{
		$result = new Result();
		$path = $this->getPhysicalPath();
		if ($path === $this->jsPath && $this->getFormat() === LangFileFormat::Js && !self::isJsLangFile($path))
		{
			$path = $this->path;
		}
		$format = $path === $this->jsPath ? LangFileFormat::Js : LangFileFormat::Php;

		try
		{
			$content = self::getCodec($format)->encode($messages);
		}
		catch (ArgumentException $exception)
		{
			return $result->addError(new Error($exception->getMessage(), self::ERROR_INVALID_MESSAGES));
		}

		try
		{
			$isWritten = (new IO\File($path))->putContents($content) !== false;
		}
		catch (IO\IoException|\ErrorException)
		{
			$isWritten = false;
		}
		$this->resetFormat();

		if (!$isWritten)
		{
			return $result->addError(new Error("Couldn't write language file '{$path}'.", self::ERROR_WRITE));
		}
		Main\Application::resetAccelerator($path);

		return $result;
	}

	/**
	 * Deletes the file in all formats. A script other than a JS language file is kept.
	 *
	 * @return Result
	 */
	public function delete(): Result
	{
		$result = new Result();

		$paths = [$this->path];
		if ($this->jsPath !== null && self::isJsLangFile($this->jsPath))
		{
			$paths[] = $this->jsPath;
		}

		foreach ($paths as $path)
		{
			if (is_file($path) && !@unlink($path))
			{
				$result->addError(new Error("Couldn't delete language file '{$path}'.", self::ERROR_DELETE));
			}
			Main\Application::resetAccelerator($path);
		}
		$this->resetFormat();

		return $result;
	}

	private function detectFormat(): ?LangFileFormat
	{
		// Loc detects the format on every hit, so the JS file is read only when both files exist
		$hasJsFile = $this->jsPath !== null && file_exists($this->jsPath);
		if (!file_exists($this->path))
		{
			return $hasJsFile ? LangFileFormat::Js : null;
		}

		return $hasJsFile && self::isJsLangFile($this->jsPath) ? LangFileFormat::Js : LangFileFormat::Php;
	}

	private function getNewFilePath(): string
	{
		// a foreign script in place of the JS file is never overwritten
		if ($this->jsPath === null || file_exists($this->jsPath) || is_link($this->jsPath))
		{
			return $this->path;
		}

		return $this->getSourceLanguageFile()?->getFormat() === LangFileFormat::Js ? $this->jsPath : $this->path;
	}

	private function getSourceLanguageFile(): ?self
	{
		$folder = '/lang/' . $this->language . '/';
		$position = strrpos($this->sourcePath, $folder);
		if ($this->language === self::SOURCE_LANGUAGE || $position === false)
		{
			return null;
		}

		$path = substr_replace($this->sourcePath, '/lang/' . self::SOURCE_LANGUAGE . '/', $position, strlen($folder));

		return self::get($path, self::SOURCE_LANGUAGE);
	}

	private function resetFormat(): void
	{
		$this->format = null;
		$this->isFormatDetected = false;
	}

	private static function getPhpPathOfJs(string $path): ?string
	{
		return str_ends_with($path, '.js') ? substr($path, 0, -3) . '.php' : null;
	}

	private static function isJsLangFile(string $path): bool
	{
		if (!str_ends_with($path, '.js') || !is_file($path))
		{
			return false;
		}

		// the whole content is checked: a script may start as a language file and go on with other code
		$content = file_get_contents($path);

		return $content !== false && self::getCodec(LangFileFormat::Js)->decode($content) !== null;
	}

	private static function getCodec(LangFileFormat $format): LangFileCodec
	{
		static $codecs = [];

		return $codecs[$format->value] ??= match ($format)
		{
			LangFileFormat::Php => new PhpLangFileCodec(),
			LangFileFormat::Js => new JsLangFileCodec(),
		};
	}
}
