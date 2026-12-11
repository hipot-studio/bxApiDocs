<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Service;

/**
 * Outcome of AttachmentCloneService::cloneAttachments(). An attachment the user may not read is skipped
 * without an error, so a missing marker alone does not mean a failure: only $failed tells the two apart.
 */
class AttachmentCloneResult
{
	/**
	 * @param array<int|string, string> $markers Old identifier => new file marker, the identifiers passed through included.
	 * @param string[] $created Markers of the files the disk module created for this call.
	 * @param bool $failed The disk module reported an error while copying.
	 */
	public function __construct(
		public readonly array $markers,
		public readonly array $created,
		public readonly bool $failed,
	)
	{

	}
}
