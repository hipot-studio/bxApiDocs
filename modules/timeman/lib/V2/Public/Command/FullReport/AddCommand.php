<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\FullReport;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Public\Dto\Report\RecordReportType;

class AddCommand extends AbstractCommand
{
	/**
	 * @param ?string $reportText Optional. If empty and autoFillDailyReports=true, report will be built from daily reports.
	 * @param bool $autoFillDailyReports If true, service will append daily reports for the report period.
	 * @param ?int $dateFrom If provided together with dateTo, overrides period from CUserReportFull::GetReportInfo().
	 * @param ?int $dateTo If provided together with dateFrom, overrides period from CUserReportFull::GetReportInfo().
	 * @param ?string $baseReportText The marked up text the report text was edited from as plain text.
	 * The untouched lines get their markup back from it; without it the text is saved as sent.
	 */
	public function __construct(
		#[PositiveNumber]
		public readonly int $userId,
		public readonly ?string $reportText = null,
		public readonly ?string $reportExtended = null,
		public readonly ?string $plansText = null,
		public readonly ?array $tasks = null,
		public readonly ?array $events = null,
		public readonly ?array $files = null,
		public readonly bool $autoFillDailyReports = false,
		public readonly ?int $dateFrom = null,
		public readonly ?int $dateTo = null,
		public readonly string $type = RecordReportType::REPORT,
		public readonly ?string $baseReportText = null,
		private readonly bool $exactPeriod = false,
	)
	{
	}

	public static function forReportPeriod(int $userId, int $dateFrom, int $dateTo): self
	{
		return new self(userId: $userId, dateFrom: $dateFrom, dateTo: $dateTo, exactPeriod: true);
	}

	public function requiresExactPeriod(): bool
	{
		return $this->exactPeriod;
	}

	protected function execute(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(AddCommandHandler::class);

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
