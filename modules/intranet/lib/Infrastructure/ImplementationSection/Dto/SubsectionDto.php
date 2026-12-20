<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class SubsectionDto extends Dto
{
	/** @param list<StepDto> $steps */
	public function __construct(
		public readonly string $code,
		public readonly string $title,
		public readonly bool $disabled,
		public readonly array $steps,
	)
	{
	}
}
