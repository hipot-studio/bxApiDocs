<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

final class RefreshPayloadBudget
{
	public function __construct(
		private int $remainingValues = 10000,
		private int $remainingBytes = 4194304,
	)
	{
	}

	public function check(int $values, int $bytes): void
	{
		if ($values > $this->remainingValues || $bytes > $this->remainingBytes)
		{
			throw new ResultRefreshLimitExceededException();
		}
	}

	public function consume(int $values, int $bytes): void
	{
		$this->check($values, $bytes);
		$this->remainingValues -= $values;
		$this->remainingBytes -= $bytes;
	}

	public function remainingValues(): int
	{
		return $this->remainingValues;
	}

	public function remainingBytes(): int
	{
		return $this->remainingBytes;
	}
}
