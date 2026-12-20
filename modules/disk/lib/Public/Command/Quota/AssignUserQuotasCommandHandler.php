<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Command\Quota;

use Bitrix\Disk\Internal\Service\Quota\QuotaBatchAssignment;

readonly class AssignUserQuotasCommandHandler
{
	public function __construct(
		protected QuotaBatchAssignment $batchAssignment,
	)
	{
	}

	/**
	 * @param AssignUserQuotasCommand $command
	 * @return array{assigned: int[], failed: list<array{userId: int, name: string, code: string}>, changedCount: int}
	 */
	public function __invoke(AssignUserQuotasCommand $command): array
	{
		return $this->batchAssignment->assign(
			$command->userIds,
			$command->quotaGb,
			$command->confirmReplace,
			$command->confirmBelowUsage,
		);
	}
}
