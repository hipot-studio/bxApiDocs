<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\Worktime;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Public\Dto\Record\StartContext;

class StartCommand extends AbstractCommand
{
	public function __construct(
		public readonly int $userId,
		public readonly ?int $scheduleId = null,
		public readonly ?int $shiftId = null,
		public readonly array $tasks = [],
		public readonly ?string $ipOpen = null,
		public readonly ?float $latitudeOpen = null,
		public readonly ?float $longitudeOpen = null,
		public readonly ?string $device = null,
		public readonly ?StartContext $startContext = null,
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(StartCommandHandler::class);

		try
		{
			return $handler($this);
		}
		catch (\Exception $e)
		{
			return $result->addError(Error::createFromThrowable($e));
		}
	}
}
