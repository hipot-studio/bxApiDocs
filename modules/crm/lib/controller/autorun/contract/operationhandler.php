<?php

namespace Bitrix\Crm\Controller\Autorun\Contract;

use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Controller\Autorun\Dto\Progress;
use Bitrix\Crm\Item;
use Bitrix\Main\Result;

interface OperationHandler
{
	public function prepare(int $userId, array $params): PreparedData;

	public function count(PreparedData $data): int;

	/** @return array{items: Item[], hasMore: bool, nextScanId: int} */
	public function fetch(PreparedData $data, Progress $progress, int $limit): array;

	public function process(Item $item, PreparedData $data): Result;

	public function validate(PreparedData $data, int $userId): Result;

	public function sanitizeResponse(PreparedData $data, Progress $progress, string $status): array;
}
