<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Portal\Vibecode;

use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalTariffMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Messenger\Message\PortalMarketSubscriptionMessage;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;

final class PortalTariffClient extends AbstractMicroserviceClient
{
	private const ACTION = 'portal.event';
	private const OCCURRED_AT_FORMAT = 'Y-m-d\TH:i:s\Z';

	public function sendEvent(PortalTariffMessage|PortalMarketSubscriptionMessage $message): Result
	{
		if ($message instanceof PortalMarketSubscriptionMessage)
		{
			return $this->performRequest(self::ACTION, [
				'events' => [[
					'change' => 'market_subscription_changed',
					'occurred_at' => gmdate(self::OCCURRED_AT_FORMAT, $message->occurredAt),
					'format' => $message->snapshot->format,
					'subscription_event_sequence' => $message->subscriptionEventSequence,
				]],
			]);
		}

		return $this->performRequest(self::ACTION, [
			'events' => [[
				'change' => 'tariff_changed',
				'occurred_at' => gmdate(self::OCCURRED_AT_FORMAT, $message->occurredAt),
				'code' => $message->snapshot->code,
				'family' => $message->snapshot->family,
				'tariff_event_sequence' => $message->tariffEventSequence,
			]],
		]);
	}
}
