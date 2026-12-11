<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use InvalidArgumentException;

final class DiskValueParseResult
{
	public readonly int $occurrenceCount;

	/**
	 * @param list<DiskValueNode> $nodes
	 * @param list<string> $uniqueFileIds
	 * @param list<array{offset: int, length: int, reason: string}> $invalidFragments
	 */
	public function __construct(
		public readonly string $value,
		public readonly array $nodes,
		public readonly array $uniqueFileIds,
		public readonly array $invalidFragments,
	)
	{
		$this->occurrenceCount = count($nodes);
	}

	public function rewriteFileIds(array $fileIdMap): string
	{
		if ($fileIdMap === [] || $this->nodes === [])
		{
			return $this->value;
		}

		$parts = [];
		$offset = 0;
		foreach ($this->nodes as $node)
		{
			if (!array_key_exists($node->fileId, $fileIdMap))
			{
				continue;
			}

			$newFileId = $fileIdMap[$node->fileId];
			if (!is_int($newFileId) || $newFileId <= 0)
			{
				throw new InvalidArgumentException('A replacement file ID must be a positive integer.');
			}

			[$fileIdOffset, $fileIdLength] = $node->getFileIdRange();
			$parts[] = substr($this->value, $offset, $fileIdOffset - $offset);
			$parts[] = (string)$newFileId;
			$offset = $fileIdOffset + $fileIdLength;
		}

		$parts[] = substr($this->value, $offset);

		return implode('', $parts);
	}
}
