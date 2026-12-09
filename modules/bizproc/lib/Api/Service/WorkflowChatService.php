<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Api\Service;

use Bitrix\Bizproc\Api\Response\WorkflowChatService\GetChatResponse;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Integration\Im;
use Bitrix\Bizproc\Workflow\Entity\WorkflowChatTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Chat\ChatFactory;
use Bitrix\Main\Application;
use Bitrix\Main\Diag\LoggerFactory;

/**
 * The chat of a process: where the discussion of a task of a process is held since it left the forum.
 *
 * A chat appears lazily - on the first reading of the discussion and not at the start of the process - so
 * that processes nobody ever writes about cost the portal nothing. The pair "process - chat" is kept by the
 * module itself, and im keeps the chat unique by the entity it belongs to, so two requests arriving together
 * end up with one chat either way.
 *
 * A portal that does not run the discussion on a chat - the module im is missing, or the feature is not
 * switched on - gets an answer carrying an error and nothing else: nothing is created, nothing is written
 * down and nothing is thrown, because the caller is the card of a task, which keeps working on the old
 * storage.
 *
 * A process discussed in the forum before gets its chat with the invitation to the accumulated comments in it
 * ({@see Im\WorkflowChatInvitation}), sent by the call that created the chat and only by it.
 */
class WorkflowChatService
{
	private const LOGGER_ID = 'bizproc.workflow.chat';
	private const LOCK_PREFIX = 'bizproc_workflow_chat_';
	private const LOCK_TIMEOUT = 3;

	public function __construct(
		private readonly Im\WorkflowChatInvitation $invitation = new Im\WorkflowChatInvitation(),
	)
	{
	}

	/**
	 * The chat of the process, if it already has one. Nothing is created here: the card and the grid read
	 * the discussion this way, and a process nobody has written about answers with null.
	 */
	public function getChatId(string $workflowId): ?int
	{
		if ($workflowId === '' || !Im\WorkflowChatFeature::isAvailable())
		{
			return null;
		}

		return WorkflowChatTable::getChatIdByWorkflowId($workflowId);
	}

	public function getOrCreateChat(string $workflowId): GetChatResponse
	{
		if (!Im\WorkflowChatFeature::isAvailable())
		{
			return GetChatResponse::createError(new Error('Workflow chat is not available'));
		}

		if ($workflowId === '')
		{
			return GetChatResponse::createError(new Error('Empty workflow id'));
		}

		$chatId = WorkflowChatTable::getChatIdByWorkflowId($workflowId);
		if ($chatId > 0)
		{
			return (new GetChatResponse())->setChatId($chatId);
		}

		return $this->createChat($workflowId);
	}

	private function createChat(string $workflowId): GetChatResponse
	{
		$state = \CBPStateService::getWorkflowStateInfo($workflowId);
		if (!$state)
		{
			return GetChatResponse::createError(new Error('Workflow not found'));
		}

		$starterId = (int)$state['STARTED_BY'];
		$authorId = $this->getAuthorId($workflowId) ?: $starterId;
		if ($authorId <= 0)
		{
			return GetChatResponse::createError(new Error('Workflow chat has no author'));
		}

		$fields = [
			'TYPE' => ImChat::IM_TYPE_EXTERNAL,
			'ENTITY_TYPE' => Im\Chat::ENTITY_TYPE,
			'ENTITY_ID' => $workflowId,
			'TITLE' => $this->getTitle($state),
			'SKIP_ADD_MESSAGE' => 'Y',
			'AUTHOR_ID' => $authorId,
			'USERS' => $this->getMemberIds($workflowId, $starterId),
		];

		$addResult = ChatFactory::getInstance()
			->withContextUser($authorId)
			->addUniqueChat($fields)
		;

		if (!$addResult->isSuccess())
		{
			return GetChatResponse::createError(new Error('Workflow chat was not created'))
				->addErrors($addResult->getErrors())
			;
		}

		$chatId = (int)$addResult->getChatId();
		if ($chatId <= 0)
		{
			return GetChatResponse::createError(new Error('Workflow chat was not created'));
		}

		$alreadyExists = !empty($addResult->getResult()['ALREADY_EXISTS']);
		if ($alreadyExists && !$this->isChatOfModule($addResult->getResult()['CHAT'] ?? null))
		{
			$this->logForeignChat($workflowId, $chatId);

			return $this->createChatPastForeign($workflowId, $authorId, $fields);
		}

		WorkflowChatTable::bind($workflowId, $chatId);

		// im creates the chat under its lock, so of the requests that arrive together only one gets a new chat
		// and the rest get the one it created: the invitation goes out once without anything written down.
		if (!$alreadyExists)
		{
			$this->invitation->sendIfHistory($workflowId, $chatId);
		}

		return (new GetChatResponse())->setChatId($chatId);
	}

	/**
	 * The entity of the process is taken by a chat made past the module, and im will hand that one back
	 * from addUniqueChat() for good. The module then makes its own external chat by the plain addition,
	 * with no search by the entity, and binds it; the foreign chat is left as it is.
	 *
	 * The uniqueness im keeps for the entity does not cover this addition, so the module keeps it itself:
	 * requests that arrive together make the chat one at a time under a lock of the process, and the one
	 * that comes second finds the pair the first wrote down and makes nothing. The lock is taken after the
	 * lock of im is released, never inside it: MySQL 5.6 drops a named lock the moment another is taken.
	 */
	private function createChatPastForeign(string $workflowId, int $authorId, array $fields): GetChatResponse
	{
		$connection = Application::getConnection();
		$lockName = self::LOCK_PREFIX . $workflowId;
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return GetChatResponse::createError(new Error('Workflow chat was not created'));
		}

		try
		{
			$chatId = WorkflowChatTable::reloadChatIdByWorkflowId($workflowId);
			if ($chatId > 0)
			{
				return (new GetChatResponse())->setChatId($chatId);
			}

			$addResult = ChatFactory::getInstance()
				->withContextUser($authorId)
				->addChat($fields)
			;

			$chatId = (int)$addResult->getChatId();
			if (!$addResult->isSuccess() || $chatId <= 0)
			{
				return GetChatResponse::createError(new Error('Workflow chat was not created'))
					->addErrors($addResult->getErrors())
				;
			}

			WorkflowChatTable::bind($workflowId, $chatId);
		}
		catch (\Throwable $exception)
		{
			// The way addUniqueChat() of im answers a failure of its own: written down and turned into an error.
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return GetChatResponse::createError(new Error('Workflow chat was not created'));
		}
		finally
		{
			$connection->unlock($lockName);
		}

		$this->invitation->sendIfHistory($workflowId, $chatId);

		return (new GetChatResponse())->setChatId($chatId);
	}

	/**
	 * A chat im finds by the entity of the process is the chat of the process only if it is the external chat
	 * the module makes. Any other one was made past the module - the old REST im.chat.add lets a user create
	 * a group chat with an entity of their choice - and binding it would hand the discussion of the process,
	 * and the participants the module puts into it, to a chat its author runs. The type is compared and not
	 * the class: chats of other types im derives from the external one would pass a check of the class.
	 */
	private function isChatOfModule(mixed $chat): bool
	{
		return $chat instanceof ImChat && $chat->getType() === ImChat::IM_TYPE_EXTERNAL;
	}

	private function logForeignChat(string $workflowId, int $chatId): void
	{
		(new LoggerFactory())->createById(self::LOGGER_ID)?->warning(
			'The chat {chatId} of the entity of the process {workflowId} is not an external chat'
				. ' and was not bound to the process; the process gets an external chat of its own',
			['chatId' => $chatId, 'workflowId' => $workflowId],
		);
	}

	/**
	 * The one the chat belongs to: the author of the process. A running process may have written no row of
	 * authorship yet, and then the chat belongs to the one who started the process.
	 */
	private function getAuthorId(string $workflowId): int
	{
		$row = WorkflowUserTable::query()
			->setSelect(['USER_ID'])
			->where('WORKFLOW_ID', $workflowId)
			->where('IS_AUTHOR', 1)
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['USER_ID'] : 0;
	}

	/**
	 * Members of the chat the process starts its discussion with: its participants and its starter, who
	 * reaches the discussion before a row of their own appears.
	 *
	 * The list is safe by construction and not by a filter: a participant of the process and its starter
	 * are the first two branches of the rule of the discussion
	 * ({@see WorkflowAccessService::canViewComments()}), so everyone here passes it. Nothing filters this
	 * list at all - a chat is created through ChatFactory::addUniqueChat() or addChat(), and the members go
	 * straight to addUsersToRelation() of GroupChat, past the addUsers() of an external chat that raises
	 * onBeforeUsersAdd. The handler of the module ({@see Im\Chat::onBeforeUsersAdd()}) therefore never sees
	 * them, and a member added here by any other rule would get in unchecked.
	 *
	 * @return list<int>
	 */
	private function getMemberIds(string $workflowId, int $starterId): array
	{
		$memberIds = WorkflowUserTable::getUserIdsByWorkflowId($workflowId);
		if ($starterId > 0)
		{
			$memberIds[] = $starterId;
		}

		return array_values(array_unique($memberIds));
	}

	/**
	 * The template and the document of the process: what a member of the chat knows the process by in the
	 * list of processes, and unlike the title of the current state it does not change while the process is
	 * running.
	 */
	private function getTitle(array $state): string
	{
		return Im\WorkflowChatTitle::fromState($state);
	}
}
