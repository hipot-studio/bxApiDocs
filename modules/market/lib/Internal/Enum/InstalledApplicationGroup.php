<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Enum;

enum InstalledApplicationGroup: string
{
	case Main = 'main';
	case Immune = 'immune';

	/** @return list<string> */
	public static function values(): array
	{
		return array_column(self::cases(), 'value');
	}
}
