<?php

namespace Bitrix\UI\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Loader;

/**
 * @deprecated The rich_text user field type is always available; nothing in the product checks this flag anymore.
 * Kept for one release so that older crm builds, which check class_exists() of this flag, keep offering the type.
 */
class RichTextUserFieldFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}

	public function getRequirements(): array
	{
		return [
			static fn (): bool => Loader::includeModule('ui'),
		];
	}
}
