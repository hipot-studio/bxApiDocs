<?php

declare(strict_types=1);

namespace Bitrix\Market\Public\Provider\Params;

use Bitrix\Market\Internal\Enum\InstalledApplicationGroup;

final readonly class InstalledApplicationListParams
{
	public function __construct(
		public bool $limitMode = false,
		public bool $updatesOnly = false,
		public ?string $group = null,
		public int $page = 1,
		public int $pageSize = 20,
	)
	{
		if (
			!in_array($group, [null, ...InstalledApplicationGroup::values()], true)
			|| $page < 1
			|| $pageSize < 1
		)
		{
			throw new \InvalidArgumentException('Invalid installed application list parameters.');
		}
	}
}
