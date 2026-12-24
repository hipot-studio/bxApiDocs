<?php

declare(strict_types=1);

namespace Bitrix\Mail\Infrastructure\Rest\Controller;

use Bitrix\Mail\Helper\Dto\Message\SearchMessagesDto;
use Bitrix\Mail\Helper\Message\MessageActions;
use Bitrix\Mail\Infrastructure\Rest\Dto\MessageDto;
use Bitrix\Mail\Infrastructure\Rest\RequestParams;
use Bitrix\Mail\Infrastructure\Rest\Response\RemoveCrmActivityResponse;
use Bitrix\Mail\Helper\Message\MessageSearch;
use Bitrix\Mail\Helper\RecipientHelper;
use Bitrix\Mail\Helper\Message\MailboxMigrationActionException;
use Bitrix\Mail\Helper\Message\MessageSender;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\LoaderException;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Request\GetRequest;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\DeleteResponse;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

/**
 * REST controller for mail message operations.
 */
#[DtoType(MessageDto::class)]
class Message extends RestController
{
	private const MAX_LIMIT = 200;

	/** Error code of the delete permission refusal carried by the result of MessageActions. */
	private const DELETE_ACCESS_DENIED_ERROR = 'MAIL_MESSAGE_DELETE_ACCESS_DENIED';

	/**
	 * Endpoint: mail.message.get
	 *
	 * Returns a single message by ID with full content.
	 *
	 * @restMethod mail.message.get
	 * @param GetRequest $request id* — message identifier
	 * @return GetResponse {result: MessageDto}
	 */
	public function getAction(GetRequest $request): GetResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$messageId = (int)$request->id;

		$provider = new MessageSearch();

		try
		{
			$message = $provider->getMessageById($messageId, $userId);
		}
		catch (SystemException)
		{
			throw new EntityNotFoundException($messageId);
		}

		return new GetResponse($this->mapMessageToDto($message));
	}

	/**
	 * Endpoint: mail.message.list
	 *
	 * Searches messages across user's mailboxes.
	 * Uses REST V3 request structure (filter + pagination) with custom filter fields,
	 * because mail search is not ORM-backed.
	 *
	 * @restMethod mail.message.list
	 * Request params:
	 * - filter:
	 *   - int    mailboxId       Filter by mailbox ID
	 *   - string searchQuery     Full-text search query
	 *   - string dateFrom        Start date (ISO 8601)
	 *   - string dateTo          End date (ISO 8601)
	 *   - bool   isSeen          Read/unread filter
	 *   - bool   hasAttachments  Has attachments filter
	 *   - string folder          Folder name or path
	 * - pagination:
	 *   - int limit   Results per page (1-100, default 25)
	 *   - int offset  Offset from start
	 *
	 * @param ListRequest $request
	 * @return ListResponse {result: MessageDto[]}
	 * @throws RequestValidationException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	public function listAction(ListRequest $request): ListResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$limit = min($request->pagination?->getLimit() ?? SearchMessagesDto::DEFAULT_LIMIT, self::MAX_LIMIT);
		$offset = $request->pagination?->getOffset() ?? 0;

		try
		{
			$dto = SearchMessagesDto::fromArray([
				'mailboxId' => $params->getInt('mailboxId'),
				'searchQuery' => $params->getString('searchQuery'),
				'dateFrom' => $params->getString('dateFrom'),
				'dateTo' => $params->getString('dateTo'),
				'isSeen' => $params->getNullableBool('isSeen'),
				'hasAttachments' => $params->getNullableBool('hasAttachments'),
				'folder' => $params->getString('folder'),
				'limit' => $limit,
				'offset' => max(0, $offset),
			]);

			$provider = new MessageSearch();
			$messages = $provider->search($dto, $userId);
		}
		catch (MailboxMigrationActionException $e)
		{
			throw new RequestValidationException([
				new Error($e->getMessage(), $e->errorCode),
			]);
		}
		catch (SystemException $e)
		{
			throw new RequestValidationException([
				new Error($e->getMessage(), 'MESSAGE_LIST_FAILED'),
			]);
		}

		$collection = new DtoCollection(MessageDto::class);

		foreach ($messages as $message)
		{
			$collection->add($this->mapMessageToDto($message));
		}

		return new ListResponse($collection);
	}

	/**
	 * Endpoint: mail.message.send
	 *
	 * Sends a new email message. Saves to the IMAP Sent folder
	 * (if the sender's mailbox exists).
	 *
	 * @restMethod mail.message.send
	 * Request params:
	 * - string   from*     Sender email address (must be available for user)
	 * - string[] to*       Array of recipient email addresses or contact names
	 * - string   subject*  Email subject line
	 * - string   body*     Email body content (plain text or basic HTML)
	 * - string[] cc        CC recipients (optional)
	 * - string[] bcc       BCC recipients (optional)
	 * - int      senderId  Exact sender record identifier (optional)
	 * - int      mailboxId Exact mailbox identifier; takes priority over senderId (optional)
	 *
	 * @return ArrayResponse {success: bool, to: string[]}
	 */
	public function sendAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$from = $params->requireString('from');
		$subject = $params->requireString('subject');
		$body = $params->requireString('body');
		$senderId = $params->getInt('senderId');
		$mailboxId = $params->getInt('mailboxId');

		[$recipients, $cc, $bcc] = $this->resolveAddressLists(
			to: $params->requireArray('to'),
			cc: $params->getArray('cc'),
			bcc: $params->getArray('bcc'),
			userId: $userId,
		);

		$result = $this->executeSendingAction(
			static fn (): array => (new MessageSender())->send(
				from: $from,
				recipients: $recipients,
				subject: $subject,
				body: $body,
				userId: $userId,
				cc: $cc,
				bcc: $bcc,
				senderId: $senderId,
				mailboxId: $mailboxId,
			),
			'MESSAGE_SEND_FAILED',
		);

		return new ArrayResponse($result);
	}

	/**
	 * Endpoint: mail.message.reply
	 *
	 * Replies to an existing message: adds In-Reply-To header, inline attachments
	 * from the original, and the quoted original body. Saves to the IMAP Sent folder
	 * (if the sender's mailbox exists).
	 *
	 * @restMethod mail.message.reply
	 * Request params:
	 * - int      replyToMessageId*  Source message identifier
	 * - string   from*              Sender email address (must be available for user)
	 * - string[] to*                Array of recipient email addresses or contact names
	 * - string   subject*           Email subject line
	 * - string   body*              Email body content (plain text or basic HTML)
	 * - string[] cc                 CC recipients (optional)
	 * - string[] bcc                BCC recipients (optional)
	 * - int      senderId           Exact sender record identifier (optional)
	 * - int      mailboxId          Exact mailbox identifier; takes priority over senderId (optional)
	 *
	 * @return ArrayResponse {success: bool, to: string[]}
	 */
	public function replyAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->requireInt('replyToMessageId');
		$from = $params->requireString('from');
		$subject = $params->requireString('subject');
		$body = $params->requireString('body');
		$senderId = $params->getInt('senderId');
		$mailboxId = $params->getInt('mailboxId');

		[$recipients, $cc, $bcc] = $this->resolveAddressLists(
			to: $params->requireArray('to'),
			cc: $params->getArray('cc'),
			bcc: $params->getArray('bcc'),
			userId: $userId,
		);

		$result = $this->executeSendingAction(
			static fn (): array => (new MessageSender())->reply(
				messageId: $messageId,
				from: $from,
				recipients: $recipients,
				subject: $subject,
				body: $body,
				userId: $userId,
				cc: $cc,
				bcc: $bcc,
				senderId: $senderId,
				mailboxId: $mailboxId,
			),
			'MESSAGE_REPLY_FAILED',
		);

		return new ArrayResponse($result);
	}

	/**
	 * Endpoint: mail.message.forward
	 *
	 * Forwards an existing message: includes all attachments from the original
	 * and the quoted original body. Saves to the IMAP Sent folder (if the sender's
	 * mailbox exists).
	 *
	 * @restMethod mail.message.forward
	 * Request params:
	 * - int      forwardMessageId*  Source message identifier
	 * - string   from*              Sender email address (must be available for user)
	 * - string[] to*                Array of recipient email addresses or contact names
	 * - string   subject*           Email subject line
	 * - string   body*              Email body content (plain text or basic HTML)
	 * - string[] cc                 CC recipients (optional)
	 * - string[] bcc                BCC recipients (optional)
	 * - int      senderId           Exact sender record identifier (optional)
	 * - int      mailboxId          Exact mailbox identifier; takes priority over senderId (optional)
	 *
	 * @return ArrayResponse {success: bool, to: string[]}
	 */
	public function forwardAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->requireInt('forwardMessageId');
		$from = $params->requireString('from');
		$subject = $params->requireString('subject');
		$body = $params->requireString('body');
		$senderId = $params->getInt('senderId');
		$mailboxId = $params->getInt('mailboxId');

		[$recipients, $cc, $bcc] = $this->resolveAddressLists(
			to: $params->requireArray('to'),
			cc: $params->getArray('cc'),
			bcc: $params->getArray('bcc'),
			userId: $userId,
		);

		$result = $this->executeSendingAction(
			static fn (): array => (new MessageSender())->forward(
				messageId: $messageId,
				from: $from,
				recipients: $recipients,
				subject: $subject,
				body: $body,
				userId: $userId,
				cc: $cc,
				bcc: $bcc,
				senderId: $senderId,
				mailboxId: $mailboxId,
			),
			'MESSAGE_FORWARD_FAILED',
		);

		return new ArrayResponse($result);
	}

	private function executeSendingAction(callable $action, string $fallbackCode): array
	{
		try
		{
			return $action();
		}
		catch (MailboxMigrationActionException $exception)
		{
			throw new RequestValidationException([
				new Error($exception->getMessage(), $exception->errorCode),
			]);
		}
		catch (SystemException $exception)
		{
			throw new RequestValidationException([
				new Error($exception->getMessage(), $fallbackCode),
			]);
		}
	}

	/**
	 * @param string[] $to
	 * @param string[] $cc
	 * @param string[] $bcc
	 * @return array{0: string[], 1: string[], 2: string[]}
	 */
	private function resolveAddressLists(array $to, array $cc, array $bcc, int $userId): array
	{
		$helper = new RecipientHelper();

		try
		{
			$recipients = $helper->resolveRecipients($to, $userId);
			$cc = !empty($cc) ? $helper->resolveRecipients($cc, $userId) : [];
			$bcc = !empty($bcc) ? $helper->resolveRecipients($bcc, $userId) : [];
		}
		catch (SystemException $e)
		{
			throw new RequestValidationException([
				new Error($e->getMessage(), 'RESOLVE_RECIPIENTS_ERROR'),
			]);
		}

		if (empty($recipients))
		{
			throw new RequestValidationException([
				new Error('No valid recipients provided.', 'NO_RECIPIENTS'),
			]);
		}

		return [$recipients, $cc, $bcc];
	}

	/**
	 * Endpoint: mail.message.createCrmActivity
	 *
	 * Creates a CRM activity from a mail message.
	 *
	 * @restMethod mail.message.createCrmActivity
	 * Request params:
	 * - int messageId*  Message identifier
	 *
	 * @return BooleanResponse {result: true} on success
	 */
	public function createCrmActivityAction(): BooleanResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$result = MessageActions::createCrmActivity($messageId, userId: $userId);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		return new BooleanResponse(true);
	}

	/**
	 * Endpoint: mail.message.removeCrmActivity
	 *
	 * Removes a CRM activity binding from a mail message. Only the activities the user may delete are
	 * deleted; the others stay, and so does the binding of the message to them.
	 *
	 * @restMethod mail.message.removeCrmActivity
	 * Request params:
	 * - int messageId*  Message identifier
	 *
	 * @return DeleteResponse {result: true, deletedCount: int, totalCount: int, complete: bool} on success;
	 *                        complete is false while activities of others are left in CRM
	 */
	public function removeCrmActivityAction(): DeleteResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$result = MessageActions::removeCrmActivity($messageId, $userId);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new RemoveCrmActivityResponse(
			deletedCount: (int)($data['deletedCount'] ?? 0),
			totalCount: (int)($data['totalCount'] ?? 0),
			complete: ($data['complete'] ?? true) === true,
		);
	}

	/**
	 * Get a page of the conversation branch a message belongs to, paged from the newest end.
	 * Parallel branches (other replies to the same message) are not included.
	 *
	 * @restMethod mail.message.thread
	 * Request params:
	 * - int  id*         Message identifier the branch is assembled around
	 * - int  limit       Messages per page (default 20; max 50 with bodies, 100 in headers mode)
	 * - int  offset      Messages to skip, counted from the newest (default 0)
	 * - bool withBodies  Include message bodies in response (default true)
	 *
	 * @return ArrayResponse {result: MessageData[] in chronological order, total: int, hasMore: bool}
	 */
	public function threadAction(GetRequest $request): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$messageId = (int)$request->id;
		$params = new RequestParams($this->getRequest()->getJsonList());

		// limit and offset are clamped by the service
		$limit = (int)$params->getInt('limit', MessageSearch::THREAD_PAGE_SIZE_DEFAULT);
		$offset = (int)$params->getInt('offset', 0);
		$withBodies = $params->getBool('withBodies', true);

		$provider = new MessageSearch();

		try
		{
			$result = $provider->getMessageThread($messageId, $userId, $limit, $offset, $withBodies);
		}
		catch (SystemException)
		{
			throw new EntityNotFoundException($messageId);
		}

		return self::buildThreadEnvelope($result);
	}

	/**
	 * Raw data keeps total and hasMore beside the message list: without the flag
	 * RestApiServer::processResponse would wrap the whole envelope into 'result' again.
	 */
	protected static function buildThreadEnvelope(array $threadResult): ArrayResponse
	{
		return (new ArrayResponse([
			'result' => $threadResult['messages'] ?? [],
			'total' => (int)($threadResult['total'] ?? 0),
			'hasMore' => (bool)($threadResult['hasMore'] ?? false),
		]))->setShowRawData(true);
	}

	/**
	 * Move messages to a folder, spam, or trash.
	 *
	 * @restMethod mail.message.moveToFolder
	 * Request params:
	 * - int[]  messageIds*  Array of message identifiers
	 * - string action*      Action: "move", "spam", or "delete"
	 * - string folder       Target folder name (required when action is "move")
	 */
	public function moveToFolderAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageIds = $params->requireArray('messageIds');
		$action = $params->requireString('action');
		$folder = $params->getString('folder');

		if ($action === 'move' && ($folder === null || $folder === ''))
		{
			throw new RequestValidationException([
				new Error('Parameter "folder" is required when action is "move".', 'MISSING_FOLDER'),
			]);
		}

		$result = match ($action)
		{
			'move' => MessageActions::moveToFolderByMessageIds($messageIds, $folder, $userId),
			'spam' => MessageActions::markAsSpamByMessageIds($messageIds, $userId),
			'delete' => MessageActions::deleteByMessageIds($messageIds, $userId),
			default => throw new RequestValidationException([
				new Error('Parameter "action" must be "move", "spam", or "delete".', 'INVALID_ACTION'),
			]),
		};

		if (!$result->isSuccess())
		{
			foreach ($result->getErrors() as $error)
			{
				// A refusal by rights is not a malformed request: it answers 403, other errors stay 400
				if ($error->getCode() === self::DELETE_ACCESS_DENIED_ERROR)
				{
					throw new AccessDeniedException();
				}
			}

			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new ArrayResponse([
			'success' => true,
			'movedCount' => (int)($data['affectedCount'] ?? 0),
			'action' => $action,
		]);
	}

	/**
	 * Create a task from a mail message.
	 *
	 * @restMethod mail.message.createTask
	 * Request params:
	 * - int    messageId*     Message identifier
	 * - string title          Task title (defaults to email subject)
	 * - int    responsibleId  Responsible user ID (defaults to current user)
	 * - string description    Task description
	 */
	public function createTaskAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$result = MessageActions::createTask(
			messageId: $messageId,
			userId: $userId,
			title: $params->getString('title'),
			responsibleId: $params->getInt('responsibleId'),
			description: $params->getString('description'),
		);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new ArrayResponse([
			'success' => true,
			'taskId' => $data['taskId'],
			'messageId' => $messageId,
		]);
	}

	/**
	 * Create a calendar event from a mail message.
	 *
	 * @restMethod mail.message.createCalendarEvent
	 * Request params:
	 * - int    messageId*   Message identifier
	 * - string dateFrom*    Start date in 'Y-m-d H:i:s' format (e.g. '2026-04-15 10:00:00')
	 * - string dateTo*      End date in 'Y-m-d H:i:s' format (e.g. '2026-04-15 11:00:00')
	 * - string name         Event name (defaults to email subject)
	 * - string description  Event description
	 */
	public function createCalendarEventAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$dateFrom = $params->requireString('dateFrom');
		$dateTo = $params->requireString('dateTo');

		$result = MessageActions::createCalendarEvent(
			messageId: $messageId,
			userId: $userId,
			dateFrom: $dateFrom,
			dateTo: $dateTo,
			name: $params->getString('name'),
			description: $params->getString('description'),
		);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new ArrayResponse([
			'success' => true,
			'eventId' => $data['eventId'],
			'messageId' => $messageId,
		]);
	}

	/**
	 * Create a group chat from a mail message.
	 *
	 * @restMethod mail.message.createChat
	 * Request params:
	 * - int messageId*  Message identifier
	 */
	public function createChatAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$result = MessageActions::createChat(
			messageId: $messageId,
			userId: $userId,
		);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new ArrayResponse([
			'success' => true,
			'chatId' => $data['chatId'],
			'messageId' => $messageId,
			'existing' => $data['existing'] ?? false,
		]);
	}

	/**
	 * Create a feed post from a mail message.
	 *
	 * @restMethod mail.message.createFeedPost
	 * Request params:
	 * - int    messageId*  Message identifier
	 * - string title       Post title (defaults to email subject)
	 */
	public function createFeedPostAction(): ArrayResponse
	{
		$userId = (int)CurrentUser::get()->getId();
		$params = new RequestParams($this->getRequest()->getJsonList());

		$messageId = $params->getInt('messageId', 0);
		if ($messageId <= 0)
		{
			throw new RequestValidationException([
				new Error('Parameter "messageId" is required.', 'MISSING_MESSAGE_ID'),
			]);
		}

		$result = MessageActions::createFeedPost(
			messageId: $messageId,
			userId: $userId,
			title: $params->getString('title'),
		);

		if (!$result->isSuccess())
		{
			throw new RequestValidationException($result->getErrors());
		}

		$data = $result->getData();

		return new ArrayResponse([
			'success' => true,
			'postId' => $data['postId'],
			'messageId' => $messageId,
		]);
	}

	private function mapMessageToDto(array $message): MessageDto
	{
		$dto = new MessageDto();
		$dto->id = $message['id'] ?? null;
		$dto->mailboxId = $message['mailboxId'] ?? null;
		$dto->mailboxEmail = $message['mailboxEmail'] ?? null;
		$dto->subject = $message['subject'] ?? null;
		$dto->from = $message['from'] ?? null;
		$dto->to = $message['to'] ?? null;
		$dto->cc = $message['cc'] ?? null;
		$dto->date = $message['date'] ?? null;
		$dto->isSeen = $message['isSeen'] ?? null;
		$dto->hasAttachments = $message['hasAttachments'] ?? null;
		$dto->url = $message['url'] ?? null;
		$dto->bindings = $message['bindings'] ?? null;
		$dto->body = $message['body'] ?? null;

		return $dto;
	}
}
