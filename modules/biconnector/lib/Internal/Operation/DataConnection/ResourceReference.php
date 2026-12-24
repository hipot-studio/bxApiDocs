<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

final readonly class ResourceReference
{
	public function __construct(
		public string $kind,
		public ?int $sourceId = null,
		public ?int $datasetId = null,
		public ?string $fileReference = null,
		public ?array $csv = null,
	)
	{
		$file = $fileReference !== null || $csv !== null;
		if (
			!($kind === 'external' && $sourceId > 0 && $datasetId === null && !$file)
			&& !($kind === 'dataset' && $datasetId > 0 && $sourceId === null && !$file)
			&& !($kind === 'file' && $fileReference !== null && $fileReference !== ''
				&& $sourceId === null && $datasetId === null)
		)
		{
			throw new \InvalidArgumentException('A source, an applied dataset or a Disk file is required.');
		}
	}

	public static function fromArray(array $reference): self
	{
		return new self(
			$reference['kind'],
			sourceId: $reference['sourceId'] ?? null,
			datasetId: $reference['datasetId'] ?? null,
			fileReference: $reference['fileReference'] ?? null,
			csv: $reference['csv'] ?? null,
		);
	}

	public function toArray(): array
	{
		return match ($this->kind) {
			'external' => ['kind' => 'external', 'sourceId' => $this->sourceId],
			'dataset' => ['kind' => 'dataset', 'datasetId' => $this->datasetId],
			default => ['kind' => 'file', 'fileReference' => $this->fileReference]
				+ ($this->csv !== null ? ['csv' => $this->csv] : []),
		};
	}
}
