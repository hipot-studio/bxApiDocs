<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Handler;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Im\Bot;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class UpdateMartaHandler
{
	public static function enableMartaReactions(): string
	{
		if (Loader::includeModule('im') && Loader::includeModule('imbot'))
		{
			$botId = ImBot::getBotId();
			if ($botId)
			{
				Bot::update(
					[
						'BOT_ID' => $botId,
					],
					[
						'METHOD_REACTION_CHANGE' => 'onReactionChange',
						'REACTIONS_ENABLED' => 'Y',
					]
				);
			}

			return '';
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	public static function updateMartaName(): string
	{
		if (Loader::includeModule('im') && Loader::includeModule('imbot'))
		{
			$botId = ImBot::getBotId();
			if ($botId)
			{
				Loc::loadLanguageFile(
					Application::getDocumentRoot() . '/bitrix/modules/aiassistant/lib/Core/Im/ImBot.php'
				);
				$user = new \CUser();
				$user->Update(
					$botId,
					['NAME' => Loc::getMessage('AIASSISTANT_BOT_NAME_MSGVER_1')]
				);
			}

			return '';
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	public static function updateMartaCommands(): string
	{
		try
		{
			if (Loader::includeModule('im') && Loader::includeModule('imbot'))
			{
				ImBot::updateRegisterCommands();

				if (ImBot::ensureActionCommand())
				{
					return '';
				}
			}
		}
		catch (\Throwable $exception)
		{
			self::logCommandUpdateFailure($exception);
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	/** Normalizes the common action command independently of the bot registration. */
	public static function cleanupDuplicateActionCommands(): string
	{
		try
		{
			if (
				Loader::includeModule('im')
				&& Loader::includeModule('imbot')
				&& ImBot::ensureActionCommand()
			)
			{
				return '';
			}
		}
		catch (\Throwable $exception)
		{
			self::logCommandUpdateFailure($exception);
		}

		return __CLASS__ . '::' . __FUNCTION__ . '();';
	}

	private static function logCommandUpdateFailure(\Throwable $exception): void
	{
		try
		{
			ServiceLocator::getInstance()->get(TracedLogger::class)->warning(
				'Assistant command update failed, agent will retry',
				[
					'exception' => $exception::class,
					'message' => $exception->getMessage(),
				],
			);
		}
		catch (\Throwable)
		{
		}
	}
}
