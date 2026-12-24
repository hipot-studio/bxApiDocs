<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Enum;

enum FileLaunchBannerCloseType: string
{
	case Close = 'close';
	case Later = 'later';
}
