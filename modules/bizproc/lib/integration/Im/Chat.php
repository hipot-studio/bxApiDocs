<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowChatTable;
use Bitrix\Im\V2\Chat as ImChat;
use Bitrix\Im\V2\Chat\ExternalChat\Config;
use Bitrix\Im\V2\Chat\ExternalChat\Event\BeforeUsersAddEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\FilterUsersByAccessEvent;
use Bitrix\Im\V2\Chat\ExternalChat\Event\RegisterTypeEvent;
use Bitrix\Im\V2\Permission\Action;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;

/**
 * The external chat im keeps for an instance of a workflow: the discussion of a task of a process lives
 * there instead of the forum topic it used to live in. The chat follows the process, it is not a chat its
 * members run, so everything that would let them lead a life of its own - renaming, leaving, kicking,
 * changing the avatar - is denied to everyone, and the module puts participants in without an invitation.
 *
 * Who may stay in it is decided per user im names, never by the current one: im filters a list of
 * identifiers, and the user it asks about is rarely the one making the request.
 *
 * That rule answers every way into the chat, an invitation by hand included. im asks it of its own accord
 * only where a chat is read - opening one and listing its members - while a user handed to addUsers is put
 * in as given, and the handler below is the only thing between the two. A user the rule refuses must not get
 * in even so: the chat would not open for them, while the entry of it, with the name of the process and the
 * last message written in it, would sit in their list of chats, and nothing would take them out again -
 * leaving and kicking are denied to everyone, and the synchronization of the members removes only those the
 * process wrote a row for.
 */
class Chat
{
	public const ENTITY_TYPE = 'BIZPROC_WORKFLOW';

	private const LOGGER_ID = 'bizproc.workflow.chat';

	public static function onRegisterType(RegisterTypeEvent $event): EventResult
	{
		$parameters = [
			'type' => self::ENTITY_TYPE,
			'config' => new Config(
				hasOwnRecentSection: true,
				permissions: [
					Action::Extend->value => ImChat::ROLE_MEMBER,
					Action::ChangeAvatar->value => ImChat::ROLE_NONE,
					Action::ChangeDescription->value => ImChat::ROLE_NONE,
					Action::ChangeColor->value => ImChat::ROLE_NONE,
					Action::Rename->value => ImChat::ROLE_NONE,
					Action::Leave->value => ImChat::ROLE_NONE,
					Action::LeaveOwner->value => ImChat::ROLE_NONE,
					Action::Kick->value => ImChat::ROLE_NONE,
					Action::ChangeManagers->value => ImChat::ROLE_NONE,
					Action::Mute->value => ImChat::ROLE_MEMBER,
				],
				isAutoJoinEnabled: true,
				requiresParentMembership: false,
			),
		];

		return new EventResult(EventResult::SUCCESS, $parameters);
	}

	public static function onFilterUsersByAccess(FilterUsersByAccessEvent $event): EventResult
	{
		$workflowId = (string)$event->getChat()->getEntityId();

		return new EventResult(
			EventResult::SUCCESS,
			['userIds' => self::filterUsersWithAccess($workflowId, $event->getUserIds())],
		);
	}

	public static function onBeforeUsersAdd(BeforeUsersAddEvent $event): EventResult
	{
		$config = $event->getAddUsersConfig();
		$userIds = array_map('intval', $event->getUserIds());
		$workflowId = (string)$event->getChat()->getEntityId();
		$initiatorId = $event->getInitiatorId();
		$isInvitation = ChatAdditionClassifier::isInvitation(
			$initiatorId,
			$userIds,
			$event->getAddUsersConfig(),
			ChatMembershipWriteScope::isOpen((int)$event->getChat()->getChatId()),
		);

		// The one who invited is told about the refusal only while he may see the process himself: the names
		// of the colleagues and the title of the process are not shown to somebody kept out of it. He is asked
		// together with the invited, and only for the question - he is not added because of it.
		$asksInitiator = $isInvitation && !in_array($initiatorId, $userIds, true);
		$checked = self::filterUsersWithAccess($workflowId, $asksInitiator ? [...$userIds, $initiatorId] : $userIds);
		$initiatorHasAccess = $isInvitation && in_array($initiatorId, $checked, true);
		$withAccess = $asksInitiator ? array_values(array_diff($checked, [$initiatorId])) : $checked;

		$config = $config
			->setWithMessage(false)
			->setHideHistory(false)
		;

		// Joining by oneself is answered by hiding and not by refusing, the way tasks answers it: the row of
		// a user the rule refuses stays, and the chat simply does not show itself to them.
		if ($config->byAutoJoin)
		{
			return new EventResult(
				EventResult::SUCCESS,
				['config' => $config->addHiddenUserIds(array_values(array_diff($userIds, $withAccess)))],
			);
		}

		// Everything else is somebody putting a user in: the module itself, while it keeps the members of
		// the chat in step with the process, and a member of the chat inviting a colleague. Only those the
		// rule of the discussion allows are put in, and a user it refuses is left out of the list entirely.
		// The one who invited is told whom the chat did not take; the answer does not depend on the telling.
		if ($initiatorHasAccess)
		{
			self::notifyAboutRefusal($initiatorId, $workflowId, array_diff($userIds, $withAccess, [$initiatorId]));
		}

		return new EventResult(EventResult::SUCCESS, ['userIds' => $withAccess, 'config' => $config]);
	}

	/**
	 * The process is gone, and its chat goes with it, the way the chat of a task goes with the task: the
	 * pair that bound the two first, then the chat itself, deleted by im. The topic of the forum the process
	 * was discussed in before the move is not touched.
	 *
	 * Every way a process is deleted - stopped and killed, swept away as stale, deleted with its document -
	 * comes here through WorkflowStateTable::onAfterDelete. A failure of im is written down and goes no
	 * further: the deletion of the process does not wait on its chat.
	 */
	public static function onWorkflowDeleted(string $workflowId): void
	{
		if ($workflowId === '')
		{
			return;
		}

		// The flag decides whether new chats appear; one that a portal already carries is deleted in any
		// case. Processes are deleted in batches - by the document and by the sweep of the stale ones - so a
		// process that was never discussed costs the read of the pair and nothing else.
		$chatId = WorkflowChatTable::getChatIdByWorkflowId($workflowId);
		if (!$chatId)
		{
			return;
		}

		WorkflowChatTable::deleteByWorkflow($workflowId);

		if (!Loader::includeModule('im'))
		{
			return;
		}

		try
		{
			$chat = ImChat::getInstance($chatId);
			// getRelations() would not do: for an external chat im hands out the members that pass the filter
			// of access of the type, and the process this one is decided by is gone by now.
			$memberIds = $chat->getRawRelations()->getUserIds();

			$result = $chat->deleteChat();
			if (!$result->isSuccess())
			{
				self::logDeletionFailure($workflowId, $chatId, implode('; ', $result->getErrorMessages()));

				return;
			}
		}
		catch (\Throwable $exception)
		{
			self::logDeletionFailure($workflowId, $chatId, $exception->getMessage());

			return;
		}

		if (!$memberIds)
		{
			return;
		}

		// im takes the unread of the chat away in a background job of its own priority, ahead of this one in
		// the same round; the badges are then counted in the round after it, by the work of the module.
		Application::getInstance()->addBackgroundJob(
			static fn() => CommentCounterJob::recountUsers($memberIds),
			[],
			Application::JOB_PRIORITY_LOW,
		);
	}

	/**
	 * @param int[] $refusedUserIds
	 */
	private static function notifyAboutRefusal(int $initiatorId, string $workflowId, array $refusedUserIds): void
	{
		$refusedUserIds = array_values(array_unique(array_filter(
			array_map('intval', $refusedUserIds),
			static fn(int $userId): bool => $userId > 0,
		)));
		if ($refusedUserIds === [])
		{
			return;
		}

		try
		{
			self::inviteRefusalNotification()->send($initiatorId, $workflowId, $refusedUserIds);
		}
		catch (\Throwable $exception)
		{
			(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
				'The one who invited into the chat of the process {workflowId} was not told about a refusal: {error}',
				['workflowId' => $workflowId, 'error' => $exception->getMessage()],
			);
		}
	}

	private static function inviteRefusalNotification(): ChatInviteRefusalNotification
	{
		$locator = ServiceLocator::getInstance();
		if ($locator->has(ChatInviteRefusalNotification::class))
		{
			$notification = $locator->get(ChatInviteRefusalNotification::class);
			if ($notification instanceof ChatInviteRefusalNotification)
			{
				return $notification;
			}
		}

		return new ChatInviteRefusalNotification();
	}

	private static function logDeletionFailure(string $workflowId, int $chatId, string $error): void
	{
		(new LoggerFactory())->createById(self::LOGGER_ID)?->error(
			'The chat {chatId} of the deleted process {workflowId} was not deleted: {error}',
			['chatId' => $chatId, 'workflowId' => $workflowId, 'error' => $error],
		);
	}

	/**
	 * Whether the user may take part in the discussion of the process. The rule itself lives in
	 * WorkflowAccessService::canViewComments, where every other point of the module asks it too: the chat and
	 * the comments the process accumulated in the forum are one discussion, and a user allowed in one of them
	 * and refused in the other would simply be two answers to one question.
	 */
	public static function hasAccess(string $workflowId, int $userId): bool
	{
		return self::filterUsersWithAccess($workflowId, [$userId]) !== [];
	}

	/**
	 * The same question about a whole list, and the way to ask it of more than one user: one service
	 * answers the list, so the rows of participation are read once and the process itself - who started it
	 * and what it runs over - is read once for all of them instead of once for each.
	 *
	 * @param int[] $userIds
	 * @return int[]
	 */
	public static function filterUsersWithAccess(string $workflowId, array $userIds): array
	{
		return (new WorkflowAccessService())->filterUsersWhoCanViewComments($workflowId, $userIds);
	}

	/**
	 * The one who started the process: the module puts them into the chat when it is created and keeps them
	 * there while the members are synchronized, because a running process writes its starter no row of its
	 * own - the mark of authorship is put down when the process ends, and a starter who got no task of their
	 * own never reaches the table of participants at all.
	 */
	public static function getStarterId(string $workflowId): int
	{
		return (new WorkflowAccessService())->getStarterId($workflowId);
	}
}
