<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\AgentContract;

use Bitrix\Catalog\v2\AgentContract\Manager;
use Bitrix\Main\Result;

final class AgentContractService
{
	/**
	 * Deletes the agent contract together with its product links.
	 *
	 * @param int $id
	 * @return Result
	 */
	public function delete(int $id): Result
	{
		return Manager::delete($id);
	}
}
