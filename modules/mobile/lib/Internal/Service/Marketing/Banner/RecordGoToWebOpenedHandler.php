<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Command\Marketing\RecordGoToWebOpenedCommand;
use Bitrix\Mobile\Internal\Service\Marketing\Fact\GoToWebScreenStorage;

/**
 * Records the first opening of the screen "log in from a computer", the deed of the last step of the tasks
 * activation banner.
 */
final class RecordGoToWebOpenedHandler
{
	private readonly GoToWebScreenStorage $storage;
	/** @var \Closure(): DateTime the current moment */
	private readonly \Closure $now;

	/**
	 * @param (\Closure(): DateTime)|null $now the current moment; the clock of the server when not given
	 */
	public function __construct(?GoToWebScreenStorage $storage = null, ?\Closure $now = null)
	{
		$this->storage = $storage ?? new GoToWebScreenStorage();
		$this->now = $now ?? static fn(): DateTime => new DateTime();
	}

	/**
	 * @return Result with array{recorded: bool} as data: false when the opening was recorded before
	 */
	public function __invoke(RecordGoToWebOpenedCommand $command): Result
	{
		return (new Result())->setData(['recorded' => $this->storage->record($command->userId, ($this->now)())]);
	}
}
