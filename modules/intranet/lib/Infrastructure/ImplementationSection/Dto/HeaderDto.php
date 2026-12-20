<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

final class HeaderDto extends Dto
{
	public function __construct(
		public readonly ?string $setupPath,
		public readonly ?int $chatId,
		public readonly ?IntegratorDto $integrator,
		public readonly bool $onboarding,
		public readonly int $progress,
	)
	{
	}
}
