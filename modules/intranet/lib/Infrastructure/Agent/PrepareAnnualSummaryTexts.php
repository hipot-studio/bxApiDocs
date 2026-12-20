<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\Agent;

use Bitrix\Intranet\Public\Command\AnnualSummary\PrepareUserTextChoicesCommand;
use Bitrix\Intranet\Public\Provider\AnnualSummary\GenerationUserProvider;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Update\Stepper;

class PrepareAnnualSummaryTexts extends Stepper
{
	protected static $moduleId = 'intranet';

	public function __construct(private readonly GenerationUserProvider $provider = new GenerationUserProvider())
	{
	}

	public function execute(array &$option): bool
	{
		$userIds = $this->provider->getNextIds((int)($option['lastId'] ?? 0));
		$processed = 0;
		foreach ($userIds as $userId)
		{
			try
			{
				if (!$this->prepare($userId)->isSuccess())
				{
					throw new SystemException('Annual summary preparation could not be persisted.');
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

	protected function prepare(int $userId): Result
	{
		return (new PrepareUserTextChoicesCommand($userId))->run();
	}
}
