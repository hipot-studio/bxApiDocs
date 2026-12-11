<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Summary;

final class LeadSummaryLimits
{
	public const PROFILE_COMMENT_LENGTH = 2000;
	public const READ_TEXT_LENGTH = 20000;
	public const COMMUNICATIONS_PER_KIND = 9;
	public const TEXT_LENGTH = 1000;
	public const KIND_LENGTH = 9000;
	public const OPEN_LINE_SESSIONS = 5;
	public const SESSION_SCAN_LIMIT = 31;
	public const BINDINGS_PER_STEP = 200;
	public const BINDING_SCAN_STEPS = 3;
	public const CHAT_SCAN_LIMIT = 31;
	public const OPEN_LINE_MESSAGES = 100;
	public const MESSAGE_LENGTH = 2000;
	public const HISTORY_LENGTH = 20000;
}
