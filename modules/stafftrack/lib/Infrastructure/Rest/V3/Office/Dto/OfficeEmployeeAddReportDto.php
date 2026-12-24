<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;

final class OfficeEmployeeAddReportDto extends Dto
{
	public int $assigned;
	public array $moved;
	public array $rejected;

	public static function fromReport(array $report): self
	{
		$dto = new self();
		$dto->assigned = (int)$report['assigned'];
		$dto->moved = array_map(
			static fn (array $move): array => [
				'fromOfficeId' => (int)$move['fromOfficeId'],
				'count' => (int)$move['count'],
			],
			array_values($report['moved']),
		);
		$dto->rejected = array_map(
			static fn (array $rejection): array => [
				'userId' => (int)$rejection['userId'],
				'code' => (string)$rejection['code'],
			],
			array_values($report['rejected']),
		);

		return $dto;
	}
}
