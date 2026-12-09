<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Node;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The one rollout flag of the process control nodes: while it is off the nodes stay out of the catalog
 * of the designer and the events of the foundation start no handlers.
 */
final class ProcessControlNodesFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
