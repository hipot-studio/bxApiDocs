<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

final class ProductionValues
{
	public function __construct(
		public readonly string $state,
		public readonly ?string $reason = null,
		public readonly ?array $snapshot = null,
		public readonly ?array $patch = null,
		public readonly array $omitted = ['returnFields' => [], 'documentFields' => [], 'totalCount' => 0],
	)
	{
	}

	public function toArray(): array
	{
		return [
			'state' => $this->state,
			'reason' => $this->reason,
			'snapshot' => $this->snapshot,
			'patch' => $this->patch,
			'omitted' => $this->omitted,
		];
	}
}
