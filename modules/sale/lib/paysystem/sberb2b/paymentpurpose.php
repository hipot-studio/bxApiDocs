<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Sale\BasketItem;
use Bitrix\Sale\Order;
use Bitrix\Sale\PayableBasketItem;
use Bitrix\Sale\PayableShipmentItem;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaymentCollection;
use Bitrix\Sale\PriceMaths;
use Bitrix\Sale\Shipment;

Loc::loadMessages(dirname(__DIR__, 3) . '/handlers/paysystem/sberb2b/handler.php');

/**
 * Payment purpose of an SBP B2B link: a fixed template with the payment number, date and VAT from the basket.
 */
final class PaymentPurpose
{
	public const MAX_LENGTH = 210;

	private const CURRENCY_RUB = 'RUB';
	private const KOPECKS_IN_RUBLE = 100;

	/**
	 * @return array{purpose: string, takeTax: bool, taxAmount: int} Tax amount is in kopecks.
	 */
	public function build(Payment $payment): array
	{
		$taxSum = $this->getTaxSum($payment);
		$takeTax = $taxSum > 0;

		$replace = [
			'#NUMBER#' => (string)$payment->getField('ACCOUNT_NUMBER'),
			'#DATE#' => $this->getPaymentDate($payment)->toString(),
		];

		if ($takeTax)
		{
			$replace['#VAT#'] = self::formatSum($taxSum);
			$purpose = (string)Loc::getMessage('SALE_HPS_SBERB2B_PURPOSE_WITH_VAT', $replace);
		}
		else
		{
			$purpose = (string)Loc::getMessage('SALE_HPS_SBERB2B_PURPOSE_WITHOUT_VAT', $replace);
		}

		return [
			'purpose' => mb_substr(trim(self::forBank($purpose)), 0, self::MAX_LENGTH),
			'takeTax' => $takeTax,
			'taxAmount' => $takeTax ? (int)round($taxSum * self::KOPECKS_IN_RUBLE) : 0,
		];
	}

	private function getPaymentDate(Payment $payment): Date
	{
		$date = $payment->getField('DATE_BILL');
		if (!$date instanceof Date)
		{
			$date = $this->getOrder($payment)?->getDateInsert();
		}

		return $date instanceof Date ? Date::createFromTimestamp($date->getTimestamp()) : new Date();
	}

	/**
	 * VAT of the basket items and deliveries paid by the payment.
	 * A payment without bound items pays its share of the whole order.
	 */
	private function getTaxSum(Payment $payment): float
	{
		$payableItems = $payment->getPayableItemCollection();
		$hasPayableItems = false;
		$taxSum = 0.0;

		/** @var PayableBasketItem $payableItem */
		foreach ($payableItems->getBasketItems() as $payableItem)
		{
			$hasPayableItems = true;
			$basketItem = $payableItem->getEntityObject();
			if ($basketItem instanceof BasketItem)
			{
				$taxSum += $basketItem->getVatUnit() * $payableItem->getQuantity();
			}
		}

		/** @var PayableShipmentItem $payableShipment */
		foreach ($payableItems->getShipments() as $payableShipment)
		{
			$hasPayableItems = true;
			$shipment = $payableShipment->getEntityObject();
			if ($shipment instanceof Shipment)
			{
				$taxSum += (float)$shipment->getVatSum();
			}
		}

		if (!$hasPayableItems)
		{
			$taxSum = $this->getOrderTaxShare($payment);
		}

		return (float)PriceMaths::roundPrecision($taxSum);
	}

	private function getOrderTaxShare(Payment $payment): float
	{
		$order = $this->getOrder($payment);
		if (!$order)
		{
			return 0.0;
		}

		$orderTax = (float)$order->getVatSum();
		$orderPrice = (float)$order->getPrice();
		$paymentSum = (float)$payment->getSum();
		if ($orderTax <= 0 || $orderPrice <= 0 || $paymentSum >= $orderPrice)
		{
			return max($orderTax, 0.0);
		}

		return $orderTax * $paymentSum / $orderPrice;
	}

	/**
	 * The purpose travels through bank systems: the currency sign is spelled out.
	 */
	private static function forBank(string $purpose): string
	{
		return str_replace('₽', 'руб.', $purpose);
	}

	/**
	 * Plain text sum: the purpose is sent to the bank, so HTML entities and tags of the currency format are removed.
	 */
	public static function formatSum(float $sum): string
	{
		if (!Loader::includeModule('currency'))
		{
			return number_format($sum, 2, '.', '');
		}

		$formatted = html_entity_decode(
			strip_tags((string)\CCurrencyLang::CurrencyFormat($sum, self::CURRENCY_RUB)),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8',
		);

		return trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $formatted));
	}

	private function getOrder(Payment $payment): ?Order
	{
		$collection = $payment->getCollection();

		return $collection instanceof PaymentCollection ? $collection->getOrder() : null;
	}
}
