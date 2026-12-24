<?php

namespace Bitrix\MessageService\Providers\Edna\WhatsApp;

use Bitrix\ImConnector\Input;
use Bitrix\ImConnector\Library;
use Bitrix\ImConnector\Output;
use Bitrix\Main\Loader;
use Bitrix\MessageService\MessageStatus;

/**
 * Delivers Edna status callbacks that belong to Open Line messages.
 *
 * Open Line outgoing messages are sent through the Edna sender but have no
 * \Bitrix\MessageService\Message record, so the status callback cannot be
 * resolved by external id. This class first looks up a per-file record saved at
 * send time (DeliveryFallbackStore) to act on the exact failed file; when no
 * record exists (message predates the store or the record expired) it falls back
 * to resolving the IM message via CONNECTOR_MID. On a delivery failure the
 * message is marked undelivered for the operator; on a media failure the file is
 * resent to the client as a plain text link and, when that succeeds, the message
 * is not marked undelivered.
 */
class OpenLineDeliveryStatus
{
	public const ACTION_NONE = 'none';
	public const ACTION_NOTIFY_UNDELIVERED = 'notify';
	public const ACTION_RESEND_AS_LINK = 'resend';

	// Upper bound for the external error text shown to the operator in the chat.
	private const MAX_OPERATOR_ERROR_LENGTH = 255;

	/**
	 * Decides what to do with a delivery status callback for an Open Line message.
	 * Pure logic: no storage access, safe to unit test.
	 */
	public static function resolveAction(string $externalStatus, string $error): string
	{
		return self::resolveActionForStatus((new StatusResolver())->resolveStatus($externalStatus), $error);
	}

	private static function resolveActionForStatus(?int $status, string $error): string
	{
		if (!self::isFailure($status))
		{
			return self::ACTION_NONE;
		}

		return self::isMediaError($error) ? self::ACTION_RESEND_AS_LINK : self::ACTION_NOTIFY_UNDELIVERED;
	}

	public static function isFailure(?int $status): bool
	{
		return in_array($status, [MessageStatus::UNDELIVERED, MessageStatus::FAILED, MessageStatus::ERROR], true);
	}

	/**
	 * Terminal successful delivery. Only these statuses free the correlation
	 * record; intermediate statuses (enqueued/sent/delayed) keep it in case a
	 * media failure arrives later.
	 */
	public static function isDelivered(?int $status): bool
	{
		return in_array($status, [MessageStatus::DELIVERED, MessageStatus::READ], true);
	}

	public static function isMediaError(string $error): bool
	{
		if ($error === '')
		{
			return false;
		}

		$code = mb_strtolower($error);
		if (in_array($code, Constants::MEDIA_ERROR_CODES, true))
		{
			return true;
		}

		// Stay permissive for future media-* codes not yet in the known list.
		return str_starts_with($code, 'media');
	}

	public function handle(string $requestId, string $externalStatus, string $error): void
	{
		$status = (new StatusResolver())->resolveStatus($externalStatus);
		$action = self::resolveActionForStatus($status, $error);
		$record = $this->loadRecord($requestId);

		if ($action === self::ACTION_NONE)
		{
			// Free the correlation record only on terminal delivery; intermediate
			// statuses keep it so a later media failure can still resend the exact file.
			if ($record !== null && self::isDelivered($status))
			{
				$this->deleteRecord($requestId);
			}

			return;
		}

		// A duplicate failure callback for the same requestId is a no-op: the first
		// callback already resent the link and/or notified the operator.
		if ($record !== null && !empty($record['handled']))
		{
			return;
		}

		if (!Loader::includeModule('imconnector'))
		{
			return;
		}

		if ($record !== null)
		{
			$this->handleWithRecord($record, $action, $error);
			$this->markRecordHandled($requestId, $record);

			return;
		}

		$this->handleByConnectorMid($requestId, $action, $error);
	}

	/**
	 * Acts on the exact file remembered at send time (per requestId).
	 *
	 * @param array{imMessageId:int,imChatId:int,connectorChatId:string,line:int,fileLink:string,fileName:string} $record
	 */
	protected function handleWithRecord(array $record, string $action, string $error): void
	{
		$context = self::contextFromRecord($record);

		if ($action === self::ACTION_RESEND_AS_LINK)
		{
			$text = self::buildFileLinkText((string)($record['fileName'] ?? ''), (string)($record['fileLink'] ?? ''));

			// The client still gets the file through the link, so a successful resend
			// must not mark the message undelivered for the operator.
			if ($text !== '' && $this->resendText($context, $text))
			{
				return;
			}
		}

		$this->notifyUndelivered($context, $error);
	}

	/**
	 * Compatibility path: resolve the IM message via CONNECTOR_MID. Used when the
	 * correlation record is gone (evicted cache) or the message was sent before
	 * the store existed.
	 */
	protected function handleByConnectorMid(string $requestId, string $action, string $error): void
	{
		$context = $this->resolveMessageContext($requestId);
		if ($context === null)
		{
			return;
		}

		if ($action === self::ACTION_RESEND_AS_LINK && $this->resendFilesAsLink($context))
		{
			return;
		}

		$this->notifyUndelivered($context, $error);
	}

	/**
	 * @param array{imMessageId:int,imChatId:int,connectorChatId:string,line:int,fileLink:string,fileName:string} $record
	 * @return array{messageId:int,chatId:int,line:int,connectorChatId:string}
	 */
	public static function contextFromRecord(array $record): array
	{
		return [
			'messageId' => (int)($record['imMessageId'] ?? 0),
			'chatId' => (int)($record['imChatId'] ?? 0),
			'line' => (int)($record['line'] ?? 0),
			'connectorChatId' => (string)($record['connectorChatId'] ?? ''),
		];
	}

	public static function buildFileLinkText(string $fileName, string $fileLink): string
	{
		if ($fileLink === '')
		{
			return '';
		}

		return $fileName !== '' ? $fileName . ': ' . $fileLink : $fileLink;
	}

	protected function loadRecord(string $requestId): ?array
	{
		return DeliveryFallbackStore::get($requestId);
	}

	protected function deleteRecord(string $requestId): void
	{
		DeliveryFallbackStore::delete($requestId);
	}

	/**
	 * Marks the record as handled and keeps it until it expires by TTL, so a
	 * duplicate failure callback for the same requestId can be recognized and
	 * ignored instead of triggering another resend/notification.
	 *
	 * @param array{imMessageId:int,imChatId:int,connectorChatId:string,line:int,fileLink:string,fileName:string} $record
	 */
	protected function markRecordHandled(string $requestId, array $record): void
	{
		$record['handled'] = true;
		DeliveryFallbackStore::save($requestId, $record);
	}

	/**
	 * Resolves the IM message that was delivered under the given Edna request id.
	 *
	 * @return array{messageId:int,chatId:int,line:int,connectorChatId:string}|null
	 */
	protected function resolveMessageContext(string $requestId): ?array
	{
		if (!Loader::includeModule('im'))
		{
			return null;
		}

		$messageIds = \CIMMessageParam::GetMessageIdByParam('CONNECTOR_MID', $requestId);
		$messageId = (int)($messageIds[0] ?? 0);
		if ($messageId <= 0)
		{
			return null;
		}

		$message = new \Bitrix\Im\V2\Message($messageId);
		if ($message->getMessageId() !== $messageId)
		{
			return null;
		}

		$chat = $message->getChat();
		if ($chat->getEntityType() !== 'LINES')
		{
			return null;
		}

		$entityId = (string)$chat->getEntityId();
		[$connectorId, $lineId, $connectorChatId] = array_pad(explode('|', $entityId), 3, '');
		if ($connectorId !== Library::ID_EDNA_WHATSAPP_CONNECTOR || $connectorChatId === '')
		{
			return null;
		}

		return [
			'messageId' => $messageId,
			'chatId' => (int)$chat->getChatId(),
			'line' => (int)$lineId,
			'connectorChatId' => $connectorChatId,
		];
	}

	/**
	 * Builds the receivingError callback payload for \Bitrix\ImConnector\Input.
	 *
	 * The messageservice provider Input wraps this flat array into a single
	 * element list (its data), which Base\Input::receivingError() iterates as the
	 * list of error records. Each record uses the canonical keys read by
	 * Connectors\Base::receivedErrorNotSendMessageChat: code, chatId (IM chat id),
	 * messageId (IM message id), messageConnector.
	 *
	 * @param array{messageId:int,chatId:int,line:int,connectorChatId:string} $context
	 * @see \Bitrix\ImConnector\Provider\Base\Input::receivingError
	 * @see \Bitrix\ImConnector\Connectors\Base::receivedErrorNotSendMessageChat
	 * @see \Bitrix\ImConnectorServer\Connectors\Avito::reportExpiredTokenIfAny canonical cloud format
	 */
	public static function buildUndeliveredPayload(array $context, string $error): array
	{
		$error = mb_substr($error, 0, self::MAX_OPERATOR_ERROR_LENGTH);

		return [
			'CONNECTOR' => Library::ID_EDNA_WHATSAPP_CONNECTOR,
			'BX_COMMAND' => 'receivingError',
			'code' => Library::ERROR_CONNECTOR_NOT_SEND_MESSAGE_CHAT,
			'chatId' => $context['chatId'],
			'messageId' => $context['messageId'],
			'messageConnector' => $error,
			'externalChatId' => $context['connectorChatId'],
			'chat' => ['id' => $context['connectorChatId']],
		];
	}

	/**
	 * Builds one message element for \Bitrix\ImConnector\Output::sendMessage,
	 * matching the shape produced by the outgoing Open Line path.
	 *
	 * @param array{messageId:int,chatId:int,line:int,connectorChatId:string} $context
	 * @see \Bitrix\ImConnector\Provider\Messageservice\Output::sendMessage
	 */
	public static function buildResendMessage(array $context, string $text): array
	{
		return [
			'im' => [],
			'chat' => ['id' => $context['connectorChatId']],
			'message' => ['text' => $text],
		];
	}

	/**
	 * Delivers the failure to the operator: the original message is marked
	 * undelivered and a system notice is posted into the chat.
	 *
	 * @param array{messageId:int,chatId:int,line:int,connectorChatId:string} $context
	 */
	protected function notifyUndelivered(array $context, string $error): void
	{
		$portal = new Input(self::buildUndeliveredPayload($context, $error));
		$portal->reception();
	}

	/**
	 * Resends the failed attachment to the client as a plain text link. The
	 * fallback is text-only, so it cannot trigger a further media failure and
	 * does not loop.
	 *
	 * @param array{messageId:int,chatId:int,line:int,connectorChatId:string} $context
	 * @return bool True when the link was actually sent to the client.
	 */
	protected function resendFilesAsLink(array $context): bool
	{
		$text = $this->buildFilesLinkText($context['messageId']);
		if ($text === '')
		{
			return false;
		}

		return $this->resendText($context, $text);
	}

	/**
	 * Sends a single plain text message to the client. The fallback is text-only,
	 * so it cannot trigger a further media failure and does not loop.
	 *
	 * @param array{messageId:int,chatId:int,line:int,connectorChatId:string} $context
	 * @return bool True when the text was actually sent to the client.
	 */
	protected function resendText(array $context, string $text): bool
	{
		$output = new Output(Library::ID_EDNA_WHATSAPP_CONNECTOR, $context['line']);
		$result = $output->sendMessage([self::buildResendMessage($context, $text)]);

		return $result->isSuccess();
	}

	/**
	 * Picks the files to resend when there is no correlation record.
	 *
	 * CONNECTOR_MID resolved this message, and it holds the request id of the last
	 * send, that is of the last file: every send overwrites the param. Resending
	 * every file would duplicate the ones the client has already received.
	 *
	 * @param array $fileIds Files of the message in send order.
	 * @return array
	 */
	public static function pickFallbackFileIds(array $fileIds): array
	{
		$lastFileId = end($fileIds);

		return $lastFileId === false ? [] : [$lastFileId];
	}

	private function buildFilesLinkText(int $messageId): string
	{
		if (!Loader::includeModule('disk') || !Loader::includeModule('im'))
		{
			return '';
		}

		$message = new \Bitrix\Im\V2\Message($messageId);
		$fileIds = self::pickFallbackFileIds($message->getFileIds());
		if (empty($fileIds))
		{
			return '';
		}

		$links = [];
		foreach (\Bitrix\Disk\File::loadBatchById($fileIds) as $fileModel)
		{
			$link = \CIMDisk::GetFileLink($fileModel);
			if (is_string($link) && $link !== '')
			{
				$links[] = self::buildFileLinkText((string)$fileModel->getName(), $link);
			}
		}

		return implode("\n", $links);
	}
}
