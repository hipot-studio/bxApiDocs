<?php

namespace Bitrix\StaffTrack\Internal\Integration\Im;

interface PortalNotificationSender
{
	/**
	 * @param \Closure(?string): string $message
	 * @param \Closure(?string): string $plainMessage
	 */
	public function sendToUser(
		int $recipientId,
		string $subTag,
		\Closure $message,
		\Closure $plainMessage,
		?string $link,
	): bool;
}
