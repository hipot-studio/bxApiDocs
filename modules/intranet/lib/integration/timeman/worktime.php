<?php
namespace Bitrix\Intranet\Integration\Timeman;

use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\Application;
use \Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Loader;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Main\ORM\Query\Query;

class Worktime
{
	const STATUS_OPENED = "O";
	const STATUS_CLOSED = "C";

	private const CACHE_TTL = 86400;
	private const CACHE_ID = 'intranet_ustat_online_timeman';
	private const CACHE_TABLE_ID = 'intranet_ustat_online';
	private const RESTORE_LOOKBACK = 172800;

	private static function addTMDayInfo(int $userId, string $workDayStatus): void
	{
		$newValue = self::getCurrentTMDayInfo() ?? [
			"date" => (new Date())->getTimestamp(),
			"tm_days" => [],
		];
		$newValue["tm_days"][$userId] = $workDayStatus;

		self::saveTMDayInfo($newValue);

		$currentTMDayData = self::getTMDayData();
		self::sendPush($currentTMDayData);
	}

	private static function getCurrentTMDayInfo(): ?array
	{
		$data = self::readTMDayInfo();
		if ($data === null)
		{
			self::getTMDayDataFromDB();
			$data = self::readTMDayInfo();
		}

		return $data;
	}

	private static function readTMDayInfo(): ?array
	{
		$cache = Application::getInstance()->getManagedCache();
		$cache->read(self::CACHE_TTL, self::CACHE_ID, self::CACHE_TABLE_ID);
		$data = $cache->get(self::CACHE_ID);

		$date = is_array($data) && isset($data["date"]) && is_numeric($data["date"]) ? (int)$data["date"] : 0;
		if (!$date || (new Date())->getTimestamp() > $date)
		{
			return null;
		}

		return $data;
	}

	private static function saveTMDayInfo(array $value): void
	{
		$cache = Application::getInstance()->getManagedCache();
		$cache->read(self::CACHE_TTL, self::CACHE_ID, self::CACHE_TABLE_ID);
		$cache->set(self::CACHE_ID, $value);
	}

	public static function getTMDayDataFromDB()
	{
		if (
			!Loader::includeModule("timeman")
			|| !ToolsManager::getInstance()->checkAvailabilityByToolId('worktime')
		)
		{
			return;
		}

		$openedDayCount = 0;
		$closedDayCount = 0;
		$currentDate = new Date;
		$currentDate = $currentDate->getTimestamp();
		$newValue = [
			"date" => $currentDate,
			"tm_days" => []
		];

		$worktimeRepository = DependencyManager::getInstance()->getWorktimeRepository();

		$filter = Query::filter()
			->where('DATE_START', '>=', DateTime::createFromTimestamp($currentDate - self::RESTORE_LOOKBACK))
			->where(
				Query::filter()
					->logic('or')
					->where('RECORDED_START_TIMESTAMP', '>=', $currentDate)
					->where('RECORDED_STOP_TIMESTAMP', '>=', $currentDate)
			)
		;

		$records = $worktimeRepository->findAll(['*'], $filter);

		foreach ($records as $record)
		{
			$recordManager = DependencyManager::getInstance()->buildWorktimeRecordManager($record, $record->obtainSchedule(), $record->obtainShift());
			if (($record->isOpened() || $record->isPaused()) && !$recordManager->isRecordExpired())
			{
				$openedDayCount++;
				$newValue["tm_days"][$record->getUserId()] = "O";
			}
			elseif ($record->isClosed())
			{
				$closedDayCount++;
				if (!array_key_exists($record->getUserId(), $newValue["tm_days"]))
				{
					$newValue["tm_days"][$record->getUserId()] = "C";
				}
			}
		}

		self::saveTMDayInfo($newValue);

		$res = [
			"OPENED" => $openedDayCount,
			"CLOSED" => $closedDayCount
		];

		return $res;
	}

	public static function getTMDayData(): array
	{
		$res = [
			"OPENED" => 0,
			"CLOSED" => 0
		];

		$data = self::getCurrentTMDayInfo();
		foreach ($data["tm_days"] ?? [] as $userId => $status)
		{
			if ($status === self::STATUS_OPENED)
			{
				$res["OPENED"]++;
			}
			elseif ($status === self::STATUS_CLOSED)
			{
				$res["CLOSED"]++;
			}
		}

		return $res;
	}

	public static function getTMUserData($status = ""): array
	{
		$users = [];

		$status = in_array($status, [self::STATUS_OPENED, self::STATUS_CLOSED]) ? $status : self::STATUS_OPENED;

		$data = self::getCurrentTMDayInfo();
		foreach ($data["tm_days"] ?? [] as $userId => $userStatus)
		{
			if ($userStatus === $status)
			{
				$users[] = $userId;
			}
		}

		return $users;
	}

	public static function OnAfterTMDayStart(array $params)
	{
		self::deleteCompositeCacheByParams($params);
		self::addTMDayInfo((int)$params["USER_ID"], self::STATUS_OPENED);
	}

	public static function OnAfterTMDayEnd(array $params)
	{
		if ($params["ACTIVE"] === "N")
		{
			return;
		}

		self::deleteCompositeCacheByParams($params);
		self::addTMDayInfo((int)$params["USER_ID"], self::STATUS_CLOSED);
	}

	public static function OnAfterTMDayContinue(array $params)
	{
		self::OnAfterTMDayStart($params);
	}

	public static function sendPush($params)
	{
		if (!Loader::includeModule('pull'))
		{
			return false;
		}

		/*$res = \Bitrix\Pull\Event::add(\Bitrix\Pull\Event::SHARED_CHANNEL, [
			'module_id' => 'intranet',
			'command' => 'timemanDayInfo',
			'params' => $params
		]);*/

		$res = \CPullStack::AddShared(Array(
			'module_id' => 'intranet',
			'command' => 'timemanDayInfo',
			'params' => $params
		));
		self::deleteCompositeCacheByParams($params);
	}

	public static function OnAfterTMDayPause($params): void
	{
		self::deleteCompositeCacheByParams($params);
	}

	public static function OnGetDependentModule(/*\Bitrix\Main\Event $event*/)
	{
		return [
			'MODULE_ID' => "intranet",
			'USE' => ["PUBLIC_SECTION"]
		];
	}

	public static function registerEventHandler()
	{
		$eventManager = \Bitrix\Main\EventManager::getInstance();
		$eventManager->registerEventHandler('timeman', 'OnAfterTMDayStart', 'intranet', self::class, 'OnAfterTMDayStart');
		$eventManager->registerEventHandler('timeman', 'OnAfterTMDayEnd', 'intranet', self::class, 'OnAfterTMDayEnd');
		$eventManager->registerEventHandler('timeman', 'OnAfterTMDayPause', 'intranet', self::class, 'OnAfterTMDayPause');
		$eventManager->registerEventHandler('timeman', 'OnAfterTMDayContinue', 'intranet', self::class, 'OnAfterTMDayContinue');
		$eventManager->registerEventHandler("pull", "OnGetDependentModule", "intranet", self::class, "OnGetDependentModule" );
	}

	private static function deleteCompositeCacheByParams($params): void
	{
		$userId = (int)($params['USER_ID'] ?? 0);

		if ($userId > 0)
		{
			\Bitrix\Intranet\Composite\CacheProvider::deleteUserCache($userId);
		}
	}
}
