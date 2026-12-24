<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum ChatMode: string
{
	case Default = 'default';
	case Inline = 'inline';

	public static function fromParams(array $params): self
	{
		return self::tryFrom((string)($params['chatMode'] ?? '')) ?? self::Default;
	}
}
