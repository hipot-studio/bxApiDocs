<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

final class LiftedDenialDto
{
	public function __construct(
		public readonly AdmissionCheck $deniedBy,
		public readonly string $reason,
		public readonly ?string $module,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'deniedBy' => $this->deniedBy->value,
			'reason' => $this->reason,
			'module' => $this->module,
		];
	}
}
