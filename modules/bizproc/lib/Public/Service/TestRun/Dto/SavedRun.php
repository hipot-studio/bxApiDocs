<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

final class SavedRun
{
	/**
	 * @param array $values Values of the node outputs as they came to start.
	 * @param array $document `{source?, documentId}` | `{source?, fields}` | `[]`, as the `document` of the controller.
	 */
	public function __construct(
		public readonly string $blockId,
		public readonly array $values,
		public readonly array $document,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'blockId' => $this->blockId,
			'values' => $this->values,
			'document' => $this->document,
		];
	}

	public static function fromArray(array $data): ?self
	{
		$blockId = $data['blockId'] ?? null;
		$values = $data['values'] ?? null;
		$document = $data['document'] ?? [];

		if (!is_string($blockId) || $blockId === '' || !is_array($values) || !is_array($document))
		{
			return null;
		}

		return new self($blockId, $values, $document);
	}
}
