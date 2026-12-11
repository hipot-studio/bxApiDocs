<?php


namespace Bitrix\Tasks\Internals\Counter\Push;


use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Tasks\Integration\Pull\PushService;
use Bitrix\Tasks\Internals\Counter;
use Bitrix\Tasks\Internals\Counter\Role;
use Bitrix\Tasks\Internals\Counter\CounterController;
use Bitrix\Tasks\Internals\Counter\CounterDictionary;
use Bitrix\Tasks\Internals\Counter\State\Factory;
use Bitrix\Tasks\Internals\Counter\Template\PanelCounters;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Integration\Socialnetwork\Service\FeatureService;
use Bitrix\Tasks\V2\Internal\Integration\Socialnetwork\Service\ProjectTotalService;
use Throwable;

class PushSender
{
	public const COMMAND_USER = 'user_counter';
	public const COMMAND_PROJECT = 'project_counter';

	private const PROJECT_PANEL_COUNTERS = [
		CounterDictionary::COUNTER_GROUP_EXPIRED,
		CounterDictionary::COUNTER_GROUP_COMMENTS,
	];

	private const AGGREGATE_PANEL_COUNTERS = [
		CounterDictionary::COUNTER_SONET_TOTAL_EXPIRED,
		CounterDictionary::COUNTER_SONET_TOTAL_COMMENTS,
		CounterDictionary::COUNTER_SONET_FOREIGN_EXPIRED,
		CounterDictionary::COUNTER_SONET_FOREIGN_COMMENTS,
		CounterDictionary::COUNTER_SCRUM_TOTAL_COMMENTS,
		CounterDictionary::COUNTER_SCRUM_FOREIGN_COMMENTS,
		CounterDictionary::COUNTER_PROJECTS_TOTAL_EXPIRED,
		CounterDictionary::COUNTER_PROJECTS_TOTAL_COMMENTS,
		CounterDictionary::COUNTER_PROJECTS_FOREIGN_EXPIRED,
		CounterDictionary::COUNTER_PROJECTS_FOREIGN_COMMENTS,
		CounterDictionary::COUNTER_GROUPS_TOTAL_EXPIRED,
		CounterDictionary::COUNTER_GROUPS_TOTAL_COMMENTS,
		CounterDictionary::COUNTER_GROUPS_FOREIGN_EXPIRED,
		CounterDictionary::COUNTER_GROUPS_FOREIGN_COMMENTS,
	];

	/**
	 * @param int[] $userIds
	 * @return int[] users who have got the user_counter snapshot
	 */
	public function sendUserCounters(array $userIds): array
	{
		$isPullAvailable = ModuleManager::isModuleInstalled('pull') && Loader::includeModule('pull');
		$sentUserIds = [];

		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId <= 0)
			{
				continue;
			}

			try
			{
				$this->sendUserCounter($userId, $isPullAvailable);
			}
			catch (Throwable $exception)
			{
				LogFacade::logThrowable($exception);

				continue;
			}

			if ($isPullAvailable)
			{
				$sentUserIds[] = $userId;
			}
		}

		return $sentUserIds;
	}

	private function sendUserCounter(int $userId, bool $isPullAvailable): void
	{
		// The first Counter instance of the hit updates the left menu counter by itself.
		if (Counter::isReady($userId))
		{
			(new CounterController($userId))->updateInOptionCounter();
		}
		else
		{
			Counter::getInstance($userId);
		}

		if ($isPullAvailable)
		{
			$this->createPush([$userId], self::COMMAND_USER, $this->buildUserCounters($userId));
		}
	}

	public function buildUserCounters(int $userId): array
	{
		$pushData = [];
		$pushData['userId'] = $userId;
		$pushData['isSonetEnabled'] = Counter::isSonetEnable();

		$counter = Counter::getInstance($userId);
		$counters = $counter->getRawCounters();
		$panelCounters = new PanelCounters();

		$pushData[CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_TOTAL);
		$pushData[CounterDictionary::COUNTER_PROJECTS_MAJOR] =
			$counter->get(CounterDictionary::COUNTER_GROUPS_TOTAL_COMMENTS)
			+ $counter->get(CounterDictionary::COUNTER_PROJECTS_TOTAL_COMMENTS)
			+ $counter->get(CounterDictionary::COUNTER_GROUPS_TOTAL_EXPIRED)
			+ $counter->get(CounterDictionary::COUNTER_PROJECTS_TOTAL_EXPIRED);
		$pushData['projects_total'] = (new ProjectTotalService(new FeatureService()))->getTotal($userId);

		$pushData[CounterDictionary::COUNTER_SCRUM_TOTAL_COMMENTS] = $counter->get(CounterDictionary::COUNTER_SCRUM_TOTAL_COMMENTS);
		// flow
		$pushData[CounterDictionary::COUNTER_FLOW_TOTAL] = $counter->get(CounterDictionary::COUNTER_FLOW_TOTAL);
		$pushData[0][Role::ALL][CounterDictionary::COUNTER_FLOW_TOTAL_COMMENTS] = $counter->get(CounterDictionary::COUNTER_FLOW_TOTAL_COMMENTS);
		$pushData[0][Role::ALL][CounterDictionary::COUNTER_FLOW_TOTAL_EXPIRED] = $counter->get(CounterDictionary::COUNTER_FLOW_TOTAL_EXPIRED);

		/**
		 * for menu's counters group 0 is a total counters (tasks with any groups or without groups)
		 */
		$groupIds = [0];
		foreach ($counters as $data)
		{
			$groupIds = array_merge($groupIds, array_keys($data));
		}
		$groupIds = array_unique($groupIds);

		foreach ($groupIds as $groupId)
		{
			$groupId = (int)($groupId ?? 0);

			$pushData[$groupId][Role::ALL][CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_MEMBER_TOTAL, $groupId);
			$pushData[$groupId][Role::ALL][CounterDictionary::COUNTER_EXPIRED] = $counter->get(CounterDictionary::COUNTER_EXPIRED, $groupId);
			$pushData[$groupId][Role::ALL][CounterDictionary::COUNTER_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ALL][CounterDictionary::COUNTER_MUTED_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_MUTED_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ALL][CounterDictionary::COUNTER_MENTIONED] = $counter->get(CounterDictionary::COUNTER_MENTIONED, $groupId);

			$pushData[$groupId][Role::RESPONSIBLE][CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_MY, $groupId);
			$pushData[$groupId][Role::RESPONSIBLE][CounterDictionary::COUNTER_EXPIRED] = $counter->get(CounterDictionary::COUNTER_MY_EXPIRED, $groupId);
			$pushData[$groupId][Role::RESPONSIBLE][CounterDictionary::COUNTER_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_MY_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::RESPONSIBLE][CounterDictionary::COUNTER_MUTED_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_MY_MUTED_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::RESPONSIBLE][CounterDictionary::COUNTER_MENTIONED] = $counter->get(CounterDictionary::COUNTER_MENTIONED, $groupId);

			$pushData[$groupId][Role::ORIGINATOR][CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_ORIGINATOR, $groupId);
			$pushData[$groupId][Role::ORIGINATOR][CounterDictionary::COUNTER_EXPIRED] = $counter->get(CounterDictionary::COUNTER_ORIGINATOR_EXPIRED, $groupId);
			$pushData[$groupId][Role::ORIGINATOR][CounterDictionary::COUNTER_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_ORIGINATOR_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ORIGINATOR][CounterDictionary::COUNTER_MUTED_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_ORIGINATOR_MUTED_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ORIGINATOR][CounterDictionary::COUNTER_MENTIONED] = $counter->get(CounterDictionary::COUNTER_MENTIONED, $groupId);

			$pushData[$groupId][Role::ACCOMPLICE][CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_ACCOMPLICES, $groupId);
			$pushData[$groupId][Role::ACCOMPLICE][CounterDictionary::COUNTER_EXPIRED] = $counter->get(CounterDictionary::COUNTER_ACCOMPLICES_EXPIRED, $groupId);
			$pushData[$groupId][Role::ACCOMPLICE][CounterDictionary::COUNTER_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_ACCOMPLICES_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ACCOMPLICE][CounterDictionary::COUNTER_MUTED_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_ACCOMPLICES_MUTED_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::ACCOMPLICE][CounterDictionary::COUNTER_MENTIONED] = $counter->get(CounterDictionary::COUNTER_MENTIONED, $groupId);

			$pushData[$groupId][Role::AUDITOR][CounterDictionary::COUNTER_TOTAL] = $counter->get(CounterDictionary::COUNTER_AUDITOR, $groupId);
			$pushData[$groupId][Role::AUDITOR][CounterDictionary::COUNTER_EXPIRED] = $counter->get(CounterDictionary::COUNTER_AUDITOR_EXPIRED, $groupId);
			$pushData[$groupId][Role::AUDITOR][CounterDictionary::COUNTER_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_AUDITOR_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::AUDITOR][CounterDictionary::COUNTER_MUTED_NEW_COMMENTS] = $counter->get(CounterDictionary::COUNTER_AUDITOR_MUTED_NEW_COMMENTS, $groupId);
			$pushData[$groupId][Role::AUDITOR][CounterDictionary::COUNTER_MENTIONED] = $counter->get(CounterDictionary::COUNTER_MENTIONED, $groupId);

			if ($groupId > 0)
			{
				foreach (self::PROJECT_PANEL_COUNTERS as $code)
				{
					$pushData[$groupId][Role::ALL][$code] = $panelCounters->getValue($counter, $code, Role::ALL, $groupId);
				}
			}
		}

		foreach (self::AGGREGATE_PANEL_COUNTERS as $code)
		{
			$pushData[0][Role::ALL][$code] = $panelCounters->getValue($counter, $code, Role::ALL, 0);
		}

		$pushData['countersComplete'] = !Factory::getState($userId)->isTruncated();

		return $pushData;
	}

	/**
	 * @param array $userIds
	 * @param string $command
	 * @param array $params
	 */
	public function createPush(array $userIds, string $command, array $params)
	{
		if (!ModuleManager::isModuleInstalled('pull') || !Loader::includeModule('pull'))
		{
			return;
		}

		PushService::addEvent($userIds, [
			'module_id' => PushService::MODULE_NAME,
			'command' => $command,
			'params' => $params
		]);
	}
}