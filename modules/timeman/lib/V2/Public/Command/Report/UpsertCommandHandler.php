<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\Report;

use Bitrix\Main\Result;
use Bitrix\Timeman\V2\Internal\Service\ReportService;
use Bitrix\Timeman\V2\Internal\Service\ReportText\ReportTextMarkupMerger;

class UpsertCommandHandler
{
	public function __construct(
		private readonly ReportService $service,
		private readonly ReportTextMarkupMerger $merger,
	)
	{
	}

	public function __invoke(UpsertCommand $command): Result
	{
		$reportText = $command->baseReportText === null
			? $command->reportText
			: $this->merger->merge($command->baseReportText, $command->reportText)
		;

		return $this->service->saveRecordReport(
			$command->recordId,
			$command->userId,
			$reportText,
			$command->type,
			$command->scheduleAiReport,
		);
	}
}
