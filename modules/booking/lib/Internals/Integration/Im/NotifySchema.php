<?php

namespace Bitrix\Booking\Internals\Integration\Im;

use Bitrix\Main\Localization\Loc;

class NotifySchema
{
	public static function onGetNotifySchema()
	{
		return [
			'booking' => [
				'NAME' => Loc::getMessage('BOOKING_IM_NOTIFY_SCHEMA_GROUP'),
				'PRODUCT_SOURCE' => [
					'ID' => 'booking',
					'NAME' => Loc::getMessage('BOOKING_IM_NOTIFY_SCHEMA_PRODUCT_SOURCE_NAME'),
					'DESCRIPTION' => Loc::getMessage('BOOKING_IM_NOTIFY_SCHEMA_PRODUCT_SOURCE_DESCRIPTION'),
					'ICON' => ['TYPE' => 'named', 'VALUE' => 'calendar_with_slots'],
					'SORT' => 1400,
				],
				'NOTIFY' => [
					'info' => [
						'NAME' => Loc::getMessage('BOOKING_IM_NOTIFY_SCHEMA_INFO'),
						"MAIL" => "N",
						"PUSH" => "Y",
					],
				],
			],
		];
	}
}
