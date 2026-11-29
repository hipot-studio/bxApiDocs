<?php

namespace Bitrix\Sign\Operation\Rest;

use Bitrix\Main;
use Bitrix\Main\IO\Path;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignDocumentFile;
use Bitrix\Sign\Result\Result;

/**
 * Accepts the same formats as the blank upload (see BlankFileExtension::ALLOWED).
 */
final class ValidateDocumentSendFile implements Contract\Operation
{
	private const FILE_TYPES_BY_EXTENSION = [
		'pdf' => ['application/pdf'],
		'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
		'doc' => ['application/msword'],
		'rtf' => ['application/rtf', 'text/rtf'],
		'odt' => ['application/vnd.oasis.opendocument.text'],
		'jpg' => ['image/jpeg'],
		'jpeg' => ['image/jpeg'],
		'png' => ['image/png'],
	];

	public function __construct(
		private readonly SignDocumentFile $file,
	)
	{
	}

	/**
	 * @return list<string>
	 */
	public static function getAllowedExtensions(): array
	{
		return array_keys(self::FILE_TYPES_BY_EXTENSION);
	}

	public function launch(): Main\Result
	{
		$fileType = (string)$this->file->getFileType();
		$fileName = (string)$this->file->getFileName();

		if (!in_array($fileType, array_merge(...array_values(self::FILE_TYPES_BY_EXTENSION)), true))
		{
			return Result::createByErrorData(message: '[files] The specified file type is not supported.');
		}
		if (!Path::validateFilename($fileName))
		{
			return Result::createByErrorData(message: '[files] Invalid file name.');
		}

		$fileExtension = mb_strtolower(Path::getExtension($fileName));
		if ($fileExtension === '')
		{
			return Result::createByErrorData(message: '[files] Invalid file name. File extension is not specified.');
		}
		if (!isset(self::FILE_TYPES_BY_EXTENSION[$fileExtension]))
		{
			return Result::createByErrorData(message: '[files] The specified file extension is not supported.');
		}
		if (!in_array($fileType, self::FILE_TYPES_BY_EXTENSION[$fileExtension], true))
		{
			return Result::createByErrorData(message: '[files] The specified file type does not match the file extension.');
		}

		return new Main\Result();
	}
}
