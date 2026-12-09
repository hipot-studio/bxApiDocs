<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Service;

use Bitrix\Main\Result;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Task\Completion\TaskCompletionService;
use Bitrix\Tasks\V2\Public\Command\Task\Status\DisapproveTaskCommand;
use Bitrix\Tasks\V2\Public\Command\Task\Status\RenewTaskCommand;

class TaskStatusService
{
	public function complete(
		int $taskId,
		int $userId,
		string $eventGuid = '',
		bool $withCheckList = true,
	): Result
	{
		return Container::getInstance()->get(TaskCompletionService::class)->complete(
			$taskId,
			$this->createConfig($userId, $eventGuid),
			$withCheckList,
		);
	}

	public function disapprove(int $taskId, int $userId, string $eventGuid = ''): Result
	{
		return (new DisapproveTaskCommand(
			$taskId,
			$this->createConfig($userId, $eventGuid),
		))->run();
	}

	public function renew(int $taskId, int $userId, string $eventGuid = ''): Result
	{
		return (new RenewTaskCommand(
			$taskId,
			$this->createConfig($userId, $eventGuid),
		))->run();
	}

	private function createConfig(int $userId, string $eventGuid): UpdateConfig
	{
		return new UpdateConfig(
			userId: $userId,
			useConsistency: true,
			eventGuid: $eventGuid === '' ? null : $eventGuid,
		);
	}
}
