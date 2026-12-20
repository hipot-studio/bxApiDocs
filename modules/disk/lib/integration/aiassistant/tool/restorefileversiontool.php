<?php

declare(strict_types=1);

namespace Bitrix\Disk\Integration\AiAssistant\Tool;

final class RestoreFileVersionTool extends BaseDiskTool
{
	public function getName(): string
	{
		return 'restore_file_version';
	}

	public function getDescription(): string
	{
		return 'Restores one exact Disk file from one version by versionId or an unambiguous versionDate. '
			. 'Shared or foreign files require confirmation of the current server preview.'
			. ' Select the file by fileId or fileUniqueCode.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'integer', 'minimum' => 1],
				'fileUniqueCode' => $this->uniqueCodeSchema(),
				'versionId' => ['type' => 'integer', 'minimum' => 1],
				'versionDate' => [
					'type' => 'string',
					'format' => 'date-time',
					'description' => 'Use only when versionId is unavailable; the date must match exactly one current version.',
				],
				'confirmed' => ['type' => 'boolean', 'default' => false],
			],
			'additionalProperties' => false,
		];
	}

	protected function executeStructured(int $userId, ...$args): array
	{
		$args = (array)$args;
		$fileSelector = $this->requiredObjectSelectorArg($args, 'fileId', 'fileUniqueCode');

		return $this->getDiskService()->restoreFileVersion(
			$userId,
			$fileSelector?->id ?? 0,
			$this->intArg($args, 'versionId'),
			$this->stringArg($args, 'versionDate'),
			$this->boolArg($args, 'confirmed'),
			$fileSelector->usesUniqueCode() ? $fileSelector : null,
		);
	}
}
