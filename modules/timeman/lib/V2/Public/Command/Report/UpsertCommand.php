<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Command\Report;

use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Timeman\V2\Internal\DI\Container;
use Bitrix\Timeman\V2\Public\Dto\Report\RecordReportType;

class UpsertCommand extends AbstractCommand
{
	/**
	 * @param ?string $baseReportText The marked up text the report text was edited from as plain text.
	 * The untouched lines get their markup back from it; without it the text is saved as sent.
	 */
	public function __construct(
		public readonly int $recordId,
		public readonly int $userId,
		public readonly string $reportText,
		public readonly string $type = RecordReportType::REPORT,
		public readonly bool $scheduleAiReport = true,
		public readonly ?string $baseReportText = null,
	)
	{
	}

	protected function execute(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(UpsertCommandHandler::class);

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
