<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\RunDiagnostics\Dto;

/**
 * A production run of a template as the diagnostics on the scheme lists it: who started it, on which document,
 * and the status of the process.
 *
 * The status: running, completed, failed (the run is over on a fault of an activity in its journal; without the journal
 * it is completed) or stopped - then `statusTitle` holds the reason of the stop.
 */
final class RunItem
{
	public function __construct(
		public readonly string $workflowId,
		public readonly int $startedAt,
		public readonly ?int $startedById,
		public readonly ?string $startedByName,
		public readonly ?string $documentName,
		public readonly ?string $documentUrl,
		public readonly string $status,
		public readonly ?string $statusTitle,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'workflowId' => $this->workflowId,
			'startedAt' => $this->startedAt,
			'startedBy' => $this->startedById === null
				? null
				: ['id' => $this->startedById, 'name' => $this->startedByName],
			'document' => ['name' => $this->documentName, 'url' => $this->documentUrl],
			'status' => $this->status,
			'statusTitle' => $this->statusTitle,
		];
	}
}
