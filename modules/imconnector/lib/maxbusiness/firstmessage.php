<?php

namespace Bitrix\ImConnector\MaxBusiness;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\ImConnector\Connector;
use Bitrix\ImConnector\Connectors;
use Bitrix\ImConnector\Error;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Output;
use Bitrix\ImConnector\Result;
use Bitrix\ImOpenLines;
use Bitrix\Main\Loader;

/**
 * The first message a manager writes from an element of CRM to a client of MAX found by the phone.
 *
 * The gateway checks the recipient before anything exists on the portal, so a refusal leaves no
 * user, chat or session behind. A found recipient gets an outgoing session of the line bound to the
 * element as it is: the line neither searches CRM for the client nor creates a lead of it. The
 * message itself is an ordinary message of the manager in the chat of the line, sent to MAX the way
 * every answer of an operator is.
 */
class FirstMessage
{
	/** Refusals of the check of the recipient (DTO-01), the codes of the errors the gateway answers with. */
	public const
		REFUSAL_NOT_IN_MAX = 'not_in_max',
		REFUSAL_SUBSCRIPTION_INACTIVE = 'subscription_inactive',
		REFUSAL_NO_RIGHT = 'no_right',
		REFUSAL_LIMIT_REACHED = 'limit_reached',
		REFUSAL_RATE_LIMITED = 'rate_limited'
	;

	public const
		ERROR_EMPTY_TEXT = 'ERROR_MAXB_FIRST_MESSAGE_EMPTY_TEXT',
		ERROR_RECIPIENT_NOT_RESOLVED = 'ERROR_MAXB_RECIPIENT_NOT_RESOLVED',
		ERROR_CLIENT_NOT_SAVED = 'ERROR_MAXB_CLIENT_NOT_SAVED',
		ERROR_SESSION_NOT_OPENED = 'ERROR_MAXB_SESSION_NOT_OPENED',
		ERROR_MESSAGE_NOT_ADDED = 'ERROR_MAXB_MESSAGE_NOT_ADDED'
	;

	/**
	 * @param int $lineId Open line the account of MAX is bound to.
	 * @param string $phone Number of the client in E.164.
	 * @param string $text Text of the message.
	 * @param int $managerId Employee writing the message, the operator of the session.
	 * @param ItemIdentifier $item Element of CRM the session is bound to.
	 *
	 * The message is added to the chat and handed to the gateway the way every answer of an
	 * operator is, without waiting for MAX (`sendMessage` is a command the portal does not wait the
	 * answer of): a success means the send has started, not that MAX has delivered the message. A
	 * refusal of MAX reaches the chat of the line as the status of delivery of that message.
	 *
	 * @return Result `chatId`, `sessionId` and `messageId`; the code of an error is the reason of a refusal.
	 */
	public function send(int $lineId, string $phone, string $text, int $managerId, ItemIdentifier $item): Result
	{
		$result = new Result();

		if (trim($text) === '')
		{
			$result->addError(new Error('The text of the message is empty', self::ERROR_EMPTY_TEXT, __METHOD__));

			return $result;
		}

		$recipient = $this->findRecipient($lineId, $phone);
		if (!$recipient->isSuccess())
		{
			return $recipient;
		}

		['userId' => $clientId, 'name' => $name, 'avatar' => $avatar] = $recipient->getResult();

		$user = $this->saveClient($clientId, $name, $avatar);
		if (!$user->isSuccess())
		{
			return $user;
		}

		$session = $this->openSession($lineId, $clientId, (int)$user->getResult(), $managerId, $item);
		if (!$session->isSuccess())
		{
			return $session;
		}

		/** @var ImOpenLines\Session $openedSession */
		$openedSession = $session->getResult();
		$chatId = (int)$openedSession->getData('CHAT_ID');

		$messageId = $this->addMessage($chatId, $managerId, $text);
		if ($messageId <= 0)
		{
			$result->addError(new Error(
				'The message is not added to the chat of the line',
				self::ERROR_MESSAGE_NOT_ADDED,
				__METHOD__,
				['chatId' => $chatId]
			));

			return $result;
		}

		$result->setResult([
			'chatId' => $chatId,
			'sessionId' => (int)$openedSession->getData('ID'),
			'messageId' => $messageId,
		]);

		return $result;
	}

	/**
	 * The one call that leaves the portal before anything is created.
	 *
	 * @see \Bitrix\ImConnectorServer\Connectors\MaxBusiness::checkBusinessRecipient
	 */
	protected function checkRecipient(int $lineId, string $phone): Result
	{
		return (new Output(Library::ID_MAXBUSINESS_CONNECTOR, $lineId))->checkBusinessRecipient(['phone' => $phone]);
	}

	/**
	 * The reason of a refusal travels as the code of the error of the gateway, and a code-less
	 * failure of the transport still gets one: the form has nothing else to explain it by.
	 *
	 * @return Result `userId`, `name` and `avatar` of the client of MAX.
	 */
	public function findRecipient(int $lineId, string $phone): Result
	{
		$answer = $this->checkRecipient($lineId, $phone);
		$result = new Result();

		if (!$answer->isSuccess())
		{
			foreach ($answer->getErrors() as $error)
			{
				$result->addError(new Error(
					$error->getMessage(),
					(string)$error->getCode() !== '' ? $error->getCode() : self::ERROR_RECIPIENT_NOT_RESOLVED,
					__METHOD__
				));
			}

			return $result;
		}

		$recipient = $answer->getResult();
		$clientId = is_array($recipient) ? (string)($recipient['userId'] ?? '') : '';
		if ($clientId === '')
		{
			$result->addError(new Error(
				'The gateway has not named the recipient',
				self::ERROR_RECIPIENT_NOT_RESOLVED,
				__METHOD__
			));

			return $result;
		}

		$result->setResult([
			'userId' => $clientId,
			'name' => (string)($recipient['name'] ?? ''),
			'avatar' => (string)($recipient['avatar'] ?? ''),
		]);

		return $result;
	}

	/**
	 * The client is the same external user an incoming message of MAX would have made: the
	 * connector handler names it by the user_id of the client.
	 */
	private function saveClient(string $clientId, string $name, string $avatar): Result
	{
		$result = new Result();

		/** @var Connectors\MaxBusiness $handler */
		$handler = Connector::initConnectorHandler(Library::ID_MAXBUSINESS_CONNECTOR);

		$user = ['id' => $clientId];
		[$user['name'], $user['last_name']] = array_pad(explode(' ', trim($name), 2), 2, '');
		if ($avatar !== '')
		{
			$user['picture'] = ['url' => $avatar];
		}

		$found = $handler->getUserByUserCode($user);
		if ($found->isSuccess())
		{
			$result->setResult((int)$found->getResult()['ID']);

			return $result;
		}

		$cUser = new \CUser();
		$userId = (int)$cUser->Add($handler->preparationNewUserFields($user));
		if ($userId <= 0 && isset($user['picture']))
		{
			// the avatar is a picture of MAX behind the proxy of the gateway, and one it fails to
			// serve is no reason to leave the client unwritten to
			unset($user['picture']);
			$userId = (int)$cUser->Add($handler->preparationNewUserFields($user));
		}
		if ($userId <= 0)
		{
			$result->addError(new Error(
				'The client of MAX is not saved as a user of the portal',
				self::ERROR_CLIENT_NOT_SAVED,
				__METHOD__,
				['error' => (string)$cUser->LAST_ERROR]
			));

			return $result;
		}

		$result->setResult($userId);

		return $result;
	}

	/**
	 * The session is started with a manager of CRM already told whom it belongs to, so the line
	 * searches nothing and creates nothing: the element the manager wrote from is the binding.
	 * A session the chat of the client already has open is kept as it is.
	 */
	private function openSession(int $lineId, string $clientId, int $userId, int $managerId, ItemIdentifier $item): Result
	{
		$result = new Result();

		if (!Loader::includeModule('imopenlines'))
		{
			$result->addError(new Error('The module imopenlines is not installed', self::ERROR_SESSION_NOT_OPENED, __METHOD__));

			return $result;
		}

		$session = new ImOpenLines\Session();

		$crmManager = new ImOpenLines\Crm($session);
		$crmManager->setSkipSearch()->setSkipCreate();
		if ($crmManager->isLoaded())
		{
			$crmManager->getEntityManageFacility()->getSelector()->setEntity($item->getEntityTypeId(), $item->getEntityId());
		}
		$session->setCrmManager($crmManager);

		$loaded = $session->load([
			'USER_CODE' => implode('|', [Library::ID_MAXBUSINESS_CONNECTOR, $lineId, $clientId, $userId]),
			'CONFIG_ID' => $lineId,
			'MODE' => ImOpenLines\Session::MODE_OUTPUT,
			'OPERATOR_ID' => $managerId,
		]);

		if (!$loaded || (int)$session->getData('CHAT_ID') <= 0)
		{
			$result->addError(new Error(
				'The outgoing session of the line is not opened',
				self::ERROR_SESSION_NOT_OPENED,
				__METHOD__,
				['lineId' => $lineId]
			));

			return $result;
		}

		// an open session of another operator is kept, and the manager joins its chat to write
		$session->getChat()->join($managerId);

		$result->setResult($session);

		return $result;
	}

	/**
	 * The message is written to the client from the slider, which has no switch of hidden messages,
	 * so the mode of internal notes the manager may have left on in the reused chat must not keep it
	 * from the connector: IMPORTANT_CONNECTOR is the flag the line checks before that mode.
	 */
	private function addMessage(int $chatId, int $managerId, string $text): int
	{
		return (int)\CIMChat::AddMessage([
			'TO_CHAT_ID' => $chatId,
			'FROM_USER_ID' => $managerId,
			'MESSAGE' => $text,
			'IMPORTANT_CONNECTOR' => 'Y',
		]);
	}
}
