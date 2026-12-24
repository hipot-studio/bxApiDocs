<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage main
 * @copyright 2001-2021 Bitrix
 */
namespace Bitrix\Intranet\Component;

use Bitrix\Intranet\Service\ServiceContainer;
use Bitrix\Main\Loader;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Intranet\Integration\Timeman\Worktime;
use Bitrix\Intranet\Settings\Tools\ToolsManager;
use Bitrix\Main\UserTable;
use Bitrix\Main\Entity;

class UstatOnline extends \CBitrixComponent implements \Bitrix\Main\Engine\Contract\Controllerable, \Bitrix\Main\Errorable
{
	private const ONLINE_USERS_CACHE_TTL = 86400;
	private const ONLINE_USERS_CACHE_ID = 'intranet_ustat_online_users';
	private const ONLINE_USERS_CACHE_TABLE_ID = 'intranet_ustat_online';

	protected $errorCollection;

	public function __construct($component = null)
	{
		$this->errorCollection = new ErrorCollection();

		parent::__construct($component);
	}

	protected function listKeysSignedParameters()
	{
		return array();
	}

	public function getErrorByCode($code)
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	protected function getDefaultPreFilters()
	{
		return [ new \Bitrix\Intranet\ActionFilter\UserType(['employee']) ];
	}

	public function configureActions(): array
	{
		$defaultPrefilters = [
			new \Bitrix\Intranet\ActionFilter\UserType(['employee']),
		];

		return [
			'getAllOnlineUser' => [
				'prefilters' => $defaultPrefilters
			],
			'getOpenedTimemanUser' => [
				'prefilters' => $defaultPrefilters
			],
			'getClosedTimemanUser' => [
				'prefilters' => $defaultPrefilters
			],
			'checkTimeman' => [
				'prefilters' => $defaultPrefilters
			]
		];
	}

	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	public function onPrepareComponentParams($arParams)
	{
		if (!isset($this->arParams["PATH_TO_USER"]))
		{
			$arParams['PATH_TO_USER'] = SITE_DIR."company/personal/user/#user_id#/";
		}

		return parent::onPrepareComponentParams($arParams);
	}

	protected function getUserCount()
	{
		global $CACHE_MANAGER;

		$cache = new \CPHPCache;
		$cacheId = "USER_COUNT";
		$cacheDir = "/intranet/ustat_online/";

		if($cache->initCache(86400, $cacheId, $cacheDir))
		{
			$cacheVars = $cache->getVars();
			$userCount = $cacheVars["USER_COUNT"];
		}
		else
		{
			$cache->startDataCache();

			$CACHE_MANAGER->StartTagCache($cacheDir);
			$CACHE_MANAGER->RegisterTag('user_count');

			$users = UserTable::getList(array(
				"select" => [
					new Entity\ExpressionField('COUNT', 'COUNT(ID)'),
				],
				"filter" => [
					"=ACTIVE" => "Y",
					"=CONFIRM_CODE" => false,
					"!UF_DEPARTMENT" => false,
					"!=EXTERNAL_AUTH_ID" => UserTable::getExternalUserTypes()
				],
			));

			$userCountData = $users->fetch();
			$userCount = $userCountData['COUNT'];

			$CACHE_MANAGER->EndTagCache();
			$cache->endDataCache([
				"USER_COUNT" => $userCount
			]);
		}

		return $userCount;
	}

	public function isFullAnimationMode()
	{
		if (
			!isset($this->arResult['DISPLAY_MODE'])
			|| $this->arResult['DISPLAY_MODE'] !== 'sidebar'
			|| self::getUserCount() > 100
		)
		{
			return false;
		}

		return true;
	}

	public function getCurrentOnlineUserData()
	{
		global $CACHE_MANAGER;

		$cache = new \CPHPCache;
		$cacheId = "ONLINE_USER_DATA";
		$cacheDir = "/intranet/ustat_online/";

		if($cache->initCache(300, $cacheId, $cacheDir))
		{
			$cacheVars = $cache->getVars();
			$users = $cacheVars["USERS"];
			$count = $cacheVars["COUNT"];
		}
		else
		{
			$cache->startDataCache();
			$CACHE_MANAGER->StartTagCache($cacheDir);

			$users = [];
			$date = new DateTime;

			$select = [
				"ID", "LAST_NAME", "NAME", "SECOND_NAME", "LOGIN", "PERSONAL_PHOTO", "LAST_ACTIVITY_DATE"
			];

			$result = UserTable::query()
				->setSelect($select)
				->where('REAL_USER', 'expr', true)
				->addFilter('!UF_DEPARTMENT', false)
				->addFilter('ACTIVE', 'Y')
				->addFilter('>=LAST_ACTIVITY_DATE', $date->add('-'.$this->getLimitOnlineSeconds().' seconds'))
				->setLimit(7)
				->setOrder(['LAST_ACTIVITY_DATE' => 'DESC'])
				->exec()
			;

			while ($user = $result->fetch())
			{
				$element = self::prepareUser($user);
				$element = array_change_key_case($element, CASE_LOWER);
				foreach ($element as $key => $value)
				{
					if ($value instanceof DateTime)
					{
						$element[$key] = date('c', $value->getTimestamp());
					}
				}
				$users[] = $element;
			}

			$count = count($users);

			$CACHE_MANAGER->EndTagCache();
			$cache->endDataCache([
				"USERS" => $users,
				"COUNT" => $count,
			]);
		}

		return [
			"users" => $users,
			"count" => $count
		];
	}

	public function prepareList(): array
	{
		$users = [];

		$intranetUserRepository = ServiceContainer::getInstance()->userRepository();
		$count = $intranetUserRepository->findActiveUsersWithDepartmentsOnlineCount($this->arResult['LIMIT_ONLINE_SECONDS']);

		$userCollection = $intranetUserRepository->findActiveUsersWithDepartmentsOnline(
			$this->arResult['LIMIT_ONLINE_SECONDS'],
			$this->arResult['MAX_USER_TO_SHOW']
		);

		foreach ($userCollection as $user)
		{
			$users[] = [
				'ID' => $user->getId(),
				'AVATAR' => self::getAvatar($user->getId(), $user->getPersonalPhoto()),
			];

			$this->arResult['ONLINE_USERS_ID'][] = $user->getId();
		}

		return [
			'count' => $count,
			'users' => array_values($users),
		];
	}

	private static function getAvatar($userId, $personalPhotoId)
	{
		$avatarSrc = "";

		if(defined("BX_COMP_MANAGED_CACHE"))
			$ttl = 2592000;
		else
			$ttl = 600;
		$cache_id = 'user_avatar_'.$userId;
		$cache_dir = '/bx/user_avatar_'.substr(md5($userId), -2).'/';

		$obCache = new \CPHPCache;

		if($obCache->InitCache($ttl, $cache_id, $cache_dir))
		{
			$avatarSrc = $obCache->GetVars();
		}
		else
		{
			if(defined("BX_COMP_MANAGED_CACHE"))
			{
				global $CACHE_MANAGER;
				$CACHE_MANAGER->StartTagCache($cache_dir);
			}

			if (intval($personalPhotoId) > 0)
			{
				$imageFile = \CFile::GetFileArray($personalPhotoId);
				if ($imageFile !== false)
				{
					$arFileTmp = \CFile::ResizeImageGet(
						$imageFile,
						array("width" => 100, "height" => 100),
						BX_RESIZE_IMAGE_EXACT,
						false
					);
					$avatarSrc = $arFileTmp["src"];
				}
			}
			if(defined("BX_COMP_MANAGED_CACHE"))
			{
				$CACHE_MANAGER->RegisterTag("USER_NAME_".$userId);
				$CACHE_MANAGER->EndTagCache();
			}

			if($obCache->StartDataCache())
			{
				$obCache->EndDataCache($avatarSrc);
			}
		}

		return $avatarSrc;
	}

	private static function prepareUser(array $params): array
	{
		$user = [];

		$user['ID'] = (int)$params["ID"];
		$user["NAME"] = \CUser::FormatName("#NAME# #LAST_NAME#", array(
			"NAME" => $params["NAME"],
			"LAST_NAME" => $params["LAST_NAME"],
			"SECOND_NAME" => $params["SECOND_NAME"],
			"LOGIN" => $params["LOGIN"]
		));

		$user['AVATAR'] = self::getAvatar($params["ID"], $params["PERSONAL_PHOTO"]);
		$user['LAST_ACTIVITY_DATE'] = $params["LAST_ACTIVITY_DATE"];

		return $user;
	}

	public static function prepareToJson(array $list): string
	{
		foreach ($list as $index => $element)
		{
			foreach ($element as $key => $value)
			{
				if (is_array($value))
				{
					$list[$index][$key] = array_change_key_case($value, CASE_LOWER);
				}
				else if ($value instanceof DateTime)
				{
					$list[$index][$key] = date('c', $value->getTimestamp());
				}
				else
				{
					$list[$index][$key] = $value;
				}
			}

			$list[$index] = array_change_key_case($list[$index], CASE_LOWER);
		}

		return \Bitrix\Main\Web\Json::encode($list);
	}

	public function getAllOnlineUserAction($pageNum)
	{
		$pageNum = intval($pageNum);
		if ($pageNum <= 0)
		{
			$pageNum = 1;
		}

		$select = [
			"ID", "LAST_NAME", "NAME", "SECOND_NAME", "LOGIN", "PERSONAL_PHOTO", "LAST_ACTIVITY_DATE",
		];

		$users = [];
		$pageSize = 10;
		$date = new DateTime;

		$result = UserTable::query()
			->setSelect($select)
			->where('REAL_USER', 'expr', true)
			->addFilter('!UF_DEPARTMENT', false)
			->addFilter('ACTIVE', 'Y')
			->addFilter('>=LAST_ACTIVITY_DATE', $date->add('-'.$this->getLimitOnlineSeconds().' seconds'))
			->setLimit($pageSize)
			->setOrder(['LAST_LOGIN' => 'DESC'])
			->setOffset(($pageNum - 1) * $pageSize)
			->exec()
		;

		while ($user = $result->fetch())
		{
			$userResult = self::prepareUser($user);
			$userResult["PATH_TO_USER_PROFILE"] = \CComponentEngine::MakePathFromTemplate(
				$this->arParams["PATH_TO_USER"], array("user_id" => $user['ID'])
			);

			$users[] = $userResult;
		}

		if (!empty($users))
		{
			return $users;
		}
		else
		{
			return false;
		}
	}

	public function getTimemanUser($pageNum, $status)
	{
		$pageNum = intval($pageNum);
		if ($pageNum <= 0)
		{
			$pageNum = 1;
		}

		$userIds = Worktime::getTMUserData($status);

		if (empty($userIds))
		{
			return false;
		}

		$users = [];

		$select = [
			"ID", "LAST_NAME", "NAME", "SECOND_NAME", "LOGIN", "PERSONAL_PHOTO", "LAST_ACTIVITY_DATE",
		];

		$pageSize = 10;

		$result = UserTable::query()
			->setSelect($select)
			->addFilter('!UF_DEPARTMENT', false)
			->addFilter('ACTIVE', 'Y')
			->where('REAL_USER', 'expr', true)
			->whereIn('ID', $userIds)
			->setLimit($pageSize)
			->setOffset(($pageNum - 1) * $pageSize)
			->exec()
		;

		while ($user = $result->fetch())
		{
			$userResult = self::prepareUser($user);
			$userResult["PATH_TO_USER_PROFILE"] = \CComponentEngine::MakePathFromTemplate(
				$this->arParams["PATH_TO_USER"], array("user_id" => $user['ID'])
			);

			$users[] = $userResult;
		}

		return $users;
	}

	public function getOpenedTimemanUserAction($pageNum)
	{
		$res = self::getTimemanUser($pageNum, Worktime::STATUS_OPENED);
		return $res;
	}

	public function getClosedTimemanUserAction($pageNum)
	{
		$res = self::getTimemanUser($pageNum, Worktime::STATUS_CLOSED);
		return $res;
	}

	public function checkTimemanAction()
	{
		$res = Worktime::getTMDayData();

		return $res;
	}

	public function checkMaxOnlineOption()
	{
		$newValue = [];
		$currentDate = new Date;
		$currentDate = $currentDate->getTimestamp();

		$cache = Application::getInstance()->getManagedCache();
		$cache->read(self::ONLINE_USERS_CACHE_TTL, self::ONLINE_USERS_CACHE_ID, self::ONLINE_USERS_CACHE_TABLE_ID);
		$data = $cache->get(self::ONLINE_USERS_CACHE_ID);
		$isChanged = false;
		if (is_array($data))
		{
			$newValue = $data;
			$optionDate = is_numeric($data["date"] ?? null) ? $data["date"] : 0;

			if ($currentDate > $optionDate)
			{
				$isChanged = true;
				$newValue = [
					"date" => $currentDate,
					"userIds" => $this->arResult['ONLINE_USERS_ID']
				];
			}
			else
			{
				$diffAr = array_diff($this->arResult['ONLINE_USERS_ID'], $data["userIds"]);
				if (count($diffAr) > 0)
				{
					$isChanged = true;
					$newValue["userIds"] = array_unique(array_merge($data["userIds"], $this->arResult['ONLINE_USERS_ID']));
				}
			}
		}
		else
		{
			$isChanged = true;
			$newValue = [
				"date" => $currentDate,
				"userIds" => $this->arResult['ONLINE_USERS_ID']
			];
		}

		if ($isChanged)
		{
			$cache->set(self::ONLINE_USERS_CACHE_ID, $newValue);
		}

		$this->arResult["MAX_ONLINE_USER_COUNT_TODAY"] = count($newValue["userIds"]);
	}

	public function checkTimeman():bool
	{
		$this->arResult["IS_TIMEMAN_INSTALLED"] = Loader::includeModule("timeman");
		$this->arResult["IS_FEATURE_TIMEMAN_AVAILABLE"] = true;

		if (
			$this->arResult["IS_TIMEMAN_INSTALLED"] &&
			Loader::includeModule("bitrix24")
			&& !\Bitrix\Bitrix24\Feature::isFeatureEnabled("timeman")
		)
		{
			$this->arResult["IS_FEATURE_TIMEMAN_AVAILABLE"] = false;
		}

		if (
			$this->arResult["IS_TIMEMAN_INSTALLED"]
			&& $this->arResult["IS_FEATURE_TIMEMAN_AVAILABLE"]
			&& ToolsManager::getInstance()->checkAvailabilityByToolId('worktime')
		)
		{
			return true;
		}

		return false;
	}

	public function prepareTimemanData()
	{
		$res = Worktime::getTMDayData();

		$this->arResult["OPENED_DAY_COUNT"] = $res["OPENED"];
		$this->arResult["CLOSED_DAY_COUNT"] = $res["CLOSED"];
	}

	public function getLimitOnlineSeconds()
	{
		return UserTable::getSecondsForLimitOnline() ?: 1440;
	}
}
