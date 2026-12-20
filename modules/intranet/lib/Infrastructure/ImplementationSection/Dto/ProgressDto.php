<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class ProgressDto extends Dto
{
	public function __construct(
		public readonly int $completed,
		public readonly int $total,
		public readonly int $percent,
	)
	{
	}
}
