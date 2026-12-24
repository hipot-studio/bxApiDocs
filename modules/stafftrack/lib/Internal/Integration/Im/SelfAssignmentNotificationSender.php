<?php

namespace Bitrix\StaffTrack\Internal\Integration\Im;

interface SelfAssignmentNotificationSender
{
	/**
	 * @param \Closure(?string): string $message
	 * @param \Closure(?string): string $plainMessage
	 */
	public function sendSelfAssigned(
		int $recipientId,
		int $officeId,
		int $employeeId,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool;
}
