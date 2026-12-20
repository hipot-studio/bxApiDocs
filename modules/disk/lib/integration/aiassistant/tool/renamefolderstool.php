<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class RenameFoldersTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'rename_folders';
	}

	public function getDescription(): string
	{
		return 'Renames up to 50 exact Disk folders without recreating them or generating unique suffixes. '
			. 'Batch, shared or foreign objects require confirmation of the server preview.'
			. ' Each folders item needs a folderId or uniqueCode and a newName. Use one selector type throughout.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'folders' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'folderId' => ['type' => 'integer', 'minimum' => 1],
							'uniqueCode' => $this->uniqueCodeSchema(),
							'newName' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
						],
						'required' => ['newName'],
						'additionalProperties' => false,
					],
					'minItems' => 1,
					'maxItems' => 50,
				],
				'confirmed' => ['type' => 'boolean', 'default' => false],
			],
			'required' => ['folders'],
			'additionalProperties' => false,
		];
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$items = array_map(
			fn(array $item): array => [
				'selector' => $this->requiredObjectSelectorArg($item, 'folderId', 'uniqueCode'),
				'newName' => (string)($item['newName'] ?? ''),
			],
			(array)($args['folders'] ?? []),
		);

		return $this->getDiskService()->renameObjects(
			$userId,
			'folder',
			$items,
			$this->boolArg($args, 'confirmed'),
		);
	}
}
