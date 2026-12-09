<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Integration\Im;

use Bitrix\Bizproc\Public\Feature\Workflow\WorkflowChatFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * Toggle of the chat of a process, and the only place the flag is read from. Everything that used to ask
 * whether im is installed - the service of the chat, the synchronization of its members, the handlers of
 * its events and the counters - asks isAvailable() instead, so a portal with the flag off behaves exactly
 * as one without im: no chat is created, no signal is published from a chat, and the old storage keeps
 * answering for the counters and for the mark of reading.
 *
 * The switch is the feature flag {@see WorkflowChatFlag}, off by default. It belongs to the whole portal and
 * is read with an empty context, so the answer is the same for every user and in every place - a hit, an
 * agent, a background job of im. A portal is switched over from DOCUMENT_ROOT/bitrix with
 * php bitrix.php main:feature:enable 'Bitrix\Bizproc\Public\Feature\Workflow\WorkflowChatFlag'
 * and the flag carries no rules.
 *
 * Reading the flag queries the ORM, so it must never be asked while the module is being included: not in
 * include.php, not in the handler of the registration of the chat types, not in the updater.
 */
final class WorkflowChatFeature
{
	public static function isOn(): bool
	{
		return Feature::isEnabled(WorkflowChatFlag::class, new Context());
	}

	public static function isAvailable(): bool
	{
		return self::isOn() && Loader::includeModule('im');
	}
}
