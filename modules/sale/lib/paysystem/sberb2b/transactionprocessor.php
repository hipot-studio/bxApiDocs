<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\ExternalStatusEvent;
use Bitrix\Sale\PaySystem\Polling\ExternalPayment;
use Bitrix\Sale\PriceMaths;

Loc::loadMessages(__FILE__);

/**
 * Handles the transactions of an SBP B2B payment link.
 * Every "docguid:status" pair is handled once: an executed transaction that covers the sum pays the payment,
 * the other statuses, repeated payments and the link expiration are reported by ExternalStatusEvent.
 */
final class TransactionProcessor
{
	public const PAID_STATUSES = [
		'EXECUTED_FOR_PAYEE',
		'EXECUTED',
	];

	/** Payment fields that keep the paying transaction after the payment is saved as paid. */
	public const PAID_DOCGUID_FIELD = 'PS_INVOICE_ID';
	/** Suffix of the processed key that marks a partial-sum notification, not a settled transaction. */
	private const PARTIAL_KEY_SUFFIX = ':partial';
	public const PAID_STATUS_FIELD = 'PS_STATUS_CODE';

	public const CODE_LINK_EXPIRED = 'LINK_EXPIRED';
	/** payTypeCode of an outgoing operation in the transaction list. */
	private const PAY_TYPE_OUTGOING = 'paymentOut';

	private const INFO_STATUSES = [
		'CREATED',
		'PENDING',
		'EXECUTED_FOR_PAYER',
		'REFUNDED',
	];

	private const FAILURE_STATUSES = [
		'REJECTED',
		'CANCELLED',
		'EXPIRED',
	];

	/** The only currency of SBP B2B links: a payment in another currency is never paid by a transaction. */
	public const CURRENCY = 'RUB';

	/**
	 * @param array[] $transactions Transactions of the link as Sber returns them, amounts in rubles.
	 */
	public function process(ExternalPayment $link, array $transactions, Payment $payment): ProcessResult
	{
		$processed = LinkData::getProcessed($link);
		$isPaymentPaid = $payment->isPaid();
		// Transaction amounts are in rubles, so they are not compared with the sum of a payment in another currency.
		$canBePaid = $payment->getCurrency() === self::CURRENCY;
		$storedPaidDocguid = LinkData::getPaidDocguid($link);
		$paidDocguid = $storedPaidDocguid ?? $this->getStoredPaidDocguid($payment);
		$isPaidDocguidFound = false;
		$paidTransaction = null;

		foreach ($transactions as $transaction)
		{
			if (!is_array($transaction))
			{
				continue;
			}

			$docguid = (string)($transaction['docguid'] ?? '');
			$status = (string)($transaction['statusInfo']['code'] ?? '');
			if ($docguid === '' || $status === '')
			{
				continue;
			}

			$key = LinkData::makeProcessedKey($docguid, $status);
			if (in_array($key, $processed, true))
			{
				continue;
			}

			// Only incoming operations pay the payment; an outgoing one (a refund) is reported as information.
			if (!in_array($status, self::PAID_STATUSES, true) || self::isOutgoing($transaction))
			{
				$this->sendStatusEvent($payment, $status, $transaction);
				$processed[] = $key;

				continue;
			}

			if ($docguid === $paidDocguid)
			{
				$isPaidDocguidFound = true;
				$processed[] = $key;

				continue;
			}

			if ($paidTransaction !== null && $docguid === (string)$paidTransaction['docguid'])
			{
				continue;
			}

			if ($isPaymentPaid || $paidTransaction !== null)
			{
				$this->sendEvent(
					$payment,
					ExternalStatusEvent::TYPE_REPEAT,
					$status,
					'SALE_PS_SBERB2B_TRANSACTION_REPEAT',
					[
						'#SUM#' => $this->formatSum($this->getAmount($transaction)),
					],
				);
				$processed[] = $key;

				continue;
			}

			if (!$canBePaid)
			{
				continue;
			}

			if ($this->getAmount($transaction) < PriceMaths::roundPrecision($payment->getSum()))
			{
				// Only the notification is deduplicated: the transaction itself stays eligible, so a later
				// correction of the payment sum can turn it into the paying one.
				$partialKey = LinkData::makeProcessedKey($docguid, $status . self::PARTIAL_KEY_SUFFIX);
				if (!in_array($partialKey, $processed, true))
				{
					$this->sendEvent(
						$payment,
						ExternalStatusEvent::TYPE_INFO,
						$status,
						'SALE_PS_SBERB2B_TRANSACTION_PARTIAL',
						[
							'#SUM#' => $this->formatSum($this->getAmount($transaction)),
							'#PAYMENT_SUM#' => $this->formatSum((float)$payment->getSum()),
						],
					);
					$processed[] = $partialKey;
				}

				continue;
			}

			$paidTransaction = $transaction;
		}

		$values = [
			LinkData::PROCESSED => $processed,
		];
		$changes = [];
		if ($storedPaidDocguid === null && $isPaidDocguidFound)
		{
			$values[LinkData::PAID_DOCGUID] = $paidDocguid;
			$changes['state'] = $this->getPaidState($link);
		}

		return new ProcessResult(LinkData::with($link, $values, $changes), $paidTransaction);
	}

	/**
	 * Returns the link to store after the payment is saved as paid: the link keeps its paying transaction,
	 * so the next statuses of that transaction are not taken for a repeated payment.
	 *
	 * @param string $docguid Stored PAID_DOCGUID_FIELD of the paid payment.
	 * @param string $status Stored PAID_STATUS_FIELD of the paid payment.
	 */
	public function confirmPaid(ExternalPayment $link, string $docguid, string $status): ExternalPayment
	{
		$changes = [
			'state' => $this->getPaidState($link),
		];

		if (
			LinkData::getPaidDocguid($link) === null
			&& $docguid !== ''
			&& in_array($status, self::PAID_STATUSES, true)
		)
		{
			$values = [
				LinkData::PAID_DOCGUID => $docguid,
				LinkData::PROCESSED => array_values(array_unique(array_merge(
					LinkData::getProcessed($link),
					[LinkData::makeProcessedKey($docguid, $status)],
				))),
			];

			return LinkData::with($link, $values, $changes);
		}

		return $link->with($changes);
	}

	/**
	 * Reports the expiration of the link for an unpaid payment; the payment stays unpaid.
	 */
	public function notifyExpired(ExternalPayment $link, ?Payment $payment): void
	{
		if ($payment && !$payment->isPaid() && $link->dateExpire !== null)
		{
			$this->sendEvent(
				$payment,
				ExternalStatusEvent::TYPE_EXPIRED,
				self::CODE_LINK_EXPIRED,
				'SALE_PS_SBERB2B_LINK_EXPIRED',
				[
					'#DATE#' => Main\Type\Date::createFromTimestamp($link->dateExpire->getTimestamp())->toString(),
				],
			);
		}
	}

	private static function isOutgoing(array $transaction): bool
	{
		return (string)($transaction['payTypeCode'] ?? '') === self::PAY_TYPE_OUTGOING;
	}

	private function sendStatusEvent(Payment $payment, string $status, array $transaction): void
	{
		$type = in_array($status, self::FAILURE_STATUSES, true)
			? ExternalStatusEvent::TYPE_FAILURE
			: ExternalStatusEvent::TYPE_INFO
		;
		$replace = [
			'#SUM#' => $this->formatSum($this->getAmount($transaction)),
		];

		if (self::isOutgoing($transaction))
		{
			$replace['#STATUS#'] = (string)($transaction['statusInfo']['name'] ?? '') ?: $status;
			$this->sendEvent($payment, ExternalStatusEvent::TYPE_INFO, $status, 'SALE_PS_SBERB2B_TRANSACTION_OUTGOING', $replace);

			return;
		}

		if (in_array($status, self::INFO_STATUSES, true) || in_array($status, self::FAILURE_STATUSES, true))
		{
			$this->sendEvent($payment, $type, $status, 'SALE_PS_SBERB2B_TRANSACTION_STATUS_' . $status, $replace);

			return;
		}

		$replace['#STATUS#'] = (string)($transaction['statusInfo']['name'] ?? '') ?: $status;
		$this->sendEvent($payment, $type, $status, 'SALE_PS_SBERB2B_TRANSACTION_STATUS_OTHER', $replace);
	}

	private function sendEvent(Payment $payment, string $type, string $code, string $messageCode, array $replace): void
	{
		ExternalStatusEvent::send($payment, $type, $code, (string)Loc::getMessage($messageCode, $replace));
	}

	private function getStoredPaidDocguid(Payment $payment): ?string
	{
		if (!$payment->isPaid())
		{
			return null;
		}

		$docguid = (string)$payment->getField(self::PAID_DOCGUID_FIELD);

		return $docguid !== '' ? $docguid : null;
	}

	private function getPaidState(ExternalPayment $link): string
	{
		return $link->state === ExternalPayment::STATE_ACTIVE ? ExternalPayment::STATE_PAID : $link->state;
	}

	private function getAmount(array $transaction): float
	{
		return (float)PriceMaths::roundPrecision((float)($transaction['amount'] ?? 0));
	}

	private function formatSum(float $sum): string
	{
		// Timeline renders the message as plain text, so the currency format must carry no markup or entities.
		return PaymentPurpose::formatSum($sum);
	}
}
