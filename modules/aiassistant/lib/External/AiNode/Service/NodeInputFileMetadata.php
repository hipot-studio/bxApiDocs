<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\Main\FileTable;
use Bitrix\Main\Type\DateTime;
use Closure;
use RuntimeException;

final class NodeInputFileMetadata
{
	/** @var Closure(int): ?DateTime */
	private readonly Closure $timestampLoader;

	public function __construct(?Closure $timestampLoader = null)
	{
		$this->timestampLoader = $timestampLoader ?? static function (int $fileId): ?DateTime {
			$row = FileTable::query()
				->setSelect(['TIMESTAMP_X'])
				->where('ID', $fileId)
				->fetch()
			;
			if (!is_array($row))
			{
				return null;
			}

			$timestamp = $row['TIMESTAMP_X'] ?? null;

			return $timestamp instanceof DateTime ? $timestamp : null;
		};
	}

	public function buildContentVersion(array $file): string
	{
		$timestamp = ($this->timestampLoader)((int)($file['ID'] ?? 0));
		if (!$timestamp instanceof DateTime)
		{
			throw new RuntimeException('Input file timestamp is unavailable.');
		}

		return hash('sha256', implode("\0", [
			(string)($file['ID'] ?? ''),
			(string)($file['FILE_SIZE'] ?? ''),
			(string)($file['SUBDIR'] ?? ''),
			(string)($file['FILE_NAME'] ?? ''),
			(string)$timestamp->getTimestamp(),
		]));
	}
}
