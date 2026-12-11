<?php

namespace Bitrix\BIConnector\Internal\Entity;

use Bitrix\Main\Entity\EntityInterface;
use Bitrix\Main\Type\DateTime;

/**
 * A link of a child table to its parent: a row of the child is visible when the parent row its field points to
 * is visible.
 */
class TableLink implements EntityInterface
{
	private ?int $id = null;

	public function __construct(
		private string $tableCode,
		private string $fieldCode,
		private string $parentTableCode,
		private string $parentFieldCode,
		private int $createdById = 0,
		private int $updatedById = 0,
		private ?DateTime $dateCreate = null,
		private ?DateTime $dateModify = null,
	)
	{
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function setId(?int $id): self
	{
		$this->id = $id;

		return $this;
	}

	public function getTableCode(): string
	{
		return $this->tableCode;
	}

	public function setTableCode(string $tableCode): self
	{
		$this->tableCode = $tableCode;

		return $this;
	}

	public function getFieldCode(): string
	{
		return $this->fieldCode;
	}

	public function setFieldCode(string $fieldCode): self
	{
		$this->fieldCode = $fieldCode;

		return $this;
	}

	public function getParentTableCode(): string
	{
		return $this->parentTableCode;
	}

	public function setParentTableCode(string $parentTableCode): self
	{
		$this->parentTableCode = $parentTableCode;

		return $this;
	}

	public function getParentFieldCode(): string
	{
		return $this->parentFieldCode;
	}

	public function setParentFieldCode(string $parentFieldCode): self
	{
		$this->parentFieldCode = $parentFieldCode;

		return $this;
	}

	public function getCreatedById(): int
	{
		return $this->createdById;
	}

	public function setCreatedById(int $createdById): self
	{
		$this->createdById = $createdById;

		return $this;
	}

	public function getUpdatedById(): int
	{
		return $this->updatedById;
	}

	public function setUpdatedById(int $updatedById): self
	{
		$this->updatedById = $updatedById;

		return $this;
	}

	public function getDateCreate(): ?DateTime
	{
		return $this->dateCreate;
	}

	public function setDateCreate(?DateTime $dateCreate): self
	{
		$this->dateCreate = $dateCreate;

		return $this;
	}

	public function getDateModify(): ?DateTime
	{
		return $this->dateModify;
	}

	public function setDateModify(?DateTime $dateModify): self
	{
		$this->dateModify = $dateModify;

		return $this;
	}

	/**
	 * @return array{
	 *     tableCode: string,
	 *     fieldCode: string,
	 *     parentTableCode: string,
	 *     parentFieldCode: string,
	 *     createdById: int,
	 *     updatedById: int,
	 *     dateCreate: string|null,
	 *     dateModify: string|null,
	 * }
	 */
	public function toArray(): array
	{
		return [
			'tableCode' => $this->tableCode,
			'fieldCode' => $this->fieldCode,
			'parentTableCode' => $this->parentTableCode,
			'parentFieldCode' => $this->parentFieldCode,
			'createdById' => $this->createdById,
			'updatedById' => $this->updatedById,
			'dateCreate' => $this->dateCreate?->format(\DateTimeInterface::ATOM),
			'dateModify' => $this->dateModify?->format(\DateTimeInterface::ATOM),
		];
	}
}
