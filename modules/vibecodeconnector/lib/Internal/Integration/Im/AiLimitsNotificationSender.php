<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Im;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class AiLimitsNotificationSender
{
	public function send(
		int $actorId,
		int $recipientId,
		string $requestId,
		bool $exhausted,
		bool $canReset,
		string $url,
	): bool
	{
		if ($url === '' || !Loader::includeModule('im'))
		{
			return false;
		}
		$key = 'VIBECODECONNECTOR_AI_LIMITS_NOTIFICATION_' . ($exhausted ? 'EXHAUSTED' : 'WARNING')
			. ($canReset ? '_RESET' : '');
		$message = static fn(?string $languageId = null): ?string => Loc::getMessage($key, [
			'#BR#' => "\n",
			'[link]' => '[URL=' . $url . ']',
			'[/link]' => '[/URL]',
		], $languageId);

		return $this->sendNotification([
			'TO_USER_ID' => $recipientId,
			'FROM_USER_ID' => $actorId,
			'NOTIFY_TYPE' => IM_NOTIFY_FROM,
			'NOTIFY_MODULE' => 'vibecodeconnector',
			'NOTIFY_EVENT' => 'ai_limits_company_request',
			'NOTIFY_TAG' => 'VCC_AI_LIMITS_' . $actorId . '_' . $requestId . '_' . $recipientId,
			'NOTIFY_MESSAGE' => $message,
			'NOTIFY_MESSAGE_OUT' => $message,
			'PARAMS' => [
				'COMPONENT_ID' => 'DefaultEntity',
				'COMPONENT_PARAMS' => ['SUBJECT' => '#AUTHOR#', 'PLAIN_TEXT' => $message],
			],
		]);
	}

	protected function sendNotification(array $fields): bool
	{
		return (bool)\CIMNotify::Add($fields);
	}
}
