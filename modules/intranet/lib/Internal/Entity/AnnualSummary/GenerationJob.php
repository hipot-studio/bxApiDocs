<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\AnnualSummary;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\EntityInterface;

final class GenerationJob implements EntityInterface
{
	public const PENDING = 'PENDING';
	public const ACCEPTED = 'ACCEPTED';
	public const FAILED = 'FAILED';

	public function __construct(
		private readonly int $id,
		private readonly int $userId,
		private readonly string $cardType,
		private string $status,
	)
	{
		if (!in_array($status, [self::PENDING, self::ACCEPTED, self::FAILED], true))
		{
			throw new ArgumentException('Invalid annual summary generation job.');
		}
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getCardType(): string
	{
		return $this->cardType;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function accept(): void
	{
		if ($this->status === self::PENDING)
		{
			$this->status = self::ACCEPTED;
		}
	}

	public function fail(): void
	{
		if ($this->status === self::PENDING)
		{
			$this->status = self::FAILED;
		}
	}
}
