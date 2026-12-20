<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker;

use Bitrix\Im\V2\Error;
use Bitrix\Main\Localization\Loc;

class StickerError extends Error
{
	public const PACK_NOT_AVAILABLE = 'PACK_NOT_AVAILABLE';
	public const STICKER_SENDING_ERROR = 'STICKER_SENDING_ERROR';
	public const MAX_STICKERS_ERROR = 'MAX_STICKERS_ERROR';
	public const MAX_PACKS_ERROR = 'MAX_PACKS_ERROR';
	public const ACCESS_DENIED = 'ACCESS_DENIED';
	public const WRONG_PACK_TYPE = 'WRONG_PACK_TYPE';
	public const PACK_CREATION_ERROR = 'PACK_CREATION_ERROR';
	public const LINK_EXISTS = 'LINK_EXISTS';
	public const PACK_NOT_FOUND = 'PACK_NOT_FOUND';
	public const EMPTY_PACK_NAME = 'EMPTY_PACK_NAME';
	public const EMPTY_STICKERS = 'EMPTY_STICKERS';
	/**
	 * A refusal of a file carries a code and no words: the reason is told by the client, which has a
	 * phrase of its own for every code it knows and a phrase of its own for a code it does not. Words
	 * written here would be a second wording of the same reason, shown to no one and translated all
	 * the same.
	 */
	public const WRONG_FILE_FORMAT = 'WRONG_FILE_FORMAT';
	public const WRONG_VIDEO_CODEC = 'WRONG_VIDEO_CODEC';
	public const FILE_LIMIT_EXCEEDED = 'FILE_LIMIT_EXCEEDED';
	public const BROKEN_FILE = 'BROKEN_FILE';
	public const PREVIEW_REQUIRED = 'PREVIEW_REQUIRED';
	public const PACK_IS_BUSY = 'PACK_IS_BUSY';

	protected function loadErrorMessage($code, $replacements): string
	{
		return Loc::getMessage("ERROR_STICKER_{$code}", $replacements) ?: '';
	}

	protected function loadErrorDescription($code, $replacements): string
	{
		return Loc::getMessage("ERROR_STICKER_{$code}_DESC", $replacements) ?: '';
	}
}
