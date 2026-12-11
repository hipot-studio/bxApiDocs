<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

use Bitrix\Booking\Entity\Favorites\Favorites;

interface FavoritesRepositoryInterface
{
	public function getList(int $managerId): Favorites;

	/**
	 * @param int[]|null $resourceIds narrows the answer down to these ids; null asks about all of them
	 * @return int[] resource ids visible to the manager
	 */
	public function getVisibleResourceIds(int $managerId, array|null $resourceIds = null): array;

	public function addPrimary(int $managerId, array $resourceIds): void;
	public function addSecondary(int $managerId, array $resourceIds): void;
	public function removeSecondary(int $managerId, array $resourcesIds): void;
	public function removePrimary(int $managerId, array $resourcesIds): void;
	public function filterSecondary(array $resourceIds, array $primaryResourceIds): array;
	public function pushPrimary(array $resourceIds): void;
}
