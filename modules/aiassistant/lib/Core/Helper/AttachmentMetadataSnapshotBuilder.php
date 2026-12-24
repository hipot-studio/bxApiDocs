<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Helper;

use Bitrix\Disk\File;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ObjectException;

final class AttachmentMetadataSnapshotBuilder
{
	private const DEFAULT_MIME_TYPE = 'application/octet-stream';

	public static function build(File $logicalFile): array
	{
		try
		{
			$source = $logicalFile->getRealObject();
		}
		catch (ObjectException | NotImplementedException)
		{
			return self::buildFallback($logicalFile);
		}

		if (!$source instanceof File)
		{
			return self::buildFallback($logicalFile);
		}

		$rawFile = null;
		try
		{
			$sourceFileId = $source->getFileId();
			$contentVersion = $source->getGlobalContentVersion();
			$rawFile = $source->getFile();
		}
		catch (ObjectException | NotImplementedException)
		{
			return self::buildFallback($logicalFile);
		}

		if (!self::isComplete($sourceFileId, $contentVersion, $rawFile))
		{
			return self::buildFallback($logicalFile, $rawFile);
		}

		return [
			'mime' => $rawFile['CONTENT_TYPE'],
			'size' => (int)$rawFile['FILE_SIZE'],
			'source_file_id' => (int)$sourceFileId,
			'content_version' => (int)$contentVersion,
			'pixel_width' => (int)$rawFile['WIDTH'],
			'pixel_height' => (int)$rawFile['HEIGHT'],
		];
	}

	private static function isComplete(mixed $sourceFileId, mixed $contentVersion, mixed $rawFile): bool
	{
		if (!is_numeric($sourceFileId) || $sourceFileId <= 0)
		{
			return false;
		}

		if (!is_numeric($contentVersion) || $contentVersion < 0)
		{
			return false;
		}

		if (
			!is_array($rawFile)
			|| !isset($rawFile['ID'])
			|| !is_numeric($rawFile['ID'])
			|| (int)$rawFile['ID'] !== (int)$sourceFileId
			|| !isset($rawFile['CONTENT_TYPE'])
			|| !is_string($rawFile['CONTENT_TYPE'])
			|| $rawFile['CONTENT_TYPE'] === ''
		)
		{
			return false;
		}

		foreach (['FILE_SIZE', 'WIDTH', 'HEIGHT'] as $field)
		{
			if (!isset($rawFile[$field]) || !is_numeric($rawFile[$field]) || $rawFile[$field] < 0)
			{
				return false;
			}
		}

		return true;
	}

	private static function buildFallback(File $logicalFile, mixed $rawFile = null): array
	{
		$mimeType = is_array($rawFile)
			? ($rawFile['CONTENT_TYPE'] ?? self::DEFAULT_MIME_TYPE)
			: self::DEFAULT_MIME_TYPE;

		return [
			'mime' => $mimeType,
			'size' => (int)$logicalFile->getSize(),
			'source_file_id' => null,
			'content_version' => null,
			'pixel_width' => null,
			'pixel_height' => null,
		];
	}
}
