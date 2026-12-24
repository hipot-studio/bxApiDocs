<?php

namespace Bitrix\MessageService\Providers\CallbackAuth\Handler;

use Bitrix\ImConnector\Input;
use Bitrix\ImConnector\Library;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\MessageService\DTO;
use Bitrix\MessageService\Message;
use Bitrix\MessageService\Providers\Edna\WhatsApp\EdnaRuIncomingMessage;
use Bitrix\MessageService\Providers\Edna\WhatsApp\OpenLineDeliveryStatus;
use Bitrix\MessageService\Providers\Edna\WhatsApp\Utils;

/**
 * The five branches of the Edna callback: the old API status, an incoming subject, a requestId
 * status or failure, an incoming userInfo message and the approveStatus cache reset.
 *
 * Only the status branches are covered by the legacy window: they have a loaded message to
 * compare with the migration moment. The failure branch, the incoming message branches and the
 * cache reset require the token whenever they come from an old URL.
 */
final class Edna extends Base
{
	/** @var callable|null */
	private $deliveryStatus;

	/** @var callable|null */
	private $reception;

	/** @var callable|null */
	private $incomingMessage;

	public function __construct(
		string $senderId,
		array $query = [],
		array $post = [],
		int $attempt = 1,
		?string $body = null,
		?callable $deliveryStatus = null,
		?callable $reception = null,
		?callable $incomingMessage = null
	)
	{
		parent::__construct($senderId, $query, $post, $attempt, $body);

		$this->deliveryStatus = $deliveryStatus;
		$this->reception = $reception;
		$this->incomingMessage = $incomingMessage;
	}

	protected function handle(): DTO\Response
	{
		$fields = $this->decodeBody();
		if ($fields === [])
		{
			return $this->ok();
		}

		if (isset($fields['dlvStatus'], $fields['imOutMessageId']))
		{
			return $this->handleOldApiStatus($fields);
		}

		if (isset($fields['imSubject']))
		{
			return $this->handleIncomingSubject($fields);
		}

		if (isset($fields['requestId'], $fields['status']))
		{
			return $this->handleRequestStatus($fields);
		}

		if (isset($fields['userInfo']))
		{
			return $this->handleIncomingMessage($fields);
		}

		if (isset($fields['approveStatus']))
		{
			return $this->handleApproveStatus();
		}

		$this->denyLegacyRequest();

		return $this->ok();
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function handleOldApiStatus(array $fields): DTO\Response
	{
		$messageId = (string)$fields['imOutMessageId'];
		$externalStatus = (string)$fields['dlvStatus'];

		$message = Message::loadByExternalId($this->senderId, $messageId);
		if ($this->isLegacyMode())
		{
			$this->guard()->assertPreMigration($message?->getDateInsert());
		}

		if ($message && $externalStatus !== '')
		{
			$message->updateStatusByExternalStatus($externalStatus);
		}

		return $this->ok();
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function handleIncomingSubject(array $fields): DTO\Response
	{
		$this->denyLegacyRequest();

		if (!Loader::includeModule('imconnector'))
		{
			return $this->ok();
		}

		$fields['CONNECTOR'] = Library::ID_EDNA_WHATSAPP_CONNECTOR;

		// The old API payload is the body of an unauthenticated webhook and carries no identifier
		// of its own, so the caller-supplied address keys must not reach the connector.
		unset($fields['phone'], $fields['bsuid']);

		if ($this->reception !== null)
		{
			($this->reception)($fields);

			return $this->ok();
		}

		(new Input($fields))->reception();

		return $this->ok();
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function handleRequestStatus(array $fields): DTO\Response
	{
		$messageId = (string)$fields['requestId'];
		$externalStatus = (string)$fields['status'];
		$message = Message::loadByExternalId($this->senderId, $messageId);

		if ($message)
		{
			if ($this->isLegacyMode())
			{
				$this->guard()->assertPreMigration($message->getDateInsert());
			}

			if ($externalStatus !== '')
			{
				$message->updateStatusByExternalStatus($externalStatus);
			}

			return $this->ok();
		}

		// Without a loaded message there is nothing to compare with the migration moment, so the
		// window never covers the failure branch.
		$this->denyLegacyRequest();

		if ($externalStatus !== '')
		{
			$this->deliverFailure($messageId, $externalStatus, (string)($fields['error'] ?? ''));
		}

		return $this->ok();
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function handleIncomingMessage(array $fields): DTO\Response
	{
		$this->denyLegacyRequest();

		if (!Loader::includeModule('imconnector'))
		{
			return $this->ok();
		}

		$addResult = null;
		if ($this->incomingMessage !== null)
		{
			// The seam observes the branch; it may also return its own result, otherwise the
			// module writer creates the incoming message as before.
			$addResult = ($this->incomingMessage)($this->senderId, $fields);
		}
		if (!$addResult instanceof AddResult)
		{
			$addResult = EdnaRuIncomingMessage::addMessage($this->senderId, $fields);
		}

		if (!$addResult->isSuccess())
		{
			return $this->ok();
		}

		$fields['internalId'] = $addResult->getId();

		Application::getInstance()->addBackgroundJob(
			[EdnaRuIncomingMessage::class, 'sendMessageToChat'],
			[$fields],
			Application::JOB_PRIORITY_NORMAL
		);

		return $this->ok();
	}

	private function handleApproveStatus(): DTO\Response
	{
		$this->denyLegacyRequest();

		Utils::cleanTemplatesCache();

		return $this->ok();
	}

	private function deliverFailure(string $messageId, string $externalStatus, string $error): void
	{
		if ($this->deliveryStatus !== null)
		{
			($this->deliveryStatus)($messageId, $externalStatus, $error);

			return;
		}

		(new OpenLineDeliveryStatus())->handle($messageId, $externalStatus, $error);
	}

	private function denyLegacyRequest(): void
	{
		if ($this->isLegacyMode())
		{
			$this->guard()->assertPreMigration(null);
		}
	}
}
