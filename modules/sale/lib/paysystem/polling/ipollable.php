<?php

namespace Bitrix\Sale\PaySystem\Polling;

use Bitrix\Main;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\ICheckable;

/**
 * Pay system handler whose payments are polled by Agent.
 * The agent calls the handler check through Service::check(); check errors created by PollError
 * tell the agent how to proceed.
 */
interface IPollable extends ICheckable
{
	/**
	 * Called by the agent after Service::check() under the payment lock.
	 *
	 * @return ExternalPayment The record to store.
	 */
	public function applyPollResult(ExternalPayment $item, Payment $payment, Main\Result $checkResult): ExternalPayment;

	/**
	 * Called by the agent when the record has expired and its final check is done.
	 * The agent marks the record as expired itself.
	 */
	public function onExternalPaymentExpired(ExternalPayment $item, ?Payment $payment): void;
}
