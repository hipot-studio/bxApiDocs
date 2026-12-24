<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Main\Loader;
use Bitrix\Main\Text\Emoji;
use Bitrix\Socialnetwork\WorkgroupTable;
use Throwable;

final class AuditGroupNameResolver
{
	/**
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	public function resolve(array $ids): array
	{
		try
		{
			if ($ids === [] || !Loader::includeModule('socialnetwork'))
			{
				return [];
			}

			$rows = WorkgroupTable::query()->setSelect(['ID', 'NAME'])->whereIn('ID', $ids)->fetchAll();

			return array_filter(
				array_map(Emoji::decode(...), array_column($rows, 'NAME', 'ID')),
				static fn(string $name): bool => trim($name) !== '',
			);
		}
		catch (Throwable)
		{
			return [];
		}
	}
}
