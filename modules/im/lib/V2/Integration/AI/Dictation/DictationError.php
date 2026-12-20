<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Dictation;

use Bitrix\Im\V2\Error;
use Bitrix\Main\Localization\Loc;

class DictationError extends Error
{
	public const
		NOT_AVAILABLE = 'NOT_AVAILABLE',
		EMPTY_RECORD = 'EMPTY_RECORD',
		RECORD_TOO_LARGE = 'RECORD_TOO_LARGE',
		STORAGE_FAILED = 'STORAGE_FAILED',
		QUEUE_FAILED = 'QUEUE_FAILED'
	;

	protected function loadErrorMessage($code, $replacements): string
	{
		return Loc::getMessage("ERROR_DICTATION_{$code}", $replacements) ?: '';
	}

	protected function loadErrorDescription($code, $replacements): string
	{
		return Loc::getMessage("ERROR_DICTATION_{$code}_DESC", $replacements) ?: '';
	}
}
