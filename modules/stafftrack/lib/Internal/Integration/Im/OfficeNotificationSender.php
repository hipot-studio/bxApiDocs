<?php

namespace Bitrix\StaffTrack\Internal\Integration\Im;

interface OfficeNotificationSender
{
	/**
	 * @param \Closure(?string): string $message the text of the bell, BB-codes allowed
	 * @param \Closure(?string): string $plainMessage the text of the push and the mail
	 * @param string|null $link the card of the office, null for none
	 * @return bool false when the notification was not delivered
	 */
	public function send(
		int $recipientId,
		int $officeId,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool;
}
