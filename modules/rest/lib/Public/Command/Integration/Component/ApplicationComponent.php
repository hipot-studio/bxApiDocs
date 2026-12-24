<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration\Component;

final class ApplicationComponent implements IntegrationComponent
{
	public function __construct(
		public readonly string $url = '',
		public readonly ?string $installUrl = null,
		public readonly ?string $completionMode = null,
		public readonly bool $mobile = false,
		public readonly array $menuNames = [],
		public readonly bool $skipInstallEvent = false,
		public readonly array $placements = [],
		public readonly bool $isWidget = false,
		public readonly bool $isPersonal = false,
	)
	{
	}
}
