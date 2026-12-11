<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Im;

use Bitrix\Main\Loader;

class SystemNotificationSender
{
	public function isAvailable(): bool
	{
		return $this->includeModule();
	}

	public function send(int $recipientId, string $event, \Closure $message): void
	{
		$this->notify([
			'TO_USER_ID' => $recipientId,
			'FROM_USER_ID' => 0,
			'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
			'NOTIFY_MODULE' => 'rest',
			'NOTIFY_EVENT' => $event,
			'NOTIFY_MESSAGE' => $message,
		]);
	}

	protected function includeModule(): bool
	{
		return Loader::includeModule('im');
	}

	protected function notify(array $fields): void
	{
		\CIMNotify::Add($fields);
	}
}
