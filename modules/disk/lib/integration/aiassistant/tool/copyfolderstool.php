<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class CopyFoldersTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'copy_folders';
	}

	public function getDescription(): string
	{
		return 'Copies bounded Disk folder trees to one exact destination without overwriting, '
			. 'generating suffixes or allowing a folder to be copied into its own subtree.'
			. ' Pass folderIds or folders containing a uniqueCode for each folder.'
			. ' Choose one destination: targetFolderId for ID mode, targetFolderUniqueCode for code mode,'
			. ' or targetStorageId for either mode.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'folderIds' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'minimum' => 1],
					'minItems' => 1,
					'maxItems' => 50,
					'uniqueItems' => true,
				],
				'folders' => [
					'type' => 'array',
					'items' => $this->objectSelectorListSchema('folderId'),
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

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$selectors = $this->objectSelectorListArg($args, 'folderIds', 'folders', 'folderId');
		$targetSelector = $this->objectSelectorArg($args, 'targetFolderId', 'targetFolderUniqueCode');

		return $this->getDiskService()->copyObjects(
			$userId,
			'folder',
			$selectors ?? array_map('intval', (array)($args['folderIds'] ?? [])),
			$targetSelector?->id,
			$this->intArg($args, 'targetStorageId'),
			$this->boolArg($args, 'confirmed'),
			$targetSelector?->usesUniqueCode() ? $targetSelector : null,
		);
	}
}
