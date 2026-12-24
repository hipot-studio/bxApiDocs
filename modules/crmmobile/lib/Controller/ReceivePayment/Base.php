<?php

namespace Bitrix\CrmMobile\Controller\ReceivePayment;

use Bitrix\Crm\Engine\ActionFilter\CheckReadPermission;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel\Correspondents\ToRepository;
use Bitrix\Crm\Service\Factory;
use Bitrix\CrmMobile\Controller\PrimaryAutoWiredEntity;
use Bitrix\CrmMobile\Controller\BaseJson;
use Bitrix\Mobile\Trait\PublicErrorsTrait;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\SalesCenter\Integration\LandingManager;

class Base extends BaseJson
{
	use PrimaryAutoWiredEntity;
	use PublicErrorsTrait;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new ActionFilter\Scope(ActionFilter\Scope::NOT_REST),
			new CheckReadPermission(),
		];
	}

	/**
	 * A client of the record closed to the user is no one he receives a payment from, nor one he binds to the
	 * record: the card marks the same with IS_RECEIVE_PAYMENT_CLOSED and does not offer the payment.
	 */
	final protected static function isReceivePaymentClosed(Item $entity): bool
	{
		// Only a saved record of a known type has a client whose field may be closed.
		if (!\CCrmOwnerType::IsDefined($entity->getEntityTypeId()) || $entity->getId() <= 0)
		{
			return false;
		}

		return ToRepository::closedClientTypeIds(ItemIdentifier::createByItem($entity)) !== [];
	}

	/**
	 * The check of CrmManager::isOwnerEntityInFinalStage of salescenter over the record at hand, without reading it
	 * once more.
	 */
	final protected static function isInFinalStage(Item $entity): bool
	{
		return ChatPaymentOrder::isInFinalStage($entity);
	}

	/**
	 * The order a payment from the chat goes to: 0, a new one, in the orders mode of CRM and for a new or closed deal.
	 */
	final protected function getChatPaymentOrderId(Item $deal): int
	{
		return ChatPaymentOrder::getOrderId($deal, $this->isWithOrdersMode());
	}

	/**
	 * Whether the product step of the chat starts with the rows of the deal: not in the orders mode of CRM once the
	 * deal has an order, as on the web.
	 */
	final protected function areChatDealRowsOffered(Item $deal): bool
	{
		return ChatPaymentOrder::areDealRowsOffered($deal, $this->isWithOrdersMode());
	}

	/**
	 * The currency of the prices of the product step of the chat: the one of an open deal, otherwise the one of a new
	 * deal. The client sends it back with the payment; a new order takes it from here for a client that does not.
	 */
	final protected function getChatPaymentCurrencyId(?Item $deal, ?Factory $factory = null): string
	{
		return ChatPaymentOrder::getCurrencyId($deal, $factory);
	}

	protected function isWithOrdersMode(): bool
	{
		return \CCrmSaleHelper::isWithOrdersMode();
	}

	/**
	 * Whether the public page the payment link of the chat leads to is published, as the web salescenter.app checks
	 * before it shows the wizard.
	 */
	protected function isPaymentPageAvailable(): bool
	{
		return (bool)LandingManager::getInstance()->isOrderPublicUrlAvailable();
	}
}
