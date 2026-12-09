<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AnnualSummary\Cowork;

final class CoworkSummaryOutcome
{
	private function __construct(
		private readonly bool $hasData,
		private readonly array $users,
	)
	{
	}

	public static function data(array $users): self
	{
		return new self(true, $users);
	}

	public static function empty(): self
	{
		return new self(false, []);
	}

	public function hasData(): bool
	{
		return $this->hasData;
	}

	public function getUsers(): array
	{
		return $this->users;
	}
}
