<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access\UnifiedLink;

use Bitrix\Disk\BaseObject;

/**
 * The chain for a user who does not exist: no source gives such a user any access.
 */
final class DeniedAccessCheckHandler extends ChainableAccessCheckHandler
{
	protected function doCheck(BaseObject $baseObject): UnifiedLinkAccessLevel
	{
		return UnifiedLinkAccessLevel::Denied;
	}

	protected function doCheckCollection(array $baseObjects): array
	{
		return [];
	}

	protected function getAccessSource(): UnifiedLinkAccessSource
	{
		return UnifiedLinkAccessSource::ExternalLink;
	}
}
