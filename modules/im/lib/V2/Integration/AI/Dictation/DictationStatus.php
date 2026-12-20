<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Dictation;

/**
 * The outcome of a dictation as the author of the record learns it. There is no pending state
 * here: the client knows it is waiting from the moment the method answered it.
 */
enum DictationStatus: string
{
	case Success = 'Success';
	case Error = 'Error';
}
