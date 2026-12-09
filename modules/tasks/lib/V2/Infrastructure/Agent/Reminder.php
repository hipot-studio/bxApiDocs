<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Tasks\Update\AgentInterface;
use Bitrix\Tasks\Update\AgentTrait;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Reminder\Dispatch\ReminderDispatchService;

final class Reminder implements AgentInterface
{
	use AgentTrait;

	public function __construct(
		private readonly ReminderDispatchService $dispatchService,
	)
	{

	}

	public static function execute(): string
	{
		$agent = new self(
			Container::getInstance()->get(ReminderDispatchService::class),
		);

		$agent->run();

		return $agent::getAgentName();
	}

	private function run(): void
	{
		$this->dispatchService->run();
	}
}
