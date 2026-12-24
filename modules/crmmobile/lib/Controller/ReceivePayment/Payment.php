<?php

namespace Bitrix\CrmMobile\Controller\ReceivePayment;

use Bitrix\Crm\Binding\EntityBinding;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\CrmMobile\Controller\Salescenter\Product2BasketItemConverter;
use Bitrix\Currency\CurrencyManager;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Label\Label;
use Bitrix\Salescenter\Analytics\Dictionary\SubSectionDictionary;
use Bitrix\SalesCenter\Component\ContextDictionary;
use Bitrix\SalesCenter\Controller\Order;
use Bitrix\SalesCenter\Integration\CrmManager;
use Bitrix\SalesCenter\Integration\ImOpenLinesManager;

Loader::requireModule('salescenter');

class Payment extends Base
{
	public const ERROR_PAYMENT_PAGE_UNAVAILABLE = 'PAYMENT_PAGE_UNAVAILABLE';

	private const CHAT_SENDING_METHOD = 'chat';

	public function createPaymentAction(array $options): bool
	{
		$isChatMode = $this->isChatMode($options);
		if ($isChatMode)
		{
			if (!$this->isValidChatOptions($options))
			{
				$this->addErrors($this->markErrorsAsPublic([ErrorCode::getGeneralError()]));

				return false;
			}

			$options['sessionId'] = (int)$options['sessionId'];
			$options['sendingMethod'] = self::CHAT_SENDING_METHOD;
			// As in the web chat: salescenter labels the payment as one of the chats and keeps it off a closed deal.
			$options['context'] = ContextDictionary::CHAT;
			$options['connector'] = $this->getSessionConnector($options['sessionId']);
			unset($options['selectedContact']);
		}

		$factory = Container::getInstance()->getFactory((int)$options['ownerTypeId']);
		if (!$factory)
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getEntityTypeNotSupportedError()]));

			return false;
		}

		$ownerId = (int)($options['ownerId'] ?? 0);
		$entity = ($isChatMode && $ownerId <= 0) ? null : $factory->getItem($ownerId);
		if (!$entity && !$isChatMode)
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getOwnerNotFoundError()]));

			return false;
		}

		// salescenter skips the owner read check when sessionId is passed.
		if ($entity && $isChatMode && !Container::getInstance()->getUserPermissions()->item()->canReadItem($entity))
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getAccessDeniedError()]));

			return false;
		}

		// As the web chat, which shows the setup of the page instead of the wizard: salescenter saves the order and the
		// payment before it posts the link, and without the page the link is not posted, so the client would get
		// nothing and a retry would add one more payment.
		if ($isChatMode && !$this->isPaymentPageAvailable())
		{
			$this->addErrors($this->markErrorsAsPublic([
				new Error(
					Loc::getMessage('RECEIVE_PAYMENT_CHAT_PAYMENT_PAGE_UNAVAILABLE') ?? '',
					self::ERROR_PAYMENT_PAGE_UNAVAILABLE,
				),
			]));

			return false;
		}

		if ($entity === null || ($isChatMode && self::isInFinalStage($entity)))
		{
			// The deal is created by salescenter together with the payment, as in the web chat: the session has
			// no deal, its deal is gone or closed.
			$options['ownerId'] = 0;
			$orderId = 0;
		}
		else
		{
			if (self::isReceivePaymentClosed($entity))
			{
				$this->addErrors($this->markErrorsAsPublic([ErrorCode::getAccessDeniedError()]));

				return false;
			}

			if (!$this->bindSelectedContactIfAllowed($options, $entity))
			{
				return false;
			}

			$orderId = $isChatMode
				? $this->getChatPaymentOrderId($entity)
				: CrmManager::getOrderIdByEntity($entity)
			;
		}

		if ($isChatMode)
		{
			// As the web chat passes the currency of its wizard: a new order takes the currency the product step
			// showed the prices in, not the one of the site nor the one the deal has moved to since. An existing order
			// keeps its own.
			$options['currency'] = $this->getChatPaymentCurrency($options['currency'] ?? null, $entity, $factory);
		}

		$products = Product2BasketItemConverter::convert($options['products']);
		unset($options['products']);
		$options['orderId'] = $orderId;
		$options['paymentLabels'] = [
			new Label('subSection', SubSectionDictionary::MOBILE->value)
		];

		$this->forward(
			Order::class,
			'createPayment',
			[
				'basketItems' => $products,
				'options' => $options,
			]
		);

		$errors = $this->getErrors();
		if (!empty($errors))
		{
			$this->errorCollection->clear();
			$errors = $this->markErrorsAsPublic($errors);
			$this->addErrors($errors);
		}

		return true;
	}

	/**
	 * The source of the session is the connector the web chat passes: salescenter needs it for the order of a channel
	 * that takes the payment in the chat itself.
	 */
	protected function getSessionConnector(int $sessionId): string
	{
		$sessionInfo = ImOpenLinesManager::getInstance()->setSessionId($sessionId)->getSessionInfo();

		return is_array($sessionInfo) ? (string)($sessionInfo['SOURCE'] ?? '') : '';
	}

	/**
	 * The currency of the product step the client sends, as the web chat passes the one its wizard got on opening: the
	 * operator confirmed the prices in it. A client that sends none, an empty one or one not of the portal gets the
	 * currency the step is shown in by the rule of the server.
	 */
	private function getChatPaymentCurrency(mixed $stepCurrencyId, ?Item $entity, Factory $factory): string
	{
		if (is_string($stepCurrencyId) && $stepCurrencyId !== '' && $this->isCurrencyExisting($stepCurrencyId))
		{
			return $stepCurrencyId;
		}

		return $this->getChatPaymentCurrencyId($entity, $factory);
	}

	/**
	 * Whether the currency is one of the portal: salescenter makes the order in any currency it is given.
	 */
	protected function isCurrencyExisting(string $currencyId): bool
	{
		return Loader::includeModule('currency') && CurrencyManager::isCurrencyExist($currencyId);
	}

	private function isChatMode(array $options): bool
	{
		return !empty($options['dialogId']) || !empty($options['sessionId']);
	}

	private function isValidChatOptions(array $options): bool
	{
		$dialogId = $options['dialogId'] ?? null;
		$sessionId = $options['sessionId'] ?? null;

		return
			is_scalar($dialogId)
			&& preg_match('/^chat[1-9]\d*$/D', (string)$dialogId) === 1
			&& is_scalar($sessionId)
			&& (int)$sessionId > 0
			&& (int)($options['ownerTypeId'] ?? 0) === \CCrmOwnerType::Deal
		;
	}

	private function bindSelectedContactIfAllowed(array $options, Item $entity): bool
	{
		if (!isset($options['selectedContact']))
		{
			return true;
		}

		$contactId = self::getSelectedContactId($options);
		$permissions = Container::getInstance()->getUserPermissions()->item();
		if (
			!$permissions->canUpdateItem($entity)
			// The contacts closed to the user are not rewritten past the card.
			|| self::isReceivePaymentClosed($entity)
			|| $contactId === null
			|| !$permissions->canRead(\CCrmOwnerType::Contact, $contactId)
		)
		{
			$this->addErrors($this->markErrorsAsPublic([ErrorCode::getAccessDeniedError()]));

			return false;
		}

		$contactBinding = EntityBinding::prepareEntityBindings(
			\CCrmOwnerType::Contact,
			[$contactId],
		);
		EntityBinding::markFirstAsPrimary($contactBinding);
		$entity->bindContacts($contactBinding);

		if (!$entity->save()->isSuccess())
		{
			$this->errorCollection->clear();
			$errors = [
				new Error(Loc::getMessage('RECEIVE_PAYMENT_SAVE_CONTACT_ERROR') ?? ''),
			];
			$errors = $this->markErrorsAsPublic($errors);
			$this->addErrors($errors);
		}

		return true;
	}

	private static function getSelectedContactId(array $options): ?int
	{
		$contactId = $options['selectedContact']['id'] ?? null;
		if (!is_int($contactId) && !is_string($contactId))
		{
			return null;
		}

		$contactId = filter_var($contactId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

		return $contactId === false ? null : $contactId;
	}

	public function resendMessageAction(array $options): bool
	{
		$factory = Container::getInstance()->getFactory((int)$options['ownerTypeId']);
		if (!$factory)
		{
			return false;
		}

		$entity = $factory->getItem((int)$options['ownerId']);
		if (!$entity)
		{
			return false;
		}

		if (!$this->bindSelectedContactIfAllowed($options, $entity))
		{
			return false;
		}

		$orderId = CrmManager::getOrderIdByEntity($entity);

		$this->forward(
			Order::class,
			'resendPayment',
			[
				'orderId' => $orderId,
				'paymentId' => $options['paymentId'],
				'shipmentId' => $options['shipmentId'],
				'options' => $options,
			]
		);

		$errors = $this->getErrors();
		if (!empty($errors))
		{
			$this->errorCollection->clear();
			$errors = $this->markErrorsAsPublic($errors);
			$this->addErrors($errors);
		}

		return true;
	}
}
