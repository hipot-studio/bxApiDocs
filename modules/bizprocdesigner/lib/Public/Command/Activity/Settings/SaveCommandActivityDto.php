<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Public\Command\Activity\Settings;

class SaveCommandActivityDto
{
	/**
	 * @param bool $isHostActivated The node the activity is saved within is switched on; validation errors
	 *     of a switched-off node do not block the save.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $name,
		public readonly array $properties,
		public readonly string $title = '',
		public readonly string $editorComment = '',
		public readonly bool $isActivated = true,
		public readonly bool $isHostActivated = true,
	)
	{}
}
