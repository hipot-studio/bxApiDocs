<?php

namespace Bitrix\Im\V2\Controller\Chat;

use Bitrix\Im\V2\Analytics\MessageAnalytics;
use Bitrix\Im\Model\ChatTable;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Chat\Copilot\CopilotTitle;
use Bitrix\Im\V2\Chat\Copilot\Title\PreliminaryTitleResultRegistry;
use Bitrix\Im\V2\Controller\BaseController;
use Bitrix\Im\V2\Controller\Filter\CheckActionAccess;
use Bitrix\Im\V2\Controller\Filter\CheckThreadPostAccess;
use Bitrix\Im\V2\Controller\Filter\PlatformContext;
use Bitrix\Im\V2\Controller\Filter\DiskQuickAccessGrantor;
use Bitrix\Im\V2\Entity\View\ViewCollection;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\Im\V2\Message\Delete\DisappearService;
use Bitrix\Im\V2\Message\Forward\ForwardMessageCollection;
use Bitrix\Im\V2\Message\Forward\ForwardResult;
use Bitrix\Im\V2\Message\Forward\ForwardResultFormatter;
use Bitrix\Im\V2\Message\Forward\ForwardService;
use Bitrix\Im\V2\Message\MessageError;
use Bitrix\Im\V2\Message\PushFormat;
use Bitrix\Im\V2\Message\Send\FieldsValidationService;
use Bitrix\Im\V2\Message\Update\UpdateService;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\MessageCollection;
use Bitrix\Im\V2\Message\MessageService;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Im\V2\Reading\Reader;
use Bitrix\Im\V2\Reading\Unreader;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\CurrentUser;

class Message extends BaseController
{
	protected const MAX_MESSAGES_COUNT = 100;
	protected const MESSAGE_ON_PAGE_COUNT = 50;
	private const ALLOWED_FIELDS_UPDATE = [
		'MESSAGE',
		'ATTACH',
		'KEYBOARD',
		'MENU',
		'BLOCK',
		'FILE_ID',
	];
	private const ALLOWED_FIELDS_SEND = [
		'MESSAGE',
		'ATTACH',
		'SYSTEM',
		'KEYBOARD',
		'MENU',
		'URL_PREVIEW',
		'SKIP_CONNECTOR',
		'TEMPLATE_ID',
		'REPLY_ID',
		'BOT_ID',
		'COPILOT',
		'SILENT_CONNECTOR',
		'STICKER_PARAMS',
		'AI_ASSISTANT',
		'BLOCK',
		'CONTACT',
	];

	public function getPrimaryAutoWiredParameter()
	{
		return new ExactParameter(
			\Bitrix\Im\V2\Message::class,
			'message',
			function ($className, int $id) {
				return new \Bitrix\Im\V2\Message($id);
			}
		);
	}

	public function getAutoWiredParameters()
	{
		return array_merge([
			new ExactParameter(
				MessageCollection::class,
				'messages',
				function($className, array $ids) {
					return $this->getMessagesByIds($ids);
				}
			),

			new ExactParameter(
				MessageCollection::class,
				'forwardMessages',
				function($className, array $fields) {
					$forwardIds = $fields['forwardIds'] ?? [];

					if (empty($forwardIds))
					{
						return null;
					}

					if (count($forwardIds) > self::MAX_MESSAGES_COUNT)
					{
						$this->addError(new MessageError(MessageError::TOO_MANY_MESSAGES));

						return null;
					}

					$forwardIds = array_map('intval', $forwardIds);
					$messageCollection = new ForwardMessageCollection($forwardIds);
					if ($messageCollection->count() !== count(array_unique($forwardIds)))
					{
						$this->addError(new MessageError(MessageError::NOT_FOUND));

						return null;
					}
					foreach ($messageCollection as $message)
					{
						$messageId = $message->getId();

						$uuid = array_search($messageId, $forwardIds, true);
						if (is_string($uuid))
						{
							$message->setForwardUuid($uuid);

							if ($message->getForwardUuid() === null)
							{
								$this->addError(new MessageError(MessageError::WRONG_UUID));

								return null;
							}
						}
					}

					return $messageCollection;
				}
			),
		], parent::getAutoWiredParameters());
	}

	public function configureActions()
	{
		return [
			'send' => [
				'+prefilters' => [
					// ahead of the general check, which answers every refusal alike: a discussion has
					// reasons of its own to refuse, and each of them is a different text on the client
					new CheckThreadPostAccess(),
					new CheckActionAccess(Action::Send),
					new PlatformContext(),
				],
			],
			'update' => [
				'+prefilters' => [
					new PlatformContext(),
				],
			],
			'pin' => [
				'+prefilters' => [
					new CheckActionAccess(Action::PinMessage),
				],
			],
			'unpin' => [
				'+prefilters' => [
					new CheckActionAccess(Action::PinMessage),
				],
			],
			'list' => [
				'+prefilters' => [
					new DiskQuickAccessGrantor(),
				],
			],
		];
	}

	/**
	 * @restMethod im.v2.Chat.Message.read
	 */
	public function readAction(Reader $reader, CurrentUser $user, MessageCollection $messages): ?array
	{
		$readResult = $reader->read($messages, (int)$user->getId());

		return $this->formReadResult($messages->getCommonChat(), $readResult);
	}

	/**
	 * @restMethod im.v2.Chat.Message.tailViewers
	 */
	public function tailViewersAction(
		\Bitrix\Im\V2\Message $message,
		array $filter = [],
		array $order = [],
		int $limit = 50,
		string $includeViewedCount = 'N',
	): ?array
	{
		$viewFilter = [
			'LAST_ID' => isset($filter['lastId']) ? (int)$filter['lastId'] : null,
			'MESSAGE_ID' => $message->getId(),
		];
		$viewOrder = ['ID' => $order['id'] ?? 'DESC'];
		$limit = $this->getLimit($limit);

		$views = ViewCollection::find($viewFilter, $viewOrder, $limit);

		$rest = $this->toRestFormatWithPaginationData([$views], $limit, $views->getTailPageSize());
		if ($this->convertCharToBool($includeViewedCount))
		{
			$rest['viewedCount'] = $message->getViewedCount();
		}

		return $rest;
	}

	/**
	 * @restMethod im.v2.Chat.Message.mark
	 */
	public function markAction(\Bitrix\Im\V2\Message $message): ?array
	{
		$markResult = $message->mark();

		if (!$markResult->isSuccess())
		{
			$this->addErrors($markResult->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * Marks the chat unread starting from the message: real unread rows plus a rolled back read
	 * position, unlike `mark` which only writes the read-later flag of the recent row.
	 *
	 * The typed `Message` argument is what brings access, history start and tariff checks from the
	 * base prefilter chain: an int id with a lookup inside would leave that filter with nothing to do.
	 *
	 * @restMethod im.v2.Chat.Message.unread
	 */
	public function unreadAction(Unreader $unreader, CurrentUser $user, \Bitrix\Im\V2\Message $message): ?array
	{
		$unreadResult = $unreader->unreadTo($message, (int)$user->getId());

		if (!$unreadResult->isSuccess())
		{
			$this->addErrors($unreadResult->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Chat.Message.list
	 */
	public function listAction(Chat $chat, int $limit = self::MESSAGE_ON_PAGE_COUNT, string $ignoreMark = 'N'): ?array
	{
		$limit = $this->getContextRadius($limit);
		$messageService = new MessageService($chat->getLoadContextMessage($this->convertCharToBool($ignoreMark)));
		$messages = $messageService->getMessageContext($limit, \Bitrix\Im\V2\Message::REST_FIELDS)->getResult();

		return $this->enrichCopilotVotes(
			$messageService->fillContextPaginationData($this->toRestFormat($messages), $messages, $limit)
		);
	}

	/**
	 * @restMethod im.v2.Chat.Message.getContext
	 */
	public function getContextAction(\Bitrix\Im\V2\Message $message, int $range = self::MESSAGE_ON_PAGE_COUNT): ?array
	{
		$range = $this->getContextRadius($range);
		$messageService = new MessageService($message);
		$messages = $messageService->getMessageContext($range, \Bitrix\Im\V2\Message::REST_FIELDS)->getResult();

		return $this->enrichCopilotVotes(
			$messageService->fillContextPaginationData($this->toRestFormat($messages), $messages, $range)
		);
	}

	/**
	 * The radius of the context around a message, unlike a plain limit: zero and below are not an
	 * invalid value here but a request for the message itself, and the published methods have always
	 * answered exactly that. Normalisation touches only the upper bound.
	 */
	private function getContextRadius(int $radius): int
	{
		return $radius <= 0 ? 0 : $this->getLimit($radius);
	}

	/**
	 * @restMethod im.v2.Chat.Message.tail
	 */
	public function tailAction(Chat $chat, array $filter = [], array $order = [], int $limit = 50): ?array
	{
		[$messageFilter, $messageOrder] = $this->prepareParamsForTail($chat, $filter, $order);

		return $this->getMessages($messageFilter, $messageOrder, $limit);
	}

	/**
	 * @restMethod im.v2.Chat.Message.search
	 */
	public function searchAction(Chat $chat, array $filter = [], array $order = [], int $limit = 50): ?array
	{
		[$messageFilter, $messageOrder] = $this->prepareParamsForSearch($chat, $filter, $order);

		return $this->getMessages($messageFilter, $messageOrder, $limit);
	}

	/**
	 * @restMethod im.v2.Chat.Message.pin
	 */
	public function pinAction(\Bitrix\Im\V2\Message $message): ?array
	{
		$pinResult = $message->pin();

		if (!$pinResult->isSuccess())
		{
			$this->addErrors($pinResult->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * @restMethod im.v2.Chat.Message.unpin
	 */
	public function unpinAction(\Bitrix\Im\V2\Message $message): ?array
	{
		$unpinResult = $message->unpin();

		if (!$unpinResult->isSuccess())
		{
			$this->addErrors($unpinResult->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * A personal mark carries no right to pin for the whole chat: in a channel a plain member may not
	 * pin, but marking a message for themselves stays available. Access to the message itself is
	 * checked by the entity prefilter of the base controller.
	 *
	 * @restMethod im.v2.Chat.Message.pinPersonal
	 */
	public function pinPersonalAction(\Bitrix\Im\V2\Message $message): ?array
	{
		$pinResult = $message->pinPersonal();

		if (!$pinResult->isSuccess())
		{
			$this->addErrors($pinResult->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * @restMethod im.v2.Chat.Message.unpinPersonal
	 */
	public function unpinPersonalAction(\Bitrix\Im\V2\Message $message): ?array
	{
		$unpinResult = $message->unpinPersonal();

		if (!$unpinResult->isSuccess())
		{
			$this->addErrors($unpinResult->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * @restMethod im.v2.Chat.Message.delete
	 */
	public function deleteAction(\Bitrix\Im\V2\MessageCollection $messages): ?array
	{
		if ($messages->count() > MessageService::getMultipleActionMessageLimit())
		{
			$this->addError(new MessageError(MessageError::TOO_MANY_MESSAGES));

			return null;
		}

		$service = new DeleteService($messages);
		$result = $service->delete();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Chat.Message.disappear
	 */
	public function disappearAction(\Bitrix\Im\V2\Message $message, int $hours): ?bool
	{
		$deleteService = DeleteService::getInstanceByMessage($message);

		if ($deleteService->canDelete($message->getId()) !== DeletionMode::Complete)
		{
			$this->addError(new MessageError(MessageError::ACCESS_DENIED));

			return null;
		}

		$result = DisappearService::disappearMessage($message, $hours);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return true;
	}

	/**
	 * @restMethod im.v2.Chat.Message.send
	 */
	public function sendAction(
		Chat $chat,
		?\CRestServer $restServer = null,
		array $fields = [],
		?MessageCollection $forwardMessages = null
	): ?array
	{
		if (!empty($this->getErrors()))
		{
			return null;
		}
		if (
			$forwardMessages !== null
			&& $forwardMessages->count() > MessageService::getMultipleActionMessageLimit()
		)
		{
			$this->addError(new MessageError(MessageError::TOO_MANY_MESSAGES));

			return null;
		}

		$fields['message'] = $this->getRawValue('fields')['message'] ?? $fields['message'] ?? null;
		$fields = $this->prepareFields($fields, self::ALLOWED_FIELDS_SEND);
		$result = (new FieldsValidationService($chat, $fields, $restServer))->prepareFields($forwardMessages);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$sentFromUi = $restServer === null;
		$fields = $result->getResult();
		$messageId = null;

		if (!empty($fields))
		{
			$fields['SKIP_USER_CHECK'] = 'Y';
			$fields['WAIT_FULL_EXECUTION'] = 'N';

			if ($sentFromUi)
			{
				$fields['SENT_FROM_UI'] = true;
			}

			$messageId = \CIMMessenger::Add($fields);
		}

		if (isset($forwardMessages) && $forwardMessages->count() > 0)
		{
			$forwardResult = $this->sendForwardMessages($chat, $forwardMessages, $sentFromUi);
			$forwardResultFormatter = new ForwardResultFormatter($forwardResult);

			foreach ($forwardMessages as $message)
			{
				if ($forwardResult instanceof ForwardResult && $forwardResult->isMessageSuccessful($message))
				{
					$this->addForwardMessageAnalytics($message, $chat);
				}
			}
		}

		if ($messageId === false && !isset($forwardResultFormatter))
		{
			$this->addError(new MessageError(MessageError::SENDING_FAILED));

			return null;
		}
		if (!$messageId && isset($forwardResultFormatter) && !$forwardResultFormatter->hasSuccess())
		{
			$errors = $forwardResultFormatter->getErrors();
			if (empty($errors))
			{
				$this->addError(new MessageError(MessageError::SENDING_FAILED));
			}
			else
			{
				$this->addErrors($errors);
			}

			return null;
		}

		$response = [
			'id' => $messageId ?: null,
			'uuidMap' => isset($forwardResultFormatter) ? $forwardResultFormatter->getUuidMap() : [],
			'failureMap' => isset($forwardResultFormatter) ? $forwardResultFormatter->getFailureMap() : [],
		];
		$legacyFailureMap = isset($forwardResultFormatter)
			? $forwardResultFormatter->getLegacyFailureMap()
			: [];
		if (!empty($legacyFailureMap))
		{
			$response['legacyFailureMap'] = $legacyFailureMap;
		}

		$copilotTitle = PreliminaryTitleResultRegistry::take($chat->getChatId());
		if ($copilotTitle !== null)
		{
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$current = ChatTable::query()->setSelect(['TITLE'])->where('ID', $chat->getChatId())->fetch();
				$title = new CopilotTitle($chat->getChatId());
				if ($current && $current['TITLE'] === $copilotTitle && $title->isDefaultMarked() && $title->isCustom())
				{
					$response['copilotTitle'] = [
						'chatId' => $chat->getChatId(),
						'dialogId' => $chat->getDialogId(),
						'name' => $copilotTitle,
					];
				}
			}
			catch (\Throwable)
			{
				// Optional title metadata must not turn a saved message into a failed send response.
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}

		if ($chat instanceof Chat\CommentChat)
		{
			$response['commentInfo'] = [
				'chatId' => (int)$chat->getId(),
				'dialogId' => $chat->getDialogId(),
				'messageId' => $chat->getParentMessageId(),
				'replyCount' => $chat->getReplyCount(),
			];
		}

		return $response;
	}

	protected function addForwardMessageAnalytics(\Bitrix\Im\V2\Message $message, Chat $targetChat): void
	{
		(new MessageAnalytics($message))->addShareMessage($targetChat);
	}

	/**
	 * @restMethod im.v2.Chat.Message.update
	 */
	public function updateAction(
		\Bitrix\Im\V2\Message $message,
		?\CRestServer $restServer = null,
		array $fields = [],
		string $urlPreview = 'Y',
		int $botId = 0
	): ?array
	{
		$fields['message'] = $this->getRawValue('fields')['message'] ?? $fields['message'] ?? null;
		$fields = $this->prepareFields($fields, self::ALLOWED_FIELDS_UPDATE);
		$message->setBotId($botId);
		$result = (new UpdateService($message))
			->setUrlPreview($this->convertCharToBool($urlPreview))
			->update($fields)
		;

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Chat.Message.inform
	 */
	public function informAction(
		\Bitrix\Im\V2\Message $message
	): ?array
	{
		$chat = $message->getChat();
		if (!($chat instanceof Chat\PrivateChat))
		{
			$this->addError(new Chat\ChatError(Chat\ChatError::WRONG_CHAT_TYPE));

			return null;
		}

		$message->markAsImportant(true);

		$result = (new PushFormat($message))->validateDataForInform();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		$pushService = new \Bitrix\Im\V2\Message\Inform\PushService();
		$pushService->sendInformPushPrivateChat($message);

		return ['result' => true];
	}

	/**
	 * @restMethod im.v2.Chat.Message.deleteRichUrl
	 */
	public function deleteRichUrlAction(\Bitrix\Im\V2\Message $message, CurrentUser $user): ?array
	{
		if ((int)$user->getId() !== $message->getAuthorId())
		{
			$this->addError(new MessageError(MessageError::WRONG_SENDER));

			return null;
		}

		(new \Bitrix\Im\V2\Message\Attach\AttachService())->deleteRichUrl($message);

		return ['result' => true];
	}

	protected function prepareParamsForTail(Chat $chat, array $filter, array $order): array
	{
		$messageFilter = [];
		$messageOrder = [];

		if (isset($order['id']))
		{
			$messageOrder['ID'] = strtoupper($order['id']);
		}

		if (isset($filter['lastId']))
		{
			$messageFilter['LAST_ID'] = (int)$filter['lastId'];
		}

		$messageFilter['START_ID'] = $chat->getStartId();
		$messageFilter['CHAT_ID'] = $chat->getChatId();

		return [$messageFilter, $messageOrder];
	}

	protected function prepareParamsForSearch(Chat $chat, array $filter, array $order): array
	{
		[$messageFilter, $messageOrder] = $this->prepareParamsForTail($chat, $filter, $order);

		if (isset($filter['searchMessage']) && is_string($filter['searchMessage']))
		{
			$messageFilter['SEARCH_MESSAGE'] = trim($filter['searchMessage']);
		}

		return [$messageFilter, $messageOrder];
	}

	protected function getMessages(array $filter, array $order, int $limit): array
	{
		$messages = MessageCollection::find(
			$filter,
			$order,
			$this->getLimit($limit),
			null,
			\Bitrix\Im\V2\Message::REST_FIELDS
		);

		$rest = $this->toRestFormat($messages);
		$wasFilteredByTariffRestrictions = $rest['tariffRestrictions']['isHistoryLimitExceeded'] ?? false;
		//todo: refactor. Change to popup data.
		$rest['hasNextPage'] = !$wasFilteredByTariffRestrictions && $messages->count() >= $limit;

		return $this->enrichCopilotVotes($rest);
	}

	private function sendForwardMessages(Chat $chat, MessageCollection $messages, bool $sentFromUi): Result
	{
		$result = new Result();

		if ($messages->count() > MessageService::getMultipleActionMessageLimit())
		{
			return $result->addError(new MessageError(MessageError::TOO_MANY_MESSAGES));
		}

		$service = new ForwardService($chat, $sentFromUi);
		return $service->createMessages($messages);
	}
}
