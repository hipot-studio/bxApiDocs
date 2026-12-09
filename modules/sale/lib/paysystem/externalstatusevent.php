<?php

namespace Bitrix\Sale\PaySystem;

use Bitrix\Main;
use Bitrix\Sale\Payment;

/**
 * Event about a payment status reported by an external payment service that does not change the payment itself:
 * an intermediate or failed transaction, a repeated payment or an expired payment link.
 */
final class ExternalStatusEvent
{
	public const EVENT_NAME = 'onSalePsExternalStatus';

	public const TYPE_INFO = 'info';
	public const TYPE_FAILURE = 'failure';
	public const TYPE_REPEAT = 'repeat';
	public const TYPE_EXPIRED = 'expired';

	private const MODULE_ID = 'sale';

	private const TYPES = [
		self::TYPE_INFO,
		self::TYPE_FAILURE,
		self::TYPE_REPEAT,
		self::TYPE_EXPIRED,
	];

	/**
	 * @param string $type One of the TYPE_* constants.
	 * @param string $code Status code of the external service.
	 * @param string $message Status text for the user.
	 */
	public static function send(Payment $payment, string $type, string $code, string $message): void
	{
		if (!in_array($type, self::TYPES, true))
		{
			throw new Main\ArgumentOutOfRangeException('type', self::TYPES);
		}

		$event = new Main\Event(
			self::MODULE_ID,
			self::EVENT_NAME,
			[
				'payment' => $payment,
				'type' => $type,
				'code' => $code,
				'message' => $message,
			],
		);
		$event->send();
	}
}
