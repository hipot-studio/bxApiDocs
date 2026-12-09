<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Entity\Catalog;

use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\Type\DateTime;

final class ExternalToken implements EntityInterface
{
	private string $lastChars = '';
	private int $savedBy = 0;
	private ?DateTime $savedAt = null;

	public function __construct(
		private readonly int $userId,
		private readonly int $catalogItemId,
		private readonly string $token,
		private readonly int $keyVersion = 1,
		private ?int $id = null,
	)
	{
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setId(int $id): self
	{
		$this->id = $id;

		return $this;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getCatalogItemId(): int
	{
		return $this->catalogItemId;
	}

	public function getToken(): string
	{
		return $this->token;
	}

	public function getKeyVersion(): int
	{
		return $this->keyVersion;
	}

	public function getLastChars(): string
	{
		return $this->lastChars;
	}

	public function setLastChars(string $lastChars): self
	{
		$this->lastChars = $lastChars;

		return $this;
	}

	public function getSavedBy(): int
	{
		return $this->savedBy;
	}

	public function setSavedBy(int $savedBy): self
	{
		$this->savedBy = $savedBy;

		return $this;
	}

	public function getSavedAt(): ?DateTime
	{
		return $this->savedAt;
	}

	public function setSavedAt(DateTime $savedAt): self
	{
		$this->savedAt = $savedAt;

		return $this;
	}
}
