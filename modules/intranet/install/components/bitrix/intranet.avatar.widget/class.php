<?php

use Bitrix\Intranet;
use Bitrix\Intranet\Enum\UserRole;
use Bitrix\Intranet\Internal\Integration\Timeman\WorkTime;
use Bitrix\Main\Web\Uri;
use Bitrix\Intranet\User\Widget\Content;

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

class IntranetAvatarWidget extends \CBitrixComponent
{
	public function executeComponent()
	{
		$user = new Intranet\User();
		$userId = $user->getId();

		$this->arResult['skeleton'] = (new Intranet\User\Widget())->getSkeletonConfiguration();
		$this->arResult['avatar'] = Uri::urnEncode((new Intranet\User\Widget\Content\Main($user))->getUserPhotoSrc());
		$userRole = $user->getUserRole();
		$this->arResult['userRole'] = $userRole->value;
		$this->arResult['userId'] = $userId;
		$this->arResult['signDocumentsCounter'] = Content\Tool\MyDocuments::getCount();
		$this->arResult['signDocumentsPullEventName'] = Content\Tool\MyDocuments::getCounterEventName();
		$this->arResult['verifyPhoneCounter'] = Content\Tool\Security::hasPhoneConfirmationCounter();
		$this->arResult['hasLostDevice'] = Content\Tool\Security::hasLostDevice();
		$this->arResult['verifyPhonePullEventName'] = Content\Tool\Security::getPullEventName();
		$this->arResult['workTimeData'] = $this->getWorkTimeData($userId);
		$this->arResult['annualSummaryCloseHint'] = null;

		if ($userId > 0 && in_array($userRole, [UserRole::ADMIN, UserRole::INTRANET], true))
		{
			$option = \CUserOptions::GetOption('intranet', 'annual_summary_close_hint_2026', [], $userId);
			$seen = is_array($option) && ($option['seen'] ?? null) === 'Y';
			$this->arResult['annualSummaryCloseHint'] = $seen ? 'seen' : 'unseen';
		}

		$this->includeComponentTemplate();
	}

	private function getWorkTimeData(int $currentUserId): array
	{
		$cache = new \CPHPCache;

		$cacheTtl = 3500;
		$cacheId = 'timeman-work-time-data-v3-' . $currentUserId;
		$cacheDir = '/timeman/work-time-data/' . $currentUserId;

		if ($cache->initCache($cacheTtl, $cacheId, $cacheDir))
		{
			return $cache->getVars();
		}

		$cache->startDataCache();

		$workTimeAvailable = WorkTime::canUse();

		$workTimeState = '';
		$workTimeAction = '';
		$workTimeClass = '';

		if ($workTimeAvailable)
		{
			$timeManUser = \CTimeManUser::instance();
			$workTimeState = $timeManUser->state();

			if ($workTimeState === 'CLOSED')
			{
				$workTimeAction = $timeManUser->openAction();
				$workTimeAction = ($workTimeAction === false) ? '' : $workTimeAction;

				if ($workTimeAction === 'OPEN')
				{
					$workTimeClass = '--worktime-not-started';
				}
				else
				{
					$workTimeClass = '--worktime-finished';
				}
			}
			elseif ($workTimeState === 'EXPIRED')
			{
				$workTimeClass = '--worktime-not-finished';
			}
			elseif ($workTimeState === 'PAUSED')
			{
				$workTimeClass = '--worktime-paused';
			}
		}

		$workTimeData = [
			'workTimeAvailable' => $workTimeAvailable,
			'workTimeState' => $workTimeState,
			'workTimeAction' => $workTimeAction,
			'workTimeClass' => $workTimeClass,
		];

		$cache->endDataCache($workTimeData);

		return $workTimeData;
	}
}
