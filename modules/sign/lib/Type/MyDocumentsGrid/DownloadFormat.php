<?php

namespace Bitrix\Sign\Type\MyDocumentsGrid;

use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\ValuesTrait;

enum DownloadFormat: string
{
	use ValuesTrait;

	case PRINT_VERSION = 'print';
	case SIGNED = 'signed';

	public function toEntityFileCode(): int
	{
		return match ($this)
		{
			self::PRINT_VERSION => EntityFileCode::PRINT_VERSION,
			self::SIGNED => EntityFileCode::SIGNED,
		};
	}
}
