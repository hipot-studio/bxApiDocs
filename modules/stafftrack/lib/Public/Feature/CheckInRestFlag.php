<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\StaffTrack\Internal\Integration\Rest\RestSchemaCache;

final class CheckInRestFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}

	protected function onEnable(): void
	{
		parent::onEnable();
		RestSchemaCache::clean();
	}

	protected function onDisable(): void
	{
		parent::onDisable();
		RestSchemaCache::clean();
	}
}
