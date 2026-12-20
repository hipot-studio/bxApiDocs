<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\AnnualSummary;

interface RequestInterface
{
	public function getItems(): array;

	public function getJobIds(): array;

	public function getSystemPrompt(): string;

	public function getUserPrompt(): string;

	public function getParameters(): array;

	public function getResponseSchema(): array;

	public function isPrediction(): bool;
}
