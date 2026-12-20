<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class RestoreFoldersFromTrashTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'restore_folders_from_trash';
	}

	public function getDescription(): string
	{
		return 'Restores exact Disk folders from trash when the original location has no name conflict.'
			. ' It never renames or overwrites an existing object.'
			. ' Pass folderIds or folders containing a uniqueCode for each folder.';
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
				'confirmed' => ['type' => 'boolean', 'default' => false],
			],
			'additionalProperties' => false,
		];
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$selectors = $this->objectSelectorListArg($args, 'folderIds', 'folders', 'folderId');

		return $this->getDiskService()->restoreObjectsFromTrash(
			$userId,
			'folder',
			$selectors ?? array_map('intval', (array)($args['folderIds'] ?? [])),
			$this->boolArg($args, 'confirmed'),
		);
	}
}
