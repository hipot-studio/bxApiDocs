<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Socialnetwork\V2\Infrastructure\Filter\AbstractPresetFilter;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Provider\BaseFilterDataProvider;

/**
 * A socialnetwork V2 list is described by a pair: the filter owns the presets and the shared
 * storage, the provider owns the field descriptors. They are always built together.
 */
final class SonetFilterContext
{
	public function __construct(
		public readonly AbstractPresetFilter $filter,
		public readonly BaseFilterDataProvider $provider,
	)
	{
	}
}
