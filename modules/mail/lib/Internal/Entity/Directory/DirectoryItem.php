<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Entity\Directory;

final readonly class DirectoryItem
{
	/**
	 * @param DirectoryItem[] $children
	 */
	public function __construct(
		public int $id,
		public string $dirMd5,
		public string $name,
		public string $formattedName,
		public string $path,
		public int $level,
		public bool $isSync,
		public bool $isDisabled,
		public bool $isContainer,
		public bool $hasChild,
		public string $type,
		public array $children,
		public ?array $management = null,
	)
	{
	}

	/**
	 * @param DirectoryItem[] $children
	 * @param array|null $management what the folder tells a client that manages the folders of a Mail24 mailbox
	 */
	public function withManagement(array $children, ?array $management): self
	{
		return new self(
			id: $this->id,
			dirMd5: $this->dirMd5,
			name: $this->name,
			formattedName: $this->formattedName,
			path: $this->path,
			level: $this->level,
			isSync: $this->isSync,
			isDisabled: $this->isDisabled,
			isContainer: $this->isContainer,
			hasChild: $this->hasChild,
			type: $this->type,
			children: $children,
			management: $management,
		);
	}

	/**
	 * @param DirectoryItem[] $children
	 * @param int|null $level the level the folder is shown at, its own when not given
	 */
	public function withChildren(array $children, ?int $level = null): self
	{
		return new self(
			id: $this->id,
			dirMd5: $this->dirMd5,
			name: $this->name,
			formattedName: $this->formattedName,
			path: $this->path,
			level: $level ?? $this->level,
			isSync: $this->isSync,
			isDisabled: $this->isDisabled,
			isContainer: $this->isContainer,
			hasChild: $this->hasChild,
			type: $this->type,
			children: $children,
			management: $this->management,
		);
	}

	public function toArray(): array
	{
		$item = [
			'id' => $this->id,
			'dirMd5' => $this->dirMd5,
			'name' => $this->name,
			'formattedName' => $this->formattedName,
			'path' => $this->path,
			'level' => $this->level,
			'isSync' => $this->isSync,
			'isDisabled' => $this->isDisabled,
			'isContainer' => $this->isContainer,
			'hasChild' => $this->hasChild,
			'type' => $this->type,
			'children' => array_map(static fn (self $child) => $child->toArray(), $this->children),
		];

		if ($this->management !== null)
		{
			$item['management'] = $this->management;
		}

		return $item;
	}
}
