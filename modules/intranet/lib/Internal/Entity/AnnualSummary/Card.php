<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\AnnualSummary;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Entity\EntityInterface;

class Card implements EntityInterface
{
	private const MAX_ID = 2147483647;

	private ?int $id = null;
	private readonly ?int $userId;
	private readonly string $type;
	private ?string $title;
	private ?string $statistic = null;
	private ?string $description;
	private ?string $theme = null;
	private readonly string $illustration;

	public function __construct(
		int|string|null $type = null,
		?string $title = null,
		?string $description = null,
		?string $illustration = null,
		private readonly ?string $subtitle = null,
		private readonly ?string $bestMonthDescription = null,
		?int $userId = null,
		?string $cardType = null,
	)
	{
		if ($userId !== null || is_int($type))
		{
			$userId ??= $type;
			$cardType ??= $title;
			$this->assertId($userId, 'userId');
			if ($cardType === null || trim($cardType) === '' || mb_strlen($cardType, 'UTF-8') > 64)
			{
				throw new ArgumentException('Annual summary card type is invalid.', 'cardType');
			}

			$this->userId = $userId;
			$this->type = $cardType;
			$this->title = null;
			$this->description = null;
			$this->illustration = '';
		}
		else
		{
			if ($type === null || $title === null || $description === null || $illustration === null)
			{
				throw new ArgumentException('Annual summary presentation card fields are required.');
			}

			$this->userId = null;
			$this->type = $type;
			$this->title = $title;
			$this->description = $description;
			$this->illustration = $illustration;
		}
	}

	public function getId(): int|string|null
	{
		return $this->userId === null ? $this->type : $this->id;
	}

	public function setId(int $id): self
	{
		$this->getUserId();
		$this->assertId($id, 'id');
		$this->id = $id;

		return $this;
	}

	public function getUserId(): int
	{
		if ($this->userId === null)
		{
			throw new ArgumentException('Annual summary presentation card has no storage user ID.');
		}

		return $this->userId;
	}

	public function getCardType(): string
	{
		return $this->type;
	}

	public function getType(): string
	{
		return $this->type;
	}

	public function getTitle(): ?string
	{
		return $this->title;
	}

	public function setTitle(?string $title): self
	{
		$this->title = $title;

		return $this;
	}

	public function getStatistic(): ?string
	{
		return $this->statistic;
	}

	public function setStatistic(?string $statistic): self
	{
		$this->statistic = $statistic;

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$this->description = $description;

		return $this;
	}

	public function getTheme(): ?string
	{
		return $this->theme;
	}

	public function setTheme(?string $theme): self
	{
		$this->theme = $theme;

		return $this;
	}

	public function getIllustration(): string
	{
		return $this->illustration;
	}

	public function getSubtitle(): ?string
	{
		return $this->subtitle;
	}

	public function getBestMonthDescription(): ?string
	{
		return $this->bestMonthDescription;
	}

	public function toArray(): array
	{
		return [
			'type' => $this->type,
			'title' => $this->title,
			'description' => $this->description,
			'illustration' => $this->illustration,
			'subtitle' => $this->subtitle,
			'bestMonthDescription' => $this->bestMonthDescription,
		];
	}

	private function assertId(int $id, string $parameter): void
	{
		if ($id < 1 || $id > self::MAX_ID)
		{
			throw new ArgumentException('Annual summary card ID is outside the storage range.', $parameter);
		}
	}
}
