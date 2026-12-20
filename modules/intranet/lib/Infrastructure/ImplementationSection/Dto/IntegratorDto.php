<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class IntegratorDto extends Dto
{
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly ?string $logo,
	)
	{
	}
}
