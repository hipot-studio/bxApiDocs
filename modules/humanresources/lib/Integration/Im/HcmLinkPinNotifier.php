<?php

namespace Bitrix\HumanResources\Integration\Im;

use Bitrix\HumanResources\Service\HcmLink\PinNotifier;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Closure;

Loc::loadMessages(__FILE__);

class HcmLinkPinNotifier implements PinNotifier
{
	private readonly Closure $add;

	public function __construct(?Closure $add = null)
	{
		$this->add = $add ?? static fn(array $payload): int|false => \CIMNotify::Add($payload);
	}

	public function send(int $userId, string $pin, int $taskId): bool
	{
		try
		{
			if ($userId <= 0 || $pin === '' || $taskId <= 0 || !Loader::includeModule('im'))
			{
				return false;
			}
			$message = static fn(?string $languageId = null): string => (string)Loc::getMessage(
				'HUMANRESOURCES_HCMLINK_PIN_NOTIFICATION_MESSAGE', ['#PIN#' => $pin], $languageId,
			);

			return (int)($this->add)([
				'TO_USER_ID' => $userId,
				'FROM_USER_ID' => 0,
				'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
				'NOTIFY_MODULE' => 'humanresources',
				'NOTIFY_EVENT' => 'hcmlink_pin_ready',
				'NOTIFY_TAG' => 'humanresources|hcmlink_pin_ready|' . $taskId,
				'NOTIFY_TITLE' => static fn(?string $languageId = null): string => (string)Loc::getMessage(
					'HUMANRESOURCES_HCMLINK_PIN_NOTIFICATION_TITLE', null, $languageId,
				),
				'NOTIFY_MESSAGE' => $message,
				'PUSH_MESSAGE' => $message,
				'PUSH_IMPORTANT' => 'Y',
			]) > 0;
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
