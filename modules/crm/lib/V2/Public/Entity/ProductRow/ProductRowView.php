<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Entity\ProductRow;

use Bitrix\Main\Entity\EntityInterface;

final readonly class ProductRowView implements EntityInterface
{
	public function __construct(
		private int $id,
		private int $ownerId,
		private int $ownerTypeId,
		private ?int $productId,
		private ?string $productName,
		private float $price,
		private float $quantity,
		private ?int $discountTypeId,
		private ?float $discountRate,
		private float $discountSum,
		private ?float $taxRate,
		private ?bool $taxIncluded,
		private ?int $measureCode,
		private ?string $measureName,
		private int $sort,
		private ?int $productTypeId,
	)
	{
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getOwnerId(): int
	{
		return $this->ownerId;
	}

	public function getOwnerTypeId(): int
	{
		return $this->ownerTypeId;
	}

	public function getProductId(): ?int
	{
		return $this->productId;
	}

	public function getProductName(): ?string
	{
		return $this->productName;
	}

	public function getPrice(): float
	{
		return $this->price;
	}

	public function getQuantity(): float
	{
		return $this->quantity;
	}

	public function getDiscountTypeId(): ?int
	{
		return $this->discountTypeId;
	}

	public function getDiscountRate(): ?float
	{
		return $this->discountRate;
	}

	public function getDiscountSum(): float
	{
		return $this->discountSum;
	}

	public function getTaxRate(): ?float
	{
		return $this->taxRate;
	}

	public function getTaxIncluded(): ?bool
	{
		return $this->taxIncluded;
	}

	public function getMeasureCode(): ?int
	{
		return $this->measureCode;
	}

	public function getMeasureName(): ?string
	{
		return $this->measureName;
	}

	public function getSort(): int
	{
		return $this->sort;
	}

	public function getProductTypeId(): ?int
	{
		return $this->productTypeId;
	}
}
