<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Agent;

use Bitrix\Intranet\Public\Command\AnnualSummary\GenerateUserTextsCommand;
use Bitrix\Intranet\Public\Provider\AnnualSummary\GenerationUserProvider;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Update\Stepper;

class GenerateAnnualSummaryTexts extends Stepper
{
	protected static $moduleId = 'intranet';

	public function __construct(private readonly GenerationUserProvider $provider = new GenerationUserProvider())
	{
	}

	public function execute(array &$option): bool
	{
		$now = $this->getCurrentTime();
		if ($now->format('Y-m-d') > '2026-12-20')
		{
			return self::FINISH_EXECUTION;
		}

		$ignoreTimeWindow = (int)($this->getOuterParams()[0] ?? 0) === 1;
		if (!$ignoreTimeWindow && (int)$now->format('G') >= 6)
		{
			return self::CONTINUE_EXECUTION;
		}

		$userIds = $this->provider->getNextIds((int)($option['lastId'] ?? 0));
		$processed = 0;
		foreach ($userIds as $userId)
		{
			try
			{
				if (!$this->generate($userId)->isSuccess())
				{
					throw new SystemException('Annual summary generation could not be persisted.');
				}
			}
			catch (\Throwable $exception)
			{
				if ($processed > 0)
				{
					return self::CONTINUE_EXECUTION;
				}

				throw $exception;
			}
			$option['lastId'] = $userId;
			$processed++;
		}

		return count($userIds) === 3 ? self::CONTINUE_EXECUTION : self::FINISH_EXECUTION;
	}

	protected function getCurrentTime(): \DateTimeImmutable
	{
		return new \DateTimeImmutable();
	}

	protected function generate(int $userId): Result
	{
		return (new GenerateUserTextsCommand($userId))->run();
	}
}
