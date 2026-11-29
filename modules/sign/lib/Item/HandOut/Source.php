<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Contract;

final class Source implements Contract\Item
{
	/**
	 * @param array<string, mixed> $snapshot
	 */
	public function __construct(
		public int $handOutId,
		public int $sourceDocumentId,
		public int $position,
		public array $snapshot,
		public ?int $templateId = null,
		public ?int $serviceDocumentId = null,
		public ?int $id = null,
	)
	{
	}

	public function getId(): int
	{
		return $this->id ?? 0;
	}

	public function isDocumentSnapshot(): bool
	{
		return !array_key_exists('kind', $this->snapshot) || $this->snapshot['kind'] === 'document';
	}

	public function isTemplateFilling(): bool
	{
		return ($this->snapshot['kind'] ?? null) === 'template-filling';
	}
}
