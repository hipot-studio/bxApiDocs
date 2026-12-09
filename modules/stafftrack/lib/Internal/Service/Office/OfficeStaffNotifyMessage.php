<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

final class OfficeStaffNotifyMessage extends AbstractMessage
{
	public const QUEUE = 'stafftrack_office_staff_notify';

	/**
	 * @param int[] $userIds
	 */
	public function __construct(
		public readonly int $officeId,
		public readonly string $title,
		public readonly array $userIds,
		public readonly string $siteDir,
	)
	{
	}

	public function sendToQueue(): void
	{
		$this->send(self::QUEUE);
	}
}
