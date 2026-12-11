<?php

namespace Bitrix\Crm\Preview;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacySurfaceGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\Multifield\MultifieldAvailability;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;

/**
 * The system fields of a record closed to the one who sees the preview of a link to it (a post or a comment of the
 * feed with a link `/crm/<type>/show/<id>/`). The preview is built for every viewer of the post, so the viewer is the
 * current user, and the pipeline of the record decides.
 *
 * The values are emptied right after the record is read, before the preview derives anything of them (an image of a
 * photo, the name of a type, a link to a deal): the keys stay for the template, the values are gone.
 */
final class SystemFieldCut
{
	/**
	 * The row of a legacy query of the record with the values of the closed fields emptied. A record not found
	 * (the `false` of a fetch) is returned as it is.
	 *
	 * @param array<string, mixed>|false $row
	 * @return array<string, mixed>|false
	 */
	public static function row(int $entityTypeId, mixed $row): mixed
	{
		if (!is_array($row) || !EntityType::isValid($entityTypeId))
		{
			return $row;
		}

		$closedKeys = (new LegacySurfaceGuard())->closedRowKeys(
			EntityType::fromId($entityTypeId),
			self::categoryIdsOf($entityTypeId, $row),
			self::viewerId(),
		);
		foreach (array_keys(array_intersect_key($row, $closedKeys)) as $key)
		{
			$row[$key] = null;
		}

		return $row;
	}

	/**
	 * The rows of `b_crm_field_multi` of the record without the types closed to the viewer.
	 *
	 * @param array<string, mixed>|false $row the row of the record itself, for its pipeline
	 * @param array<int|string, array> $multifieldRows
	 * @return array<int|string, array>
	 */
	public static function multifieldRows(int $entityTypeId, mixed $row, array $multifieldRows): array
	{
		if ($multifieldRows === [] || !EntityType::isValid($entityTypeId))
		{
			return $multifieldRows;
		}

		$categoryIds = self::categoryIdsOf($entityTypeId, is_array($row) ? $row : []);

		return ServiceLocator::getInstance()
			->get(MultifieldAvailability::class)
			->filterRows($multifieldRows, EntityType::fromId($entityTypeId), $categoryIds[0] ?? null, self::viewerId())
		;
	}

	/** @return int[]|null the pipeline of the record; null for an entity type without pipelines */
	private static function categoryIdsOf(int $entityTypeId, array $row): ?array
	{
		$isCategoriesSupported = Container::getInstance()->getFactory($entityTypeId)?->isCategoriesSupported();
		if (!$isCategoriesSupported)
		{
			return null;
		}

		if (isset($row['CATEGORY_ID']) && is_numeric($row['CATEGORY_ID']))
		{
			return [(int)$row['CATEGORY_ID']];
		}

		$id = (int)($row['ID'] ?? 0);
		$categoryId = $id > 0 ? Container::getInstance()->getFactory($entityTypeId)?->getItemCategoryId($id) : null;

		return $categoryId === null ? null : [$categoryId];
	}

	private static function viewerId(): int
	{
		return Container::getInstance()->getContext()->getUserId();
	}
}
