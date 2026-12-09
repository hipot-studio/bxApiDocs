<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main\Type\DateTime;

/**
 * Payment registered in an external payment system whose status is learned by polling.
 */
final readonly class ExternalPayment
{
	public const STATE_ACTIVE = 'active';
	public const STATE_PAID = 'paid';
	public const STATE_EXPIRED = 'expired';
	public const STATE_CLOSED = 'closed';

	/** States of a record that is still polled. */
	public const POLLABLE_STATES = [
		self::STATE_ACTIVE,
		self::STATE_PAID,
	];

	/**
	 * @param string $externalId Identifier of the payment in the external system.
	 * @param array<string, mixed> $data Details of the pay system handler.
	 */
	public function __construct(
		public ?int $id,
		public int $paymentId,
		public int $paySystemId,
		public string $externalId,
		public string $url,
		public float $sum,
		public string $currency,
		public DateTime $dateCreate,
		public ?DateTime $dateExpire,
		public string $state,
		public DateTime $nextCheck,
		public int $failCount = 0,
		public array $data = [],
	)
	{
	}

	/**
	 * Returns a copy of the record with the given fields replaced.
	 *
	 * @param array<string, mixed> $changes Constructor argument names and their new values.
	 */
	public function with(array $changes): self
	{
		return new self(...array_merge(get_object_vars($this), $changes));
	}

	public function isExpired(DateTime $now): bool
	{
		return $this->dateExpire !== null && $this->dateExpire->getTimestamp() <= $now->getTimestamp();
	}

	public function isPollable(): bool
	{
		return in_array($this->state, self::POLLABLE_STATES, true);
	}

	public function getDataValue(string $key, mixed $default = null): mixed
	{
		return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
	}
}
