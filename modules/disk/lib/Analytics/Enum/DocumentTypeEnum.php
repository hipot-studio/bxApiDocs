<?php
declare(strict_types=1);

namespace Bitrix\Disk\Analytics\Enum;

enum DocumentTypeEnum: string
{
	case Doc = 'doc';
	case Sheet = 'sheet';
	case Pres = 'pres';

	public static function getByExtension(string $extension): ?DocumentTypeEnum
	{
		foreach (self::cases() as $documentType)
		{
			if (\in_array($extension, $documentType->getExtensions(), true))
			{
				return $documentType;
			}
		}

		return null;
	}

	/**
	 * @return string[]
	 */
	public function getExtensions(): array
	{
		return match ($this)
		{
			DocumentTypeEnum::Doc => ['doc', 'docm', 'docx', 'dotm', 'dotx', 'rtf'],
			DocumentTypeEnum::Sheet => ['xls', 'xlam', 'xlsb', 'xlsm', 'xlsx', 'xltm', 'xltx'],
			DocumentTypeEnum::Pres => ['ppt', 'potm', 'potx', 'ppam', 'ppsm', 'ppsx', 'pptm', 'pptx'],
		};
	}
}
