<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Clients;

use Bitrix\Main\Result;

interface DeliveryNudgeClientInterface
{
	public const FILE_RESTORED = 'file_restored';
	public const FILE_DELETED = 'file_deleted';

	/** The deadline is measured in monotonic seconds. */
	public function nudgeDeliveries(string $hostDocKey, string $event, float $deadline): Result;
}
