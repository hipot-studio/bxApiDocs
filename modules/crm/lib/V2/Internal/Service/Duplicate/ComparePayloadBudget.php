<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

final class ComparePayloadBudget
{
	public function __construct(
		private int $values = 10000,
		private int $bytes = 4194304,
	)
	{
	}

	public function check(int $values, int $bytes): void
	{
		if ($values > $this->values || $bytes > $this->bytes)
		{
			throw new CompareLimitExceededException();
		}
	}

	public function consume(int $values, int $bytes): void
	{
		$this->check($values, $bytes);
		$this->values -= $values;
		$this->bytes -= $bytes;
	}

	public function remainingValues(): int
	{
		return $this->values;
	}

	public function remainingBytes(): int
	{
		return $this->bytes;
	}
}
