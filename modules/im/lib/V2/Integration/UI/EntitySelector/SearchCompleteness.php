<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\UI\EntitySelector;

interface SearchCompleteness
{
	public function isComplete(): bool;

	public function resetSearchCompleteness(): void;

	public function isPreparedQuerySearchable(string $query): bool;
}
