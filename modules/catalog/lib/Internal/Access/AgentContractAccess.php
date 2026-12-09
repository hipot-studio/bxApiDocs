<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Access;

use Bitrix\Catalog\v2\AgentContract;

final class AgentContractAccess
{
	/**
	 * Checks whether the current user may manage agent contracts (sale module right "W" and above).
	 *
	 * @return bool
	 */
	public function canManage(): bool
	{
		return AgentContract\AccessController::check();
	}
}
