<?php

declare(strict_types=1);

namespace Bitrix\Disk\Search;

use Bitrix\Disk\Internals\ObjectTable;

final class StorageFileFinderOptions
{
	private int $limit;
	private int $offset;

	/**
	 * @param list<int>|null $typeFileValues Stored TypeFile values; null or [] means no filter.
	 */
	public function __construct(
		int $limit,
		int $offset = 0,
		private readonly array $objectTypes = [ObjectTable::TYPE_FILE],
		private readonly ?int $storageId = null,
		private readonly ?int $folderId = null,
		private readonly ?array $proxyTypes = null,
		private readonly ?string $folderExcludedProxyType = null,
		private readonly array $additionalFilter = [],
		private readonly ?array $typeFileValues = null,
		private readonly bool $canReadSubtree = false,
	)
	{
		$this->limit = max(1, $limit);
		$this->offset = max(0, $offset);
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function getOffset(): int
	{
		return $this->offset;
	}

	public function getObjectTypes(): array
	{
		return $this->objectTypes;
	}

	public function getStorageId(): ?int
	{
		return $this->storageId;
	}

	public function getFolderId(): ?int
	{
		return $this->folderId;
	}

	public function getProxyTypes(): ?array
	{
		return $this->proxyTypes;
	}

	public function getFolderExcludedProxyType(): ?string
	{
		return $this->folderExcludedProxyType;
	}

	public function getAdditionalFilter(): array
	{
		return $this->additionalFilter;
	}

	/**
	 * @return list<int>|null Stored TypeFile values; null or [] means no filter.
	 */
	public function getTypeFileValues(): ?array
	{
		return $this->typeFileValues;
	}

	public function canReadSubtree(): bool
	{
		return $this->canReadSubtree;
	}
}
