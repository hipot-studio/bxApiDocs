<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Entity\Directory;

final readonly class DirectoriesSettings
{
	/**
	 * @param DirectoryItem[] $items
	 */
	public function __construct(
		public array $items,
		public ?AssignedDirectory $outcome,
		public ?AssignedDirectory $trash,
		public ?AssignedDirectory $spam,
		public int $maxLevel,
		public ?array $folderManagement = null,
	)
	{
	}

	/**
	 * @param DirectoryItem[] $items
	 * @param array $folderManagement whether and how the folders may be managed
	 */
	public function withFolderManagement(array $items, array $folderManagement): self
	{
		return new self(
			items: $items,
			outcome: $this->outcome,
			trash: $this->trash,
			spam: $this->spam,
			maxLevel: $this->maxLevel,
			folderManagement: $folderManagement,
		);
	}

	/**
	 * @param DirectoryItem[] $items
	 */
	public function withItems(array $items): self
	{
		return new self(
			items: $items,
			outcome: $this->outcome,
			trash: $this->trash,
			spam: $this->spam,
			maxLevel: $this->maxLevel,
			folderManagement: $this->folderManagement,
		);
	}

	public function toArray(): array
	{
		$settings = [
			'items' => array_map(static fn (DirectoryItem $i) => $i->toArray(), $this->items),
			'assignedDirectories' => [
				'outcome' => $this->outcome?->toArray(),
				'trash' => $this->trash?->toArray(),
				'spam' => $this->spam?->toArray(),
			],
			'maxLevel' => $this->maxLevel,
		];

		if ($this->folderManagement !== null)
		{
			$settings['folderManagement'] = $this->folderManagement;
		}

		return $settings;
	}
}
