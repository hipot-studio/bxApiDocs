<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Enum;

enum CallbackSignatureStatus: string
{
	case Valid = 'valid';
	case Invalid = 'invalid';
	case Expired = 'expired';
}
