<?php

namespace Bitrix\CrmMobile\Controller\ReceivePayment;

use Bitrix\Crm\Item;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Loader;
use Bitrix\SalesCenter\Integration\CrmManager;

Loader::requireModule('salescenter');

/**
 * The order a payment from an open line chat goes to, as the web salescenter.app picks it in the chat context.
 * The sending of the payment, the order limit and the product step of the chat mode follow this one rule, and so does
 * the currency of a new order: the one the product step shows its prices in.
 */
final class ChatPaymentOrder
{
	/**
	 * 0 is a new order: in the orders mode of CRM, for a new deal and for a deal in a final stage, which the payment
	 * moves past. Otherwise it is the order of the deal, 0 when it has none.
	 *
	 * @param bool|null $isWithOrdersMode the orders mode of CRM, read from the options when not given
	 */
	public static function getOrderId(Item $deal, ?bool $isWithOrdersMode = null): int
	{
		if (
			$deal->isNew()
			|| ($isWithOrdersMode ?? \CCrmSaleHelper::isWithOrdersMode())
			|| self::isInFinalStage($deal)
		)
		{
			return 0;
		}

		return (int)CrmManager::getOrderIdByEntity($deal);
	}

	/**
	 * The currency the product step of the chat shows its prices in, which a new order of the payment takes, as the web
	 * salescenter.app passes the currency of its wizard: the currency of an open deal; for no deal, a gone one or a
	 * deal in a final stage, the currency of a new deal, which salescenter creates with the payment.
	 *
	 * @param Factory|null $factory the factory of deals, the one of the type of the deal when not given
	 */
	public static function getCurrencyId(?Item $deal, ?Factory $factory = null): string
	{
		if ($deal !== null && !self::isInFinalStage($deal))
		{
			return (string)$deal->getCurrencyId();
		}

		$factory ??= Container::getInstance()->getFactory($deal?->getEntityTypeId() ?? \CCrmOwnerType::Deal);

		return (string)$factory?->createItem()->getCurrencyId();
	}

	/**
	 * Whether the product step of the chat offers the rows of the deal, as the web salescenter.app fills its basket in
	 * the chat context: not in the orders mode of CRM once the deal has an order, nor for a deal in a final stage.
	 * Otherwise the step starts with no rows.
	 *
	 * @param bool|null $isWithOrdersMode the orders mode of CRM, read from the options when not given
	 */
	public static function areDealRowsOffered(Item $deal, ?bool $isWithOrdersMode = null): bool
	{
		if ($deal->isNew())
		{
			return true;
		}

		if (self::isInFinalStage($deal))
		{
			return false;
		}

		return
			!($isWithOrdersMode ?? \CCrmSaleHelper::isWithOrdersMode())
			|| (int)CrmManager::getOrderIdByEntity($deal) <= 0
		;
	}

	/**
	 * The check of CrmManager::isOwnerEntityInFinalStage of salescenter over the record at hand, without reading it
	 * once more.
	 */
	public static function isInFinalStage(Item $entity): bool
	{
		$stageId = $entity->isStagesEnabled() ? (string)$entity->getStageId() : '';
		if ($stageId === '')
		{
			return false;
		}

		$stage = Container::getInstance()->getFactory($entity->getEntityTypeId())?->getStage($stageId);

		return $stage !== null && PhaseSemantics::isFinal($stage->getSemantics());
	}
}
