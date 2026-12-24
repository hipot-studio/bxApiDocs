<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Disk;

use Bitrix\Disk\Public\Features\FilesTerminologyFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

final class FilesTerminology
{
	public static function getSectionTitle(): ?string
	{
		return self::getTitle('INTRANET_DISK_SECTION_TITLE_FILES');
	}

	public static function applyToCollaborationMenu(array $items): array
	{
		foreach ($items as $index => $item)
		{
			if ($item['ID'] !== 'menu_files')
			{
				continue;
			}

			$items[$index]['TEXT'] = self::getSectionTitle() ?? $item['TEXT'];
			foreach ($item['ITEMS'] ?? [] as $subItemIndex => $subItem)
			{
				$title = self::getSubmenuItemTitle((string)$subItem['ID']);
				if ($title !== null)
				{
					$items[$index]['ITEMS'][$subItemIndex]['TEXT'] = $title;
				}
			}
		}

		return $items;
	}

	private static function getSubmenuItemTitle(string $itemId): ?string
	{
		$messageId = match ($itemId)
		{
			'menu_my_disk' => 'INTRANET_DISK_SUBMENU_MY_FILES',
			'menu_common_disk', (string)crc32(SITE_DIR . 'docs/shared/') => 'INTRANET_DISK_SUBMENU_COMPANY_FILES',
			default => null,
		};

		return $messageId !== null ? self::getTitle($messageId) : null;
	}

	private static function getTitle(string $messageId): ?string
	{
		if (
			!Loader::includeModule('disk')
			|| !class_exists(FilesTerminologyFlag::class)
			|| !Feature::isEnabled(FilesTerminologyFlag::class)
		)
		{
			return null;
		}

		return Loc::getMessage($messageId) ?: null;
	}
}
