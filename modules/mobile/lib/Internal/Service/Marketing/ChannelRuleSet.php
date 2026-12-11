<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing;

/**
 * A rule set that names its channel without reading anything, so the registry may put it aside and ask
 * for its rules only when the channel or one of its codes is first asked about. Every rule it gives must
 * belong to that channel.
 */
interface ChannelRuleSet extends RuleSet
{
	public function getChannel(): string;
}
