<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker;

enum StickerType: string
{
	case Image = 'image';
	case Webm = 'webm';
}
