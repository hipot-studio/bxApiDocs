<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\Catalog;

final class AppFilter
{
	public function __construct(
		public readonly array $catalogItemIds = [],
		public readonly bool $requiresExternalApi = false,
	) {}
}
