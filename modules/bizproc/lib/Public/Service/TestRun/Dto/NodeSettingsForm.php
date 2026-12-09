<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\TestRun\Dto;

final class NodeSettingsForm
{
	/**
	 * @param list<string> $activityPath
	 * @param list<string> $allowedModes
	 * @param list<array{id: string, field: string, defaultValue: mixed, source: ?string, valueType: ?string}> $targets
	 */
	public function __construct(
		public readonly array $activityPath,
		public readonly int $draftId,
		public readonly int $draftRevision,
		public readonly int $settingsRevision,
		public readonly array $allowedModes,
		public readonly bool $testAvailable,
		public readonly array $targets,
		public readonly ?array $settings,
		public readonly string $activityType,
		public readonly string $schema,
		public readonly bool $pinAvailable = false,
		public readonly array $outputs = [],
		public readonly array $ports = [],
		public readonly ?array $prefillValues = null,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'activityPath' => $this->activityPath,
			'draftId' => $this->draftId,
			'draftRevision' => $this->draftRevision,
			'settingsRevision' => $this->settingsRevision,
			'allowedModes' => $this->allowedModes,
			'testAvailable' => $this->testAvailable,
			'pinAvailable' => $this->pinAvailable,
			'targets' => $this->targets,
			'outputs' => $this->outputs,
			'ports' => $this->ports,
			'prefillValues' => $this->prefillValues,
			'settings' => $this->settings,
		];
	}
}
