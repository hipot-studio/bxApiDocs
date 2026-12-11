<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;
use Bitrix\Tasks\V2\Internal\Entity;

interface CheckListRepositoryInterface
{
	public function getByEntities(array $entityIds, Entity\CheckList\Type $type): Entity\CheckList;

	public function getByEntity(int $entityId, Entity\CheckList\Type $type): Entity\CheckList;

	public function getIdsByEntity(int $entityId, Entity\CheckList\Type $type): array;

	public function filterExistingIds(array $ids, Entity\CheckList\Type $type): array;

	public function getAttachmentIdsByEntity(int $entityId, Entity\CheckList\Type $type): array;

	public function getAttachmentEntityMapByEntity(int $entityId, Entity\CheckList\Type $type): array;

	public function getTasksCompletedItemsExistenceMap(array $taskIds): array;
}
