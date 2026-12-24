<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Enum\TreeCopy;

/**
 * State of a background tree copy job. The wire value is persisted to b_disk_tree_copy_job.STATUS.
 *
 * A stopped job is cleaning until its partial copy is dealt with: FINAL_STATUS keeps the status
 * it ends in, failed or cancelled.
 */
enum TreeCopyJobStatus: string
{
	case Running = 'running';
	case Cleaning = 'cleaning';
	case Done = 'done';
	case Failed = 'failed';
	case Cancelled = 'cancelled';

	public function isFinal(): bool
	{
		return $this !== self::Running && $this !== self::Cleaning;
	}

	/**
	 * @return self[]
	 */
	public static function finalCases(): array
	{
		return array_values(array_filter(self::cases(), static fn(self $status): bool => $status->isFinal()));
	}
}
