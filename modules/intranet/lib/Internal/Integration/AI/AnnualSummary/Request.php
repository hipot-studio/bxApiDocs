<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\AI\AnnualSummary;

final class Request implements RequestInterface
{
	public function __construct(
		private readonly array $items,
		private readonly string $systemPrompt,
		private readonly string $userPrompt,
		private readonly array $parameters,
		private readonly array $responseSchema,
		private readonly bool $prediction,
	)
	{
	}

	public function getItems(): array
	{
		return $this->items;
	}

	public function getJobIds(): array
	{
		return array_map(static fn (array $item): int => (int)$item['id'], $this->items);
	}

	public function getSystemPrompt(): string
	{
		return $this->systemPrompt;
	}

	public function getUserPrompt(): string
	{
		return $this->userPrompt;
	}

	public function getParameters(): array
	{
		return $this->parameters;
	}

	public function getResponseSchema(): array
	{
		return $this->responseSchema;
	}

	public function isPrediction(): bool
	{
		return $this->prediction;
	}
}
