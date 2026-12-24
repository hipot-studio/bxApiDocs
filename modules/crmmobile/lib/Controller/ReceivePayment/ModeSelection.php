<?php

namespace Bitrix\CrmMobile\Controller\ReceivePayment;

use Bitrix\Crm\Item;
use Bitrix\Crm\Restriction\OrderRestriction;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Terminal\AvailabilityManager;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Loader;
use Bitrix\SalesCenter\Integration\Bitrix24Manager;
use Bitrix\SalesCenter\Integration\CrmManager;
use Bitrix\Salescenter\Restriction\ToolAvailabilityManager;

Loader::requireModule('salescenter');

class ModeSelection extends Base
{
	public function configureActions()
	{
		return [
			'getModeSelectionParamsAction' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'getChatModeParams' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
		];
	}

	public function getModeSelectionParamsAction(Item $entity): array
	{
		$contactHasPhone = false;
		$primaryContact = $entity->getPrimaryContact();
		$entityHasContact = (bool)$primaryContact;
		if ($primaryContact)
		{
			$contactHasPhone = $primaryContact->getHasPhone();
		}
		$isPaymentLimitReached = Bitrix24Manager::getInstance()->isPaymentsLimitReached();
		$isOrderLimitReached = CrmManager::getInstance()->isOrderLimitReached();

		return [
			'entityHasContact' => $entityHasContact,
			'contactHasPhone' => $contactHasPhone,
			'isPaymentLimitReached' => $isPaymentLimitReached,
			'isOrderLimitReached' => $isOrderLimitReached,
			'isTerminalAvailable' => AvailabilityManager::getInstance()->isAvailable(),
		];
	}

	/**
	 * As the web salescenter.app in the chat context: a deal of the session the user reads but that is gone is
	 * no deal, and the order limit does not stop a payment that goes to the existing order of the deal. A deal
	 * the user does not read is returned as it is, so the wizard refuses it and nothing tells whether it exists.
	 * Without the published payment page the web shows its setup instead of the wizard, which the app cannot.
	 */
	public function getChatModeParamsAction(int $dealId = 0): array
	{
		$dealId = max($dealId, 0);
		$deal = null;
		if (
			$dealId > 0
			&& Container::getInstance()->getUserPermissions()->item()->canRead(\CCrmOwnerType::Deal, $dealId)
		)
		{
			$deal = Container::getInstance()->getFactory(\CCrmOwnerType::Deal)?->getItem(
				$dealId,
				[Item::FIELD_NAME_ID, Item::FIELD_NAME_CATEGORY_ID, Item::FIELD_NAME_STAGE_ID],
			);
			if ($deal === null)
			{
				$dealId = 0;
			}
		}

		return [
			'isSalescenterToolEnabled' => ToolAvailabilityManager::getInstance()->checkSalescenterAvailability(),
			'isPaymentPageAvailable' => $this->isPaymentPageAvailable(),
			'isPaymentLimitReached' => (bool)Bitrix24Manager::getInstance()->isPaymentsLimitReached(),
			// Without the limit nothing is looked for; with it the order of the deal goes first: as on the web,
			// the orders of the portal are counted for a new order only
			'isOrderLimitReached' =>
				$this->isOrderLimitApplicable()
				&& !($deal && $this->hasOrderToPayTo($deal))
				&& $this->isOrderLimitReached()
			,
			'dealId' => $dealId,
		];
	}

	/**
	 * Whether the portal has the order limit at all, without counting its orders: the box and a zero limit have
	 * none, as OrderRestriction::isOrderLimitReached() decides before the count.
	 */
	protected function isOrderLimitApplicable(): bool
	{
		return OrderRestriction::getOrderLimit() > 0;
	}

	protected function isOrderLimitReached(): bool
	{
		return (bool)CrmManager::getInstance()->isOrderLimitReached();
	}

	/**
	 * Whether the payment of the deal goes to an existing order, as Payment::createPaymentAction() picks it in the
	 * chat mode: the order of the deal, none in the orders mode of CRM and none of a closed deal.
	 */
	protected function hasOrderToPayTo(Item $deal): bool
	{
		return $this->getChatPaymentOrderId($deal) > 0;
	}
}
