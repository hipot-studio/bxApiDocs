<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class StepDto extends Dto
{
	public const STATUS_DISABLED = 'disabled';

	public function __construct(
		public readonly string $code,
		public readonly string $title,
		public readonly string $status,
		public readonly bool $disabled,
		public readonly ?StepActionDto $action,
	)
	{
	}
}
