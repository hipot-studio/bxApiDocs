<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\FullReport;

use Bitrix\Main\Result;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Internal\Entity\FullReport\FullReportForm;
use Bitrix\Timeman\V2\Internal\Service\FullReportService;
use Bitrix\Timeman\V2\Internal\Service\ReportText\ReportTextMarkupMerger;

class UpdateCommandHandler
{
	public function __construct(
		private readonly FullReportService $service,
		private readonly ?ReportTextMarkupMerger $merger = null,
	)
	{
	}

	public function __invoke(UpdateCommand $command): Result
	{
		$reportText = $command->reportText;
		if ($reportText !== null && $command->baseReportText !== null)
		{
			$merger = $this->merger ?? Container::getInstance()->getReportTextMarkupMerger();
			$reportText = $merger->merge($command->baseReportText, $reportText);
		}

		$reportForm = new FullReportForm(
			reportId: $command->reportId,
			reportText: $reportText,
			reportExtended: $command->reportExtended,
			type: $command->type,
			plansText: $command->plansText,
			tasks: $command->tasks,
			events: $command->events,
			files: $command->files,
			dateFrom: $command->dateFrom,
			dateTo: $command->dateTo,
			mark: $command->mark,
		);

		return $this->service->update($reportForm);
	}
}
