<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\History;

use Bitrix\Im\V2\Message\Params;

enum ImEventCode: string
{
	case CHAT_JOIN = 'CHAT_JOIN';
	case CHAT_LEAVE = 'CHAT_LEAVE';
	case CHAT_CREATED = 'CHAT_CREATED';
	case CONFERENCE_CREATED = 'CONFERENCE_CREATED';
	case COPILOT_WELCOME = 'COPILOT_WELCOME';
	case SYSTEM = 'SYSTEM';

	/**
	 * Resolve event code from primitive values extracted from message params.
	 * Testable without a real Message object.
	 */
	public static function resolveFromPrimitives(?string $code, ?string $componentId): self
	{
		if ($code !== null)
		{
			$fromCode = match ($code) {
				'CHAT_JOIN' => self::CHAT_JOIN,
				'CHAT_LEAVE' => self::CHAT_LEAVE,
				default => null,
			};
			if ($fromCode !== null)
			{
				return $fromCode;
			}
		}

		if ($componentId !== null)
		{
			$fromComponent = match ($componentId) {
				'ChatCreationMessage',
				'GeneralChatCreationMessage',
				'ChannelCreationMessage',
				'GeneralChannelCreationMessage',
				'OwnChatCreationMessage',
				'SupportChatCreationMessage' => self::CHAT_CREATED,
				'ConferenceCreationMessage' => self::CONFERENCE_CREATED,
				'ChatCopilotCreationMessage',
				'ChatCopilotAddedUsersMessage' => self::COPILOT_WELCOME,
				default => null,
			};
			if ($fromComponent !== null)
			{
				return $fromComponent;
			}
		}

		return self::SYSTEM;
	}

	/**
	 * Resolve event code from a raw Im Message.
	 */
	public static function resolveFromMessage(\Bitrix\Im\V2\Message $message): self
	{
		$params = $message->getParams();

		$code = $params->isSet(Params::CODE)
			? (string)$params->get(Params::CODE)->getValue()
			: null;

		$componentId = $params->isSet(Params::COMPONENT_ID)
			? (string)$params->get(Params::COMPONENT_ID)->getValue()
			: null;

		return self::resolveFromPrimitives($code, $componentId);
	}
}
