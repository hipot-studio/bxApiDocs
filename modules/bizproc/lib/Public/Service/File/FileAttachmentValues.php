<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

/**
 * Values of a «File» attachment of an activity split by what they are: ids of Disk objects and everything else.
 */
final readonly class FileAttachmentValues
{
	/**
	 * @param list<int> $diskObjectIds ids of Disk objects, positive, without repeats, in the order first seen
	 * @param list<mixed> $otherValues the values parsed as files the way the «File» mode always did, flat;
	 *     empty values are left to the consumer
	 */
	public function __construct(
		public array $diskObjectIds,
		public array $otherValues,
	)
	{
	}
}
