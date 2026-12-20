<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\CardCollection;
use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJobCollection;
use Bitrix\Main\Application;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class SaveGeneratedCardsCommand extends AbstractCommand
{
	public function __construct(
		public readonly CardCollection $cards,
		public readonly GenerationJobCollection $jobs,
	)
	{
	}

	protected function execute(): Result
	{
		$connection = Application::getConnection();
		$started = false;
		try
		{
			$connection->startTransaction();
			$started = true;
			(new SaveGeneratedCardsCommandHandler())($this);
			$connection->commitTransaction();

			return new Result();
		}
		catch (\Throwable)
		{
			if ($started)
			{
				$connection->rollbackTransaction();
			}

			return (new Result())->addError(new Error('Generated cards could not be saved.', 'GENERATION_SAVE_FAILED'));
		}
	}
}
