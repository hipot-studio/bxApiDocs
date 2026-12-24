<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Contract;

final class McpSelectionContract
{
	public const MAX_AUTH_IDS = 50;

	public const STATUS_SELECTED = 'selected';
	public const STATUS_EMPTY = 'empty';
	public const STATUS_UNAVAILABLE = 'unavailable';
}
