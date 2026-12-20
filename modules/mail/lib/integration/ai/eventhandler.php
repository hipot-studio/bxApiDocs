<?php

namespace Bitrix\Mail\Integration\AI;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\AI;
use Bitrix\Main;
use Bitrix\Main\Application;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class EventHandler
{
	public const SETTINGS_ITEM_MAIL_CODE = 'mail_copilot_item_enabled';
	public const SETTINGS_ITEM_MAIL_CRM_CODE = 'mail_crm_copilot_item_enabled';
	public const SETTINGS_ITEM_MAIL_SUBJECT_CODE = 'mail_subject_copilot_item_enabled';
	public const SETTINGS_ITEM_MAIL_SUBJECT_CRM_CODE = 'mail_subject_crm_copilot_item_enabled';

	private const CIS_ZONES = ['ru', 'by', 'kz', 'uz'];

	public static function onTuningLoad(): Main\Entity\EventResult
	{
		$result = new Main\Entity\EventResult();
		$items = [];

		if (!self::checkTextCategory())
		{
			$result->modifyFields([
				'items' => $items,
			]);

			return $result;
		}

		$items[self::SETTINGS_ITEM_MAIL_CODE] = [
			'group' => AI\Tuning\Defaults::GROUP_TEXT,
			'title' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SETTINGS_TITLE'),
			'header' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SETTINGS_SUBTITLE'),
			'type' => AI\Tuning\Type::BOOLEAN,
			'default' => true,
			'sort' => 400,
		];

		$items[self::SETTINGS_ITEM_MAIL_SUBJECT_CODE] = [
			'group' => AI\Tuning\Defaults::GROUP_TEXT,
			'title' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SUBJECT_SETTINGS_TITLE'),
			'header' => Loc::getMessage(
				'MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SUBJECT_SETTINGS_SUBTITLE',
				['#COPILOT_NAME#' => self::getCopilotName()],
			),
			'type' => AI\Tuning\Type::BOOLEAN,
			'default' => true,
			'sort' => 420,
		];

		if (Loader::includeModule('crm') && class_exists('\Bitrix\Crm\Integration\AI\AIManager'))
		{
			$items[self::SETTINGS_ITEM_MAIL_CRM_CODE] = [
				'group' => AI\Tuning\Defaults::GROUP_TEXT,
				'title' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_CRM_SETTINGS_TITLE_MSGVER_1'),
				'header' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_CRM_SETTINGS_SUBTITLE'),
				'type' => AI\Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 410,
			];

			$items[self::SETTINGS_ITEM_MAIL_SUBJECT_CRM_CODE] = [
				'group' => AI\Tuning\Defaults::GROUP_TEXT,
				'title' => Loc::getMessage('MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SUBJECT_CRM_SETTINGS_TITLE'),
				'header' => Loc::getMessage(
					'MAIL_INTEGRATION_AI_EVENTHANDLER_MAIL_SUBJECT_CRM_SETTINGS_SUBTITLE',
					['#COPILOT_NAME#' => self::getCopilotName()],
				),
				'type' => AI\Tuning\Type::BOOLEAN,
				'default' => true,
				'sort' => 430,
			];
		}

		$result->modifyFields([
			'items' => $items,
		]);

		return $result;
	}

	public static function isTextCategoryAvailable(): bool
	{
		static $isAvailable = null;

		$isAvailable ??= !empty(AI\Engine::getByCategory('text', AI\Context::getFake()));

		return $isAvailable;
	}

	private static function checkTextCategory(): bool
	{
		return self::isTextCategoryAvailable();
	}

	private static function getCopilotName(): string
	{
		if (Loader::includeModule('ui') && class_exists(CopilotNameService::class))
		{
			return (new CopilotNameService())->getCopilotName();
		}

		/** @see \Bitrix\Ui\Public\Enum\Copilot\CopilotName */
		$zone = strtolower(Application::getInstance()->getLicense()->getRegion() ?? 'en');

		return in_array($zone, self::CIS_ZONES, true) ? 'BitrixGPT' : 'CoPilot';
	}
}

