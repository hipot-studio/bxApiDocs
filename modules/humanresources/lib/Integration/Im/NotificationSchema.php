<?php

namespace Bitrix\HumanResources\Integration\Im;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class NotificationSchema
{
	public static function onGetNotifySchema(): array
	{
		return [
			'humanresources' => [
				'NOTIFY' => [
					'hcmlink_pin_ready' => [
						'NAME' => Loc::getMessage('HUMANRESOURCES_HCMLINK_PIN_NOTIFICATION_EVENT_NAME'),
						'SITE' => 'Y',
						'PUSH' => 'Y',
						'MAIL' => 'N',
						'XMPP' => 'N',
						'LIFETIME' => 86400,
					],
				],
			],
		];
	}
}
