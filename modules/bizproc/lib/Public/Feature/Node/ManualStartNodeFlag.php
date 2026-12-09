<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Node;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout flag of the node of the manual start from the Automation section: while it is off the node stays
 * out of the catalog of the designer and its templates get no rows in the "Start processes" slider.
 */
final class ManualStartNodeFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
