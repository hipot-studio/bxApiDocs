<?php

namespace Bitrix\HumanResources\Item\HcmLink\Job;

class SettingsData implements \JsonSerializable
{
	public function __construct(
		public ?array $documentIdByEmployeeId = null,
		public ?array $salaryVacationRecovery = null,
		private array $additionalData = [],
	)
	{
	}

	public static function fromArray(array $data): static
	{
		return new self(
			documentIdByEmployeeId: $data['documentIdByEmployeeId'] ?? null,
			salaryVacationRecovery: $data['salaryVacationRecovery'] ?? null,
			additionalData: array_diff_key($data, array_flip(['documentIdByEmployeeId', 'salaryVacationRecovery'])),
		);
	}

	public function toArray(): array
	{
		$data = $this->additionalData;

		if (!empty($this->documentIdByEmployeeId))
		{
			$data['documentIdByEmployeeId'] = $this->documentIdByEmployeeId;
		}
		if ($this->salaryVacationRecovery !== null)
		{
			$data['salaryVacationRecovery'] = $this->salaryVacationRecovery;
		}

		return $data;
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
