<?php

declare(strict_types=1);

namespace Bitrix\Main\Mail\Smtp;

enum AuthCheckResult: string
{
	case Success = 'success';
	case Failure = 'failure';
	case Unknown = 'unknown';
}
