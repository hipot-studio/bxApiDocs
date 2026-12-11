<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Internals\Counter\Push;

use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Socialnetwork\UserToGroupTable;
use Bitrix\Tasks\Internals\Counter\Event\EventDictionary;
use Bitrix\Tasks\Internals\Project;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;

class GroupSender
{

	private const PROJECT_MEMBER_ROLES = [
		UserToGroupTable::ROLE_OWNER,
		UserToGroupTable::ROLE_MODERATOR,
		UserToGroupTable::ROLE_USER,
	];

	/** @var array<string, int[]> */
	private array $subscribers = [];
	/** @var array<int, int[]> */
	private array $members = [];
	private array $preparedPushList = [];

	/**
	 * @param int[] $userCounterRecipients users who get a user_counter snapshot of this batch
	 * @return int[] owners and moderators of the affected projects, due to get a user_counter snapshot
	 */
	public function send(array $pushList, array $userCounterRecipients = []): array
	{
		$owners = $this->prepare($pushList);
		$this->flush(array_merge($userCounterRecipients, $owners));

		return $owners;
	}

	/**
	 * Collects the project_counter events of the batch; flush() sends them.
	 *
	 * @return int[] owners and moderators of the affected projects, due to get a user_counter snapshot
	 */
	public function prepare(array $pushList): array
	{
		$pushList = $this->fillPushGroup($pushList);
		$owners = $this->getOwnersToNotify($pushList);
		$this->preparedPushList = $this->rearrangePushList($pushList);

		return $owners;
	}

	/**
	 * @param int[] $userCounterRecipients users who have already got a user_counter snapshot of this batch
	 */
	public function flush(array $userCounterRecipients): void
	{
		$pushList = $this->preparedPushList;
		$this->preparedPushList = [];

		if (empty($pushList) || !ModuleManager::isModuleInstalled('pull') || !Loader::includeModule('pull'))
		{
			return;
		}

		$userCounterRecipients = array_values(array_unique(array_map('intval', $userCounterRecipients)));
		foreach ($pushList as $push)
		{
			$groupId = (int)$push['GROUP_ID'];
			$userIds =
				array_key_exists('USER_IDS', $push)
					? array_map('intval', $push['USER_IDS'])
					: $this->getUsersToPush($groupId)
			;

			$this->sendProjectCounter($userIds, $userCounterRecipients, $groupId, $push['EVENT']);
		}
	}

	/**
	 * Recipients of the user_counter snapshot are told so: their panel already has the fresh values.
	 */
	private function sendProjectCounter(array $userIds, array $userCounterRecipients, int $groupId, string $event): void
	{
		$params = [
			'GROUP_ID' => $groupId,
			'EVENT' => $event,
		];

		$markedUserIds = array_values(array_intersect($userIds, $userCounterRecipients));
		$otherUserIds = array_values(array_diff($userIds, $userCounterRecipients));

		$sender = new PushSender();
		if (!empty($markedUserIds))
		{
			$sender->createPush($markedUserIds, PushSender::COMMAND_PROJECT, $params + ['USER_COUNTER_SENT' => true]);
		}
		if (!empty($otherUserIds))
		{
			$sender->createPush($otherUserIds, PushSender::COMMAND_PROJECT, $params);
		}
	}

	/**
	 * @param array $pushList
	 * @return int[]
	 */
	private function getOwnersToNotify(array $pushList): array
	{
		if (!Loader::includeModule('socialnetwork'))
		{
			return [];
		}

		$groupIds = [];

		$owners = [];

		foreach ($pushList as $push)
		{
			if (!in_array($push['EVENT'], [
				EventDictionary::EVENT_PROJECT_DELETE,
				EventDictionary::EVENT_PROJECT_PERM_UPDATE,
				EventDictionary::EVENT_AFTER_TASK_ADD,
				EventDictionary::EVENT_AFTER_TASK_RESTORE,
				EventDictionary::EVENT_AFTER_TASK_UPDATE,
				EventDictionary::EVENT_TASK_EXPIRED,
				EventDictionary::EVENT_AFTER_TASK_MUTE
			]))
			{
				continue;
			}

			if (
				$push['EVENT'] === EventDictionary::EVENT_AFTER_PROJECT_READ_ALL
				|| $push['EVENT'] === EventDictionary::EVENT_AFTER_SCRUM_READ_ALL
			)
			{
				$owners[] = $push['USER_ID'];
			}

			if (!$push['GROUP_ID'])
			{
				continue;
			}

			$groupIds[] = $push['GROUP_ID'];
		}

		$groupIds = array_unique($groupIds);
		if (empty($groupIds))
		{
			return [];
		}

		return array_values(array_unique(array_merge($owners, $this->getProjectsOwners($groupIds))));
	}

	/**
	 * @param int $groupId
	 * @return array
	 */
	private function getProjectsOwners(array $groupId): array
	{
		$owners = [];

		$res = UserToGroupTable::query()
			->setSelect([
				'USER_ID'
			])
			->setFilter([
				'@GROUP_ID' => $groupId,
				'@ROLE' => [UserToGroupTable::ROLE_OWNER, UserToGroupTable::ROLE_MODERATOR]
			])
			->fetchCollection();

		foreach ($res as $row)
		{
			$owners[] = (int)$row['USER_ID'];
		}

		return array_unique($owners);
	}

	/**
	 * Subscribers of the project tag, and those subscribers of the projects grid who are members of the project.
	 *
	 * @return int[]
	 */
	private function getUsersToPush(int $groupId): array
	{
		if ($groupId <= 0)
		{
			return [];
		}

		$gridSubscribers = $this->getPushSubscribers();
		if (!empty($gridSubscribers))
		{
			$gridSubscribers = array_intersect($gridSubscribers, $this->getProjectMembers($groupId));
		}

		return array_values(array_unique(array_merge($this->getPushSubscribers($groupId), $gridSubscribers)));
	}

	/**
	 * @return int[]
	 */
	private function getPushSubscribers(int $groupId = 0): array
	{
		$key = Project\Pull\PullDictionary::PULL_PROJECTS_TAG;
		if ($groupId)
		{
			$key .= '_' . $groupId;
		}

		$this->subscribers[$key] ??= array_map('intval', \CPullWatch::GetUserList($key));

		return $this->subscribers[$key];
	}

	/**
	 * @return int[]
	 */
	private function getProjectMembers(int $groupId): array
	{
		if (array_key_exists($groupId, $this->members))
		{
			return $this->members[$groupId];
		}

		$rows = UserToGroupTable::query()
			->setSelect(['USER_ID'])
			->where('GROUP_ID', $groupId)
			->whereIn('ROLE', self::PROJECT_MEMBER_ROLES)
			->fetchAll()
		;

		$this->members[$groupId] = array_map('intval', array_column($rows, 'USER_ID'));

		return $this->members[$groupId];
	}

	/**
	 * @param array $pushList
	 * @return array
	 */
	private function fillPushGroup(array $pushList): array
	{
		$res = [];
		foreach ($pushList as $push)
		{
			if (
				array_key_exists('GROUP_ID', $push)
				&& $push['GROUP_ID'] > 0
			)
			{
				$res[] = $push;
				continue;
			}

			if (array_key_exists('TASK_ID', $push))
			{
				$task = TaskRegistry::getInstance()->get((int)$push['TASK_ID']);
				if (!$task)
				{
					continue;
				}
				$push['GROUP_ID'] = $task['GROUP_ID'];
			}

			if (!isset($push['GROUP_ID']))
			{
				continue;
			}

			$res[] = $push;
		}
		return $res;
	}

	/**
	 * @param array $pushList
	 * @return array
	 */
	private function rearrangePushList(array $pushList): array
	{
		$groupedByGroup = $this->getGroupedByGroup($pushList);
		$groupedByGroup = $this->clearRedundantGroupEvents($groupedByGroup);

		$result = [];
		foreach ($groupedByGroup as $groupId => $events)
		{
			foreach ($events as $event)
			{
				$event['GROUP_ID'] = $groupId;
				$result[] = $event;
			}
		}

		return $result;
	}

	private function getGroupedByGroup(array $events): array
	{
		$groupedByGroup = [];

		foreach ($events as $event)
		{
			$groupId = $event['GROUP_ID'];

			if (!array_key_exists($groupId, $groupedByGroup))
			{
				$groupedByGroup[$groupId] = [];
			}

			if (isset($event['USER_IDS']))
			{
				$groupedByGroup[$groupId][] = $event;
				continue;
			}

			$key = $event['EVENT'] . $groupId;
			if (!array_key_exists($key, $groupedByGroup[$groupId]))
			{
				$groupedByGroup[$groupId][$key] = $event;
			}
		}

		return $groupedByGroup;
	}

	private function clearRedundantGroupEvents(array $groupedByGroup): array
	{
		$projectMovingEvents = [
			EventDictionary::EVENT_AFTER_TASK_ADD,
			EventDictionary::EVENT_AFTER_COMMENT_ADD,
		];
		foreach ($groupedByGroup as $groupId => $events)
		{
			if (count($events) <= 1)
			{
				continue;
			}

			$eventsWithoutUsers = $this->getEventsWithoutUsers($events);
			if (count($eventsWithoutUsers) <= 0)
			{
				$groupedByUser = $this->getGroupedByUser($events);
				$groupedByGroup[$groupId] = $this->clearRedundantUserEvents($groupedByUser);
			}
			else
			{
				foreach ($eventsWithoutUsers as $event)
				{
					if (in_array($event['EVENT'], $projectMovingEvents, true))
					{
						$groupedByGroup[$groupId] = [$event];
						continue 2;
					}
				}
				$groupedByGroup[$groupId] = [current($eventsWithoutUsers)];
			}
		}

		return $groupedByGroup;
	}

	private function getEventsWithoutUsers(array $events): array
	{
		return array_filter(
			$events,
			static function ($event) {
				return !array_key_exists('USER_IDS', $event);
			}
		);
	}

	private function getGroupedByUser(array $events): array
	{
		$groupedByUser = [];

		foreach ($events as $event)
		{
			$eventType = $event['EVENT'];
			$userIds = $event['USER_IDS'];

			foreach ($userIds as $userId)
			{
				if (!array_key_exists($userId, $groupedByUser))
				{
					$groupedByUser[$userId] = [];
				}
				$groupedByUser[$userId][$eventType] = $eventType;
			}
		}

		return $groupedByUser;
	}

	private function clearRedundantUserEvents(array $groupedByUser): array
	{
		$result = [];

		foreach ($groupedByUser as $userId => $userEvents)
		{
			$groupedByUser[$userId] = current($userEvents);
		}

		$uniqueEvents = array_unique($groupedByUser);
		foreach ($uniqueEvents as $event)
		{
			$result[] = [
				'EVENT' => $event,
				'USER_IDS' => array_keys($groupedByUser, $event),
			];
		}

		return $result;
	}
}