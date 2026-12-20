<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\AnnualSummary;

use Bitrix\Intranet\Internal\Entity\AnnualSummary\GenerationJob;
use Bitrix\Intranet\Internal\Repository\AnnualSummaryGenerationJobRepository;

final class FailGenerationJobsCommandHandler
{
	public function __invoke(FailGenerationJobsCommand $command): void
	{
		$repository = new AnnualSummaryGenerationJobRepository();
		foreach ($command->jobs as $job)
		{
			if ($job->getStatus() === GenerationJob::PENDING)
			{
				$workingJob = clone $job;
				$workingJob->fail();
				$repository->save($workingJob);
			}
		}
	}
}
