<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

use Bitrix\Tasks\V2\Internal\Entity;

interface UserRepositoryInterface
{
	public function getByIds(array $userIds): Entity\UserCollection;
	public function getActiveByIds(array $userIds): Entity\UserCollection;
	public function getTimeZoneId(int $userId): ?string;
	public function getNamesByIds(array $userIds): array;
	public function getAdmins(): Entity\UserCollection;
	public function isExists(int $userId): bool;
}
