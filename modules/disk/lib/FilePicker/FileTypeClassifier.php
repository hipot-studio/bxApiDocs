<?php
declare(strict_types=1);

namespace Bitrix\Disk\FilePicker;

use Bitrix\Disk\Analytics\Enum\DocumentTypeEnum;
use Bitrix\Disk\File;
use Bitrix\Disk\TypeFile;
use Bitrix\Main\Application;
use Bitrix\Main\DB\MysqlCommonConnection;

final class FileTypeClassifier
{
	private const SPREADSHEET_EXTENSIONS = [
		'csv',
		'fods',
		'ods',
		'ots',
		'xls',
		'xlam',
		'xlsb',
		'xlsm',
		'xlsx',
		'xlt',
		'xltm',
		'xltx',
	];

	private const PRESENTATION_EXTENSIONS = [
		'fodp',
		'odp',
		'otp',
		'pot',
		'potm',
		'potx',
		'ppam',
		'pps',
		'ppsm',
		'ppsx',
		'ppt',
		'pptm',
		'pptx',
	];

	private const KNOWN_DOCUMENT_EXTENSIONS = [
		'fodt',
		'html',
		'htm',
		'xml',
		'fb2',
		'djvu',
		'epub',
		'msg',
		'eml',
	];

	public function classify(File $file): string
	{
		return $this->classifyType(mb_strtolower((string)$file->getExtension()), (int)$file->getTypeFile());
	}

	/**
	 * For a file that is not in Disk yet, e.g. an item of a cloud service: the type is taken from the name.
	 */
	public function classifyByName(string $fileName): string
	{
		return $this->classifyType(
			mb_strtolower((string)getFileExtension($fileName)),
			(int)TypeFile::getByFilename($fileName),
		);
	}

	public function isImage(File $file): bool
	{
		return $this->classify($file) === Filter::TYPE_IMAGE;
	}

	/** getSqlExpression() repeats these rules in SQL: a rule changed here changes there too. */
	private function classifyType(string $extension, int $typeFile): string
	{
		$documentType = DocumentTypeEnum::getByExtension($extension);

		return match (true)
		{
			$typeFile === TypeFile::BOARD || $typeFile === TypeFile::FLIPCHART => Filter::TYPE_BOARD,
			$typeFile === TypeFile::IMAGE || $typeFile === TypeFile::VECTOR_IMAGE => Filter::TYPE_IMAGE,
			$typeFile === TypeFile::AUDIO => Filter::TYPE_AUDIO,
			$typeFile === TypeFile::VIDEO => Filter::TYPE_VIDEO,
			$documentType === DocumentTypeEnum::Sheet
				|| \in_array($extension, self::SPREADSHEET_EXTENSIONS, true) => Filter::TYPE_SPREADSHEET,
			$documentType === DocumentTypeEnum::Pres
				|| \in_array($extension, self::PRESENTATION_EXTENSIONS, true) => Filter::TYPE_PRESENTATION,
			$documentType === DocumentTypeEnum::Doc
				|| $typeFile === TypeFile::DOCUMENT
				|| $typeFile === TypeFile::PDF
				|| ($typeFile === TypeFile::KNOWN && $this->isKnownDocumentExtension($extension)) => Filter::TYPE_DOCUMENT,
			default => Filter::TYPE_OTHER,
		};
	}

	/**
	 * A condition of the database that holds for a file exactly when classify() gives it one of the types: the rules
	 * of classify() in their order. No regular expression and no pattern: an extension of the lists is the one
	 * getFileExtension() reads when the name ends with the dot and the extension, once TrimUnsafe() has cut the
	 * trailing dots, slashes, pluses, spaces and zero bytes. No extension of the lists holds a dot or a slash, so the
	 * ends of the name tell them apart, and an end of one length never matches an extension of another. The ends are
	 * compared in the lower case byte by byte: no collation of the database takes other letters for their letters.
	 *
	 * @param string[] $fileTypes the types of Filter
	 * @param string $columnName SQL of the name of the file
	 * @param string $columnTypeFile SQL of the type of the file
	 */
	public function getSqlExpression(array $fileTypes, string $columnName, string $columnTypeFile): string
	{
		if (empty($fileTypes))
		{
			return '1 = 0';
		}

		$connection = Application::getConnection();
		$string = $connection->getSqlHelper()->convertToDbString(...);
		$typeFileIn = static fn(int ...$typeFiles): string => "{$columnTypeFile} IN ("
			. implode(', ', array_unique($typeFiles)) . ')';

		$trailing = ['.', '/', '\\', '+', ' '];
		if ($connection instanceof MysqlCommonConnection)
		{
			// a binary string compares and counts bytes: no byte of these signs is a part of a letter of UTF-8
			$binary = static fn(string $sql): string => "CAST({$sql} AS BINARY)";
			$trailing[] = "\0";
		}
		else
		{
			// a string of PostgreSQL holds no zero byte and compares its letters as they are
			$binary = static fn(string $sql): string => $sql;
		}

		$name = $binary("LOWER({$columnName})");
		$spaced = $name;
		foreach ($trailing as $sign)
		{
			if ($sign !== ' ')
			{
				$spaced = "REPLACE({$spaced}, {$string($sign)}, ' ')";
			}
		}
		$endsWithTrailing = 'RIGHT(' . $binary($columnName) . ', 1) IN ('
			. implode(', ', array_map($string, $trailing)) . ')';
		$trimmed = "LEFT({$name}, CHAR_LENGTH(RTRIM({$spaced})))";
		// a name seldom ends with a sign TrimUnsafe() cuts: the others need its last characters only
		$end = static fn(int $length): string => "CASE WHEN {$endsWithTrailing} THEN RIGHT({$trimmed}, {$length})"
			. ' ELSE ' . $binary("LOWER(RIGHT({$columnName}, {$length}))") . ' END';

		$typeByExtension = [];
		$extensionsByType = [
			Filter::TYPE_SPREADSHEET => [
				...DocumentTypeEnum::Sheet->getExtensions(),
				...self::SPREADSHEET_EXTENSIONS,
			],
			Filter::TYPE_PRESENTATION => [
				...DocumentTypeEnum::Pres->getExtensions(),
				...self::PRESENTATION_EXTENSIONS,
			],
			Filter::TYPE_DOCUMENT => DocumentTypeEnum::Doc->getExtensions(),
		];
		foreach ($extensionsByType as $fileType => $extensions)
		{
			foreach ($extensions as $extension)
			{
				$typeByExtension[$extension] ??= $string($fileType);
			}
		}
		foreach (self::KNOWN_DOCUMENT_EXTENSIONS as $extension)
		{
			$typeByExtension[$extension] ??= 'CASE WHEN '
				. $typeFileIn(TypeFile::DOCUMENT, TypeFile::PDF, TypeFile::KNOWN)
				. " THEN {$string(Filter::TYPE_DOCUMENT)} ELSE {$string(Filter::TYPE_OTHER)} END";
		}

		$typesByLength = [];
		foreach ($typeByExtension as $extension => $type)
		{
			$typesByLength[strlen((string)$extension)]['.' . $extension] = $type;
		}
		ksort($typesByLength);

		$byExtension = "CASE WHEN {$typeFileIn(TypeFile::DOCUMENT, TypeFile::PDF)}"
			. " THEN {$string(Filter::TYPE_DOCUMENT)} ELSE {$string(Filter::TYPE_OTHER)} END";
		foreach ($typesByLength as $length => $types)
		{
			$byEnd = 'CASE ' . $end($length + 1);
			foreach ($types as $ending => $type)
			{
				$byEnd .= " WHEN {$string($ending)} THEN {$type}";
			}
			$byExtension = "{$byEnd} ELSE {$byExtension} END";
		}

		$type = "CASE WHEN {$typeFileIn(TypeFile::BOARD, TypeFile::FLIPCHART)} THEN {$string(Filter::TYPE_BOARD)}"
			. " WHEN {$typeFileIn(TypeFile::IMAGE, TypeFile::VECTOR_IMAGE)} THEN {$string(Filter::TYPE_IMAGE)}"
			. " WHEN {$typeFileIn(TypeFile::AUDIO)} THEN {$string(Filter::TYPE_AUDIO)}"
			. " WHEN {$typeFileIn(TypeFile::VIDEO)} THEN {$string(Filter::TYPE_VIDEO)}"
			. " ELSE {$byExtension} END";

		return "({$type}) IN (" . implode(', ', array_map($string, $fileTypes)) . ')';
	}

	private function isKnownDocumentExtension(string $extension): bool
	{
		return \in_array($extension, self::KNOWN_DOCUMENT_EXTENSIONS, true);
	}
}
