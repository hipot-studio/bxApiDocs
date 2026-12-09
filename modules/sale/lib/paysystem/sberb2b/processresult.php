<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Sale\PaySystem\Polling\ExternalPayment;

/**
 * Outcome of handling the transactions of a payment link.
 */
final readonly class ProcessResult
{
	/**
	 * @param ExternalPayment $link The link with the handled transaction statuses. Statuses of the paying
	 *   transaction are not included: they are stored only after the payment is saved as paid.
	 * @param array|null $paidTransaction The transaction that pays the payment, if a new one was found.
	 */
	public function __construct(
		public ExternalPayment $link,
		public ?array $paidTransaction = null,
	)
	{
	}

	public function isPaid(): bool
	{
		return $this->paidTransaction !== null;
	}
}
