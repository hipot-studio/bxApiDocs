<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class StepActionDto extends Dto
{
	public function __construct(
		public readonly string $type,
		public readonly ?string $url = null,
		public readonly ?string $code = null,
	)
	{
	}

	public function jsonSerialize(): array
	{
		return array_filter(parent::jsonSerialize(), static fn(?string $value) => $value !== null);
	}
}
