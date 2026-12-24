<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Im\EventHandler;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Core\Im\Param\RepeatUsageContextParam;
use Bitrix\AiAssistant\Core\Im\Param\RequestTemplateParam;
use Bitrix\Im\V2\Message\Param;
use Bitrix\Main\EventResult;

/**
 * Declares the message params of the module to im. Every one of them is hidden: an undeclared name
 * defaults to isHidden = false in Params::getType(), and a visible param goes out to REST and pull
 * for every member of the chat.
 *
 * The terminal context id and the repeat pair are server-side state the client never sees. The
 * request template triple names the record a turn was started from, and for a personal template the
 * key carries the id of its author, so it is no more publishable than the neighbouring COPILOT_*
 * params im hides itself.
 *
 * The declared type is part of the validation, not a note about it: im casts a value to it in
 * Param::setValue() before ImBot::onMessageAdd() reads the params. The version of the triple is
 * therefore declared as a string, so that RequestTemplateParser stays its only validator - a numeric
 * type would turn "12abc" into 12 and hand the parser a number the client never sent.
 */
final class MessageParamTypesEventHandler
{
	private const MODULE_ID = 'aiassistant';

	public static function handle(): EventResult
	{
		return new EventResult(
			EventResult::SUCCESS,
			[
				ImBot::PARAM_TERMINAL_CONTEXT_ID => [
					'type' => Param::TYPE_STRING,
					'className' => Param::class,
					'isHidden' => true,
				],
				RepeatUsageContextParam::VERSION_PARAM_NAME => [
					'type' => Param::TYPE_INT,
					'className' => Param::class,
					'isHidden' => true,
				],
				RepeatUsageContextParam::NAME => [
					'type' => Param::TYPE_JSON,
					'className' => RepeatUsageContextParam::class,
					'isHidden' => true,
				],
				RequestTemplateParam::ID_PARAM_NAME => [
					'type' => Param::TYPE_STRING,
					'className' => Param::class,
					'isHidden' => true,
				],
				RequestTemplateParam::TYPE_PARAM_NAME => [
					'type' => Param::TYPE_STRING,
					'className' => Param::class,
					'isHidden' => true,
				],
				RequestTemplateParam::VERSION_PARAM_NAME => [
					'type' => Param::TYPE_STRING,
					'className' => Param::class,
					'isHidden' => true,
				],
			],
			self::MODULE_ID,
		);
	}
}
