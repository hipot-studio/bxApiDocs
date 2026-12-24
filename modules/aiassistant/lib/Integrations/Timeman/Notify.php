<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Timeman;

use Bitrix\AI\Facade\Bitrix24;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\Im\V2\Message\Params;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Loader;
use Bitrix\Main\Config\Option;
use Bitrix\Im\User;
use Bitrix\Main\Type\DateTime;
use Bitrix\Im\Bot;
use Bitrix\Main\Web\Uri;

class Notify
{
	private const TEST_OPTION = 'timeman_unlimited_notifications';
	private const MODULE_BIZPROC = 'bizproc';
	private const BITRIX_AI_DAY_PLAN_AVAILABLE = 'bitrix_ai_day_plan_available';

	public function getPlans(int $userId): ?array
	{
		if (ImBot::isPlannerMessageDisabled($userId))
		{
			return null;
		}

		if (
			$this->isBizProcDayPlanAgentEnabled()
			&& Loader::includeModule('ai')
			&& Bitrix24::isCisZone()
		)
		{
			return null;
		}

		if (
			!Loader::includeModule('im')
			|| !Loader::includeModule('imbot')
			|| User::getInstance($userId)->isExtranet()
		)
		{
			return null;
		}

		$dateNow = new DateTime();
		if (
			Option::get('aiassistant', static::TEST_OPTION, 'N') !== 'Y'
			&& ImBot::getBotOption($userId, 'planner_message', 0) >= $dateNow->format('Ymd')
		)
		{
			return null;
		}

		ImBot::setBotOption($userId, 'planner_message', $dateNow->format('Ymd'));

		$language = null;
		$botData = Bot::getCache(ImBot::getBotId());
		if ($botData['LANG'])
		{
			$language = $botData['LANG'];
			Loc::loadLanguageFile(__FILE__, $language);
		}

		$welcomeMessage = '';

		if (ImBot::getBotOption($userId, 'last_message', 0) < $dateNow->format('Ymd'))
		{
			$welcomeMessage = $this->getHelloMessage($userId, $language) . ' :) [br]';
		}

		[$answer, $attaches] = $this->getDataForPlans($userId, $language);

		if (empty($answer))
		{
			return null;
		}

		$answer = $welcomeMessage . '[br]' . $answer;

		$keyboard = $this->getKeyboardButtons($userId);

		return [
			'DIALOG_ID' => $userId,
			'MESSAGE' => $answer,
			'ATTACH' => $attaches,
			'URL_PREVIEW' => 'N',
			'PARAMS' => [Params::COMPONENT_ID => ImBot::AI_ASSISTANT_MESSAGE_TYPE],
			'KEYBOARD' => $keyboard,
		];
	}

	private function getDataForPlans($userId, $language): array
	{
		$answer = '';
		$attaches = [];
		if (!Loader::includeModule('intranet') || !Loader::includeModule('calendar'))
		{
			return [$answer, $attaches];
		}

		$calendarEventUrl = \CCalendar::GetPath('user', $userId, true);
		$attach = new \CIMMessageParamAttach(1, \CIMMessageParamAttach::CHAT);
		$events = \CCalendarEventHandlers::OnPlannerInit([
			'FULL' => true,
			'USER_ID' => $userId
		]);

		if (is_array($events['DATA']['EVENTS']))
		{
			foreach ($events['DATA']['EVENTS'] as $event)
			{
				$eventTimeFormatted = Loc::getMessage(
					'AI_ASSISTANT_MESSAGE_CALEND_3',
					[
						'#TIME_1#' => $event['TIME_FROM'],
						'#TIME_2#' => $event['TIME_TO']
					],
					$language
				);

				if ($event['TIME_FROM'] === $event['TIME_TO'] && $event['TIME_FROM'] === '00:00')
				{
					$eventTimeFormatted = Loc::getMessage(
						'AI_ASSISTANT_MESSAGE_CALEND_4',
						null,
						$language
					);
				}

				$attach->AddGrid(array(
					array(
						"VALUE" => $eventTimeFormatted,
						"LINK" => (new Uri($calendarEventUrl))
							->addParams([
								'EVENT_ID' => (int)$event['ID'],
								'EVENT_DATE' => str_replace('/', '.', \CCalendar::Date(\CCalendar::Timestamp($event['DATE_FROM']), false))
							])
							->getUri(),
						"DISPLAY" => "LINE",
						"WIDTH" => 120,
					),
					array(
						"VALUE" => $event['NAME'],
						"DISPLAY" => "LINE"
					),
				));
			}
		}
		if (!$attach->IsEmpty())
		{
			$answer .= match (mt_rand(1, 4))
			{
				1 => Loc::getMessage('AI_ASSISTANT_MESSAGE_CALEND_1_1', null, $language),
				2 => Loc::getMessage('AI_ASSISTANT_MESSAGE_CALEND_1_2', null, $language),
				3 => Loc::getMessage('AI_ASSISTANT_MESSAGE_CALEND_1_3', null, $language),
				4 => Loc::getMessage('AI_ASSISTANT_MESSAGE_CALEND_1_4', null, $language),
			};

			$attaches[] = $attach;
		}

		return [$answer, $attaches];
	}

	private function getHelloMessage($userId, $language = null): ?string
	{
		$userName = User::getInstance($userId)->getName(false);
		if (!$userName)
		{
			return "";
		}

		$dateNow = new DateTime();
		$dateNow->add(\CTimeZone::GetOffset() . ' SECOND');
		$hour = $dateNow->format('H');

		if (($hour >= 18 && $hour <= 23) || ($hour >= 0 && $hour < 5))
		{
			return Loc::getMessage('AI_ASSISTANT_MESSAGE_HELLO_EVENING', ['#USER_NAME#' => $userName], $language);
		}

		if ($hour >= 5 && $hour < 12)
		{
			return Loc::getMessage('AI_ASSISTANT_MESSAGE_HELLO_MORNING', ['#USER_NAME#' => $userName], $language);
		}

		return Loc::getMessage('AI_ASSISTANT_MESSAGE_HELLO_DAY', ['#USER_NAME#' => $userName], $language);
	}

	private function getKeyboardButtons(int $userId): array
	{
		$featureStorage = Feature::getInstance();
		if (!$featureStorage->isSuggestsEnabled())
		{
			return [];
		}

		$buttons = [];

		if ($featureStorage->isCreateTasksToolEnabled($userId))
		{
			$buttons[] = $this->buildSendButton(
				Loc::getMessage('AI_ASSISTANT_INTEGRATIONS_TIMEMAN_NOTIFY_BUTTON_CREATE_TASK_MSGVER_1') ?? '',
			);
		}

		if ($featureStorage->isUpdateTasksToolEnabled($userId))
		{
			$buttons[] = $this->buildSendButton(
				Loc::getMessage('AI_ASSISTANT_INTEGRATIONS_TIMEMAN_NOTIFY_BUTTON_UPDATE_TASK') ?? '',
			);
		}

		if ($featureStorage->isSearchTasksToolEnabled($userId))
		{
			$buttons[] = $this->buildSendButton(
				Loc::getMessage('AI_ASSISTANT_INTEGRATIONS_TIMEMAN_NOTIFY_BUTTON_SEARCH_TASK') ?? '',
			);
		}

		return $buttons;
	}

	private function buildSendButton(string $text): array
	{
		return [
			'TEXT' => $text,
			"ACTION" => "SEND",
			'ACTION_VALUE' => $text,
			"DISPLAY" => "LINE",
		];
	}

	private function isBizProcDayPlanAgentEnabled(): bool
	{
		return Option::get(self::MODULE_BIZPROC, self::BITRIX_AI_DAY_PLAN_AVAILABLE, 'N') === 'Y';
	}
}
