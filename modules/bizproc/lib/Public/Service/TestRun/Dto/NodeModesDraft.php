<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

use Bitrix\Bizproc\Public\Provider\TestRun\NodeModesProvider;

/**
 * The draft of the window of the node modes, read once per request: {@see NodeModesProvider::findDraft()}.
 */
final class NodeModesDraft
{
	/**
	 * @internal
	 * @param array<string, array{path: list<string>, node: array, description: array}> $nodes
	 */
	public function __construct(
		public readonly int $templateId,
		public readonly int $draftId,
		public readonly int $revision,
		private readonly array $documentType,
		private readonly array $templateData,
		private readonly array $nodes,
	)
	{
	}

	/** @return list<list<string>> the actions that get a row in the window */
	public function getActivityPaths(): array
	{
		return array_values(array_column($this->nodes, 'path'));
	}

	public function findBlockProperties(string $blockId): ?array
	{
		$template = $this->getTemplate();
		$block = is_array($template) ? \CBPWorkflowTemplateLoader::findActivityByName($template, $blockId) : null;
		$properties = is_array($block) ? ($block['Properties'] ?? null) : null;

		return is_array($properties) ? $properties : null;
	}

	/** @internal */
	public function getDocumentType(): array
	{
		return $this->documentType;
	}

	/** @internal */
	public function getTemplateData(): array
	{
		return $this->templateData;
	}

	/** @internal */
	public function getTemplate(): mixed
	{
		return $this->templateData['TEMPLATE'] ?? null;
	}

	/**
	 * @internal
	 * @return array<string, array{path: list<string>, node: array, description: array}>
	 */
	public function getNodes(): array
	{
		return $this->nodes;
	}
}
