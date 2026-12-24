<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Contract;


use Bitrix\AiAssistant\Context\Dto\ContextDataDto;

interface DataProviderInterface
{
	public function getEntityType(): string;

	public function getData(int $userId, string $entityId, array $keys): array;

	public function saveData(int $userId, ContextDataDto $data): bool;

	public function supportsKey(string $key): bool;

	public function getSupportedKeys(): array;

	public function checkUserRights(int $userId, string $entityId, string $dataKey): bool;
}
