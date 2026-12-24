<?php

namespace Bitrix\Disk\Search;


use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Configuration;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Public\Enum\ContentEncryptionState;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\ModuleManager;

final class ContentManager
{
	private const PROHIBITED_CONTENT_INDEXING_MIME_TYPES_BY_EXTENSION = [
		'xls' => [
			'application/cdfv2',
		],
	];
	private const PLAIN_TEXT_EXTENSION = 'txt';
	// The beginning of a well-formed UTF-8 character without its last bytes (Unicode, table 3-7).
	private const INCOMPLETE_UTF8_CHARACTER_AT_END = '/(?:
		[\xC2-\xF4]
		|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]
		|(?:\xF0[\x90-\xBF]|[\xF1-\xF3][\x80-\xBF]|\xF4[\x80-\x8F])[\x80-\xBF]?
	)\z/x';
	private const MAX_INCOMPLETE_UTF8_BYTES = 3;

	/** @var  ErrorCollection */
	protected $errorCollection;

	/**
	 * Constructor IndexManager.
	 */
	public function __construct()
	{
		$this->errorCollection = new ErrorCollection();
	}

	/**
	 * Returns text content of object.
	 * If object is folder, then returns only name of folder. @see getFolderContent();
	 * If object is file, then returns content of document and name of file. @see getFileContent();
	 *
	 * @param BaseObject $object File or Folder.
	 * @param array|null $options Custom options.
	 *
	 * @return string
	 * @throws ArgumentNullException
	 * @throws ArgumentOutOfRangeException
	 */
	public function getObjectContent(BaseObject $object, ?array $options = null)
	{
		if($object instanceof File)
		{
			return $this->getFileContent($object, $options);
		}
		if($object instanceof Folder)
		{
			return $this->getFolderContent($object);
		}

		return '';
	}

	/**
	 * Returns content of folder.
	 * Now it is only folder name.
	 * @param Folder $folder Folder.
	 * @return string
	 */
	public function getFolderContent(Folder $folder)
	{
		return strip_tags($folder->getName()) . "\r\n";
	}

	/**
	 * Returns content of file. If it is office document, then manager try to extract text from document.
	 *
	 * @param File $file File.
	 * @param array|null $options
	 *
	 * @return string
	 * @throws ArgumentNullException
	 * @throws ArgumentOutOfRangeException
	 */
	public function getFileContent(File $file, ?array $options = null)
	{
		static $maxFileSize = null;
		if(!isset($maxFileSize))
		{
			$maxFileSize = (int)Configuration::getMaxFileSizeForIndex();
		}

		$searchData = '';
		$searchData .= strip_tags($file->getName()) . "\r\n";

		if(
			($maxFileSize > 0 && $file->getSize() > $maxFileSize)
			|| !empty($options['withoutBody'])
		)
		{
			return $searchData;
		}

		$searchDataFile = [];
		$fileArray = null;

		// The text of a document encrypted with a password cannot be read without the password.
		if ($file->isPasswordProtected())
		{
			return $searchData;
		}

		//improve work with s3
		if(!ModuleManager::isModuleInstalled('bitrix24') || TypeFile::isDocument($file))
		{
			$fileArray = \CFile::makeFileArray($file->getFileId());
		}

		if($fileArray && $fileArray['tmp_name'])
		{
			$encryptionState = File::getContentEncryptionResolver()->resolve($file, (string)$fileArray['tmp_name']);
			if ($encryptionState === ContentEncryptionState::Encrypted)
			{
				return $searchData;
			}

			$isContentIndexingProhibited = !empty($fileArray['type'])
				&& $this->isIndexingProhibitedForMimeType($file, $fileArray['type']);

			if ($isContentIndexingProhibited)
			{
				return $searchData;
			}

			$fileAbsPath = \CBXVirtualIo::getInstance()->getLogicalName($fileArray['tmp_name']);
			foreach(GetModuleEvents('search', 'OnSearchGetFileContent', true) as $event)
			{
				if($searchDataFile = executeModuleEventEx($event, [$fileAbsPath, $file->getExtension()]))
				{
					break;
				}
			}

			if (is_array($searchDataFile))
			{
				return $searchData . "\r\n" . $searchDataFile['CONTENT'];
			}

			$plainText = $this->getPlainTextContent($file, (string)$fileArray['tmp_name']);

			return $plainText === null ? $searchData : $searchData . "\r\n" . $plainText;
		}

		return $searchData;
	}

	/**
	 * Returns the beginning of a UTF-8 text file which no converter has taken, as much of it as the extended index
	 * holds. Null leaves the file indexed by its name, as before: another extension, no positive capacity of the
	 * extended index, text that is not UTF-8 or carries NUL bytes (UTF-16 passes a byte-wise check of UTF-8).
	 *
	 * @param File $file File.
	 * @param string $path Physical path of the file content.
	 *
	 * @return string|null
	 */
	private function getPlainTextContent(File $file, string $path): ?string
	{
		if (mb_strtolower((string)$file->getExtension()) !== self::PLAIN_TEXT_EXTENSION)
		{
			return null;
		}

		$capacity = (int)Configuration::getMaxExtendedIndexSize();
		if ($capacity <= 0 || !is_file($path))
		{
			return null;
		}

		$text = file_get_contents($path, false, null, 0, $capacity);
		if (!is_string($text) || $text === '')
		{
			return null;
		}

		$text = $this->cutToWholeCharacters($text, (int)filesize($path) > strlen($text));
		if ($text === null || str_contains($text, "\0"))
		{
			return null;
		}

		return $text;
	}

	/**
	 * Returns the text if it is UTF-8. A reading that stops before the end of the file may end inside a valid
	 * character: only such a beginning of a character is dropped, any other bytes that are not UTF-8 give no text.
	 */
	private function cutToWholeCharacters(string $text, bool $isCut): ?string
	{
		if (mb_check_encoding($text, 'UTF-8'))
		{
			return $text;
		}

		$tail = substr($text, -self::MAX_INCOMPLETE_UTF8_BYTES);
		if (!$isCut || preg_match(self::INCOMPLETE_UTF8_CHARACTER_AT_END, $tail, $matches) !== 1)
		{
			return null;
		}

		$wholeCharacters = substr($text, 0, -strlen($matches[0]));
		if ($wholeCharacters === '' || !mb_check_encoding($wholeCharacters, 'UTF-8'))
		{
			return null;
		}

		return $wholeCharacters;
	}

	/**
	 * Checks if file has prohibited mime type for indexing.
	 * @param File $file
	 * @param string $mimeType
	 * @return bool
	 */
	private function isIndexingProhibitedForMimeType(File $file, string $mimeType): bool
	{
		$extension = mb_strtolower($file->getExtension());

		return isset(self::PROHIBITED_CONTENT_INDEXING_MIME_TYPES_BY_EXTENSION[$extension])
			&& in_array($mimeType, self::PROHIBITED_CONTENT_INDEXING_MIME_TYPES_BY_EXTENSION[$extension], true);
	}

	/**
	 * Returns file content which was stored in search index.
	 * @param File $file File.
	 *
	 * @return null|string
	 */
	public function getFileContentFromIndex(File $file)
	{
		$indexManager = Driver::getInstance()->getIndexManager();
		$storedIndex = $indexManager->getStoredIndex($file);

		if (empty($storedIndex['BODY']))
		{
			return null;
		}

		return $storedIndex['BODY'];
	}

	/**
	 * Returns contents of files which were stored in search index.
	 * @param File[] $files Files.
	 *
	 * @return array<int, string> File id => stored content. Files without stored content are omitted.
	 */
	public function getFilesContentFromIndex(array $files): array
	{
		return Driver::getInstance()->getIndexManager()->getStoredBodies($files);
	}
}