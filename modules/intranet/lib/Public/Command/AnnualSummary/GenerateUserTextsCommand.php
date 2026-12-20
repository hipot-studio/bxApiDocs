<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Public\Provider\AnnualSummary\GenerationUserProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;

final class GenerateUserTextsCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		private readonly GenerationUserProvider $provider = new GenerationUserProvider(),
		private readonly GenerateUserTextsCommandHandler $handler = new GenerateUserTextsCommandHandler(),
	)
	{
	}

	protected function execute(): Result
	{
		try
		{
			$summaries = $this->provider->getSummaries($this->userId);
			$thresholds = $this->provider->getThresholds();
			$top = $this->provider->getTop($summaries, $thresholds);
			$jobs = $this->inTransaction(fn () => $this->handler->createJobs($this->userId, $top));
			$failed = $this->handler->sendRequests($jobs, $summaries, $top, $thresholds);
			if (!$failed->isEmpty())
			{
				$this->inTransaction(fn () => $this->handler->failJobs($failed));
			}

			return new Result();
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Annual summary generation failed.', 'GENERATION_SAVE_FAILED'));
		}
	}

	private function inTransaction(\Closure $action): mixed
	{
		$connection = Application::getConnection();
		$started = false;
		try
		{
			$connection->startTransaction();
			$started = true;
			$result = $action();
			$connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			if ($started)
			{
				$connection->rollbackTransaction();
			}

			throw $exception;
		}
	}
}
