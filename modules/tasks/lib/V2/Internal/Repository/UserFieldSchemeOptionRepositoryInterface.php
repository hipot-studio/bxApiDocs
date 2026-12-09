<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Repository;

interface UserFieldSchemeOptionRepositoryInterface
{
	public function get(string $optionName, int $userId): mixed;
}
