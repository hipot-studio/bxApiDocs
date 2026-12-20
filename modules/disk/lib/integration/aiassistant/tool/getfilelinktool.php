<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class GetFileLinkTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'get_file_link';
	}

	public function getDescription(): string
	{
		return 'Returns an absolute URL-safe internal Bitrix24 Disk link for one readable standalone file. '
			. 'Select the file by fileId, fileUniqueCode or fileName. It does not create or change public access.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'integer', 'minimum' => 1],
				'fileUniqueCode' => $this->uniqueCodeSchema(),
				'fileName' => ['type' => 'string', 'minLength' => 1],
				'storageId' => ['type' => 'integer', 'minimum' => 1],
				'folderId' => ['type' => 'integer', 'minimum' => 1],
				'folderUniqueCode' => $this->uniqueCodeSchema() + [
					'description' => 'Folder scope for fileName search.',
				],
			],
			'additionalProperties' => false,
		];
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$fileSelector = $this->objectSelectorArg($args, 'fileId', 'fileUniqueCode');
		$folderSelector = $this->objectSelectorArg($args, 'folderId', 'folderUniqueCode');

		return $this->getDiskService()->getFileLink(
			$userId,
			$fileSelector?->id,
			$this->stringArg($args, 'fileName'),
			$this->intArg($args, 'storageId'),
			$folderSelector?->id,
			$fileSelector?->usesUniqueCode() ? $fileSelector : null,
			$folderSelector?->usesUniqueCode() ? $folderSelector : null,
		);
	}
}
