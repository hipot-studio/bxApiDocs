<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Entities;

use Bitrix\Main\Entity\EntityInterface;

final class InstalledApplication implements EntityInterface
{
	public function __construct(private readonly array $row)
	{
	}

	public function getId(): int
	{
		return (int)$this->row['ID'];
	}

	public function getOriginalCode(): string
	{
		return (string)$this->row['CODE'];
	}

	public function toLegacyArray(): array
	{
		return $this->row;
	}
}
