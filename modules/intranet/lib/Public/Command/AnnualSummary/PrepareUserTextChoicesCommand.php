<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;

final class PrepareUserTextChoicesCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		private readonly PrepareUserTextChoicesCommandHandler $handler = new PrepareUserTextChoicesCommandHandler(),
	)
	{
	}

	protected function execute(): Result
	{
		try
		{
			($this->handler)($this);

			return new Result();
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Annual summary text preparation failed.', 'PREPARATION_FAILED'));
		}
	}
}
