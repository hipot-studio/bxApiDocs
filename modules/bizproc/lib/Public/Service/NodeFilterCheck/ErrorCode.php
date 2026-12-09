<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\NodeFilterCheck;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__DIR__ . '/NodeFilterCheckService.php');

/**
 * Stable reason why the check of a node filter was refused. Backing values are the codes of the errors
 * carried by the result, so the designer branches on the code and never on the message.
 */
enum ErrorCode: string
{
	case TemplateNotFound = 'TEMPLATE_NOT_FOUND';
	case NodeNotSaved = 'NODE_NOT_SAVED';
	case FilterChained = 'FILTER_CHAINED';
	case SourceUnavailable = 'SOURCE_UNAVAILABLE';

	public function getMessage(): string
	{
		return Loc::getMessage('BIZPROC_PUBLIC_SERVICE_NODE_FILTER_CHECK_ERROR_' . $this->value) ?? '';
	}

	public function createError(mixed $customData = null, ?string $message = null): Error
	{
		return new Error($message ?? $this->getMessage(), $this->value, $customData);
	}
}
