<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

final class RunForm
{
	/**
	 * @param FieldDescription[] $returnFields Outputs of the trigger node, without the document ones.
	 * @param array $documentType Document type of the trigger, three parts: the controls of both forms are
	 *     rendered by it, and it is the type of the event of the trigger and not the one of the template.
	 * @param string $documentSource Source offered by default: one of `create`, `select`, `none`.
	 * @param FieldDescription[] $createFields Fields of the form creating the document, for `create`.
	 * @param string|null $selectorEntityId Entity of `ui.entity-selector`, for `select`.
	 * @param string|null $savedDocumentId Id of the document of the saved run the way the selector gave it,
	 *     while the selection is offered and the user may still start a workflow on it.
	 * @param array $selectorOptions Options of the selector entity, sent only when there are any.
	 * @param bool $hasProductionRun Whether the trigger has a production run whose input the form may be filled with.
	 * @param RunSummary|null $summary Plan the author confirms, while the plan of a test run is shown.
	 * @param string|null $planToken Opaque token of the plan, given back to the start to confirm the plan.
	 */
	public function __construct(
		public readonly int $draftId,
		public readonly int $draftRevision,
		public readonly string $blockId,
		public readonly string $triggerTitle,
		public readonly array $returnFields,
		public readonly array $documentType,
		public readonly string $documentSource,
		public readonly bool $canCreateDocument,
		public readonly bool $canSelectDocument,
		public readonly array $createFields = [],
		public readonly ?string $selectorEntityId = null,
		public readonly ?string $savedDocumentId = null,
		public readonly array $selectorOptions = [],
		public readonly bool $hasProductionRun = false,
		public readonly ?RunSummary $summary = null,
		public readonly ?string $planToken = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'draftId' => $this->draftId,
			'draftRevision' => $this->draftRevision,
			'trigger' => [
				'blockId' => $this->blockId,
				'title' => $this->triggerTitle,
			],
			'returnFields' => array_values(array_map(
				static fn(FieldDescription $field): array => $field->toArray(),
				$this->returnFields,
			)),
			'documentType' => array_values($this->documentType),
			'document' => [
				'source' => $this->documentSource,
				'canCreate' => $this->canCreateDocument,
				'canSelect' => $this->canSelectDocument,
				'createFields' => array_values(array_map(
					static fn(FieldDescription $field): array => $field->toArray(),
					$this->createFields,
				)),
				'selector' => $this->makeSelector(),
				'savedDocumentId' => $this->savedDocumentId,
			],
			'hasProductionRun' => $this->hasProductionRun,
			...$this->makePlan(),
		];
	}

	private function makePlan(): array
	{
		if ($this->summary === null)
		{
			return [];
		}

		return ['summary' => $this->summary->toArray(), 'planToken' => $this->planToken];
	}

	private function makeSelector(): ?array
	{
		if ($this->selectorEntityId === null)
		{
			return null;
		}

		$selector = ['entityId' => $this->selectorEntityId];
		if ($this->selectorOptions)
		{
			$selector['options'] = $this->selectorOptions;
		}

		return $selector;
	}
}
