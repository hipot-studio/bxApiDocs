<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\AnnualSummary;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\EntityInterface;

final class TextChoice implements EntityInterface
{
	private ?int $id = null;

	public function __construct(
		private readonly int $userId,
		private readonly string $cardType,
		private readonly string $variantCode,
	)
	{
		if ($userId <= 0 || $userId > 2147483647
			|| !preg_match('/^[a-z][a-z0-9._]{0,63}$/D', $cardType)
			|| !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $variantCode))
		{
			throw new ArgumentException('Annual summary text choice is invalid.');
		}
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setId(int $id): self
	{
		if ($id <= 0)
		{
			throw new ArgumentException('Annual summary text choice ID is invalid.');
		}
		$this->id = $id;

		return $this;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getCardType(): string
	{
		return $this->cardType;
	}

	public function getVariantCode(): string
	{
		return $this->variantCode;
	}
}
