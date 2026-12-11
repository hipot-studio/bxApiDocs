<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Entity\Application;

final readonly class AppLimitAccessData
{
	public function __construct(
		public int $id,
		public ?string $code,
		public ?string $clientId,
		public bool $installed,
		public AppOrigin $origin,
	)
	{
	}
}
