<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

/**
 * What one tick of the thumbnail dispatcher did, row by row.
 */
final class DispatchReport
{
	public int $sent = 0;
	public int $retried = 0;
	public int $failed = 0;
	public int $done = 0;
	public int $dropped = 0;
	public int $cleaned = 0;
	public bool $stoppedByTime = false;
}
