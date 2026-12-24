<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

enum Preset: string
{
	case MyNotCompleted = 'my_not_completed';
	case MyCompleted = 'my_completed';
	case MyAll = 'my_all';

	public static function fromRequest(?string $id): self
	{
		return self::tryFrom((string)$id) ?? self::MyNotCompleted;
	}
}
