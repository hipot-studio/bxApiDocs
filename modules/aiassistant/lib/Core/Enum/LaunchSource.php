<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum LaunchSource: string
{
	public const PARAM_KEY = 'launchSource';

	case Chat = 'chat';
	case Mention = 'mention';

	public static function fromParams(array $params): self
	{
		$value = $params[self::PARAM_KEY] ?? null;
		if (!is_string($value))
		{
			return self::Chat;
		}

		return self::tryFrom($value) ?? self::Chat;
	}
}
