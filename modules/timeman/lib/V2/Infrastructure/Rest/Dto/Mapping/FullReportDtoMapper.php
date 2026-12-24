<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\FullReportDto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\FullReport\ListRequest;
use Bitrix\Timeman\V2\Public\Dto\FullReport\FullReport;
use Bitrix\Timeman\V2\Public\Dto\FullReport\FullReportCollection;
use Bitrix\Timeman\V2\Public\Dto\Report\RecordReportType;

final class FullReportDtoMapper
{
	private const GENERATED_BY = [
		RecordReportType::AI_REPORT => 'ai',
		RecordReportType::ROBOT_REPORT => 'robot',
	];

	public function mapCollection(FullReportCollection $reports, ?ListRequest $request = null): DtoCollection
	{
		$result = new DtoCollection(FullReportDto::class);

		foreach ($reports as $report)
		{
			if (!$report instanceof FullReport)
			{
				continue;
			}

			$result->add($this->mapOne($report, $request));
		}

		return $result;
	}

	private function mapOne(FullReport $report, ?ListRequest $request): FullReportDto
	{
		$dto = new FullReportDto();
		$select = $request?->select;
		// The relation of comments joins them to the report by its id, so the id comes with the relation
		$requestedFields = array_flip(array_merge($select?->getList() ?? [], $select?->getRelationFields() ?? []));
		$isAllFieldsRequested = ($requestedFields === []);
		$isRequested = static fn(string $field): bool => $isAllFieldsRequested || isset($requestedFields[$field]);

		if ($isRequested('id'))
		{
			$dto->id = $report->id;
		}

		if ($isRequested('userId'))
		{
			$dto->userId = $report->userId;
		}

		if ($isRequested('periodType'))
		{
			$dto->periodType = $report->reportType?->value;
		}

		if ($isRequested('dateFrom'))
		{
			$dto->dateFrom = $this->mapDateTimeOrNull($report->dateFrom);
		}

		if ($isRequested('dateTo'))
		{
			$dto->dateTo = $this->mapDateTimeOrNull($report->dateTo);
		}

		if ($isRequested('text'))
		{
			$dto->text = $report->report;
		}

		if ($isRequested('textPlain'))
		{
			$dto->textPlain = $report->getPlainText();
		}

		if ($isRequested('generatedText'))
		{
			$dto->generatedText = $report->reportExtended;
		}

		if ($isRequested('generatedBy'))
		{
			$dto->generatedBy = self::GENERATED_BY[(string)$report->type] ?? null;
		}

		if ($isRequested('plans'))
		{
			$dto->plans = $report->plans;
		}

		$assessment = $report->getAssessment();

		if ($isRequested('assessment'))
		{
			$dto->assessment = $assessment;
		}

		if ($isRequested('assessedBy'))
		{
			$dto->assessedBy = $assessment->hasAssessor() && $report->approver > 0 ? $report->approver : null;
		}

		if ($isRequested('assessedAt'))
		{
			$dto->assessedAt = $assessment->hasAssessor() ? $this->mapDateTimeOrNull($report->approveDate) : null;
		}

		return $dto;
	}

	private function mapDateTimeOrNull(?int $timestamp): ?DateTime
	{
		return $timestamp === null ? null : DateTime::createFromTimestamp($timestamp);
	}
}
