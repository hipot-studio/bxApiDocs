<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class MoveFilesTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'move_files';
	}

	public function getDescription(): string
	{
		return 'Moves up to 50 exact Disk files to one exact destination '
			. 'without overwriting or generating suffixes. Batch, shared or foreign changes require confirmation.'
			. ' Pass fileIds or files containing a uniqueCode for each file.'
			. ' Choose one destination: targetFolderId for ID mode, targetFolderUniqueCode for code mode,'
			. ' or targetStorageId for either mode.';
	}

	public function getInputSchema(): array
	{
		return $this->getMoveSchema();
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$selectors = $this->objectSelectorListArg($args, 'fileIds', 'files', 'fileId');
		$targetSelector = $this->objectSelectorArg($args, 'targetFolderId', 'targetFolderUniqueCode');

		return $this->getDiskService()->moveObjects(
			$userId,
			'file',
			$selectors ?? array_map('intval', (array)($args['fileIds'] ?? [])),
			$targetSelector?->id,
			$this->intArg($args, 'targetStorageId'),
			$this->boolArg($args, 'confirmed'),
			$targetSelector?->usesUniqueCode() ? $targetSelector : null,
		);
	}

	private function getMoveSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileIds' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'minimum' => 1],
					'minItems' => 1,
					'maxItems' => 50,
					'uniqueItems' => true,
				],
				'files' => [
					'type' => 'array',
					'items' => $this->objectSelectorListSchema('fileId'),
					'minItems' => 1,
					'maxItems' => 50,
				],
				'targetFolderId' => ['type' => 'integer', 'minimum' => 1],
				'targetFolderUniqueCode' => $this->uniqueCodeSchema(),
				'targetStorageId' => ['type' => 'integer', 'minimum' => 1],
				'confirmed' => ['type' => 'boolean', 'default' => false],
			],
			'additionalProperties' => false,
		];
	}
}
