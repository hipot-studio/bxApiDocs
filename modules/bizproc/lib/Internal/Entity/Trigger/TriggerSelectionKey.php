<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Trigger;

use Bitrix\Bizproc\Internal\Entity\EntityInterface;

class TriggerSelectionKey implements EntityInterface
{
	public function __construct(
		private readonly int $templateId,
		private readonly string $triggerName,
		private readonly string $triggerType,
		private readonly string $selectionKey,
	)
	{
	}

	public function getId(): string
	{
		return $this->templateId . ':' . $this->triggerName;
	}

	public function getTemplateId(): int
	{
		return $this->templateId;
	}

	public function getTriggerName(): string
	{
		return $this->triggerName;
	}

	public function getTriggerType(): string
	{
		return $this->triggerType;
	}

	public function getSelectionKey(): string
	{
		return $this->selectionKey;
	}

	public static function mapFromArray(array $props): self
	{
		return new self(
			(int)($props['TEMPLATE_ID'] ?? 0),
			(string)($props['TRIGGER_NAME'] ?? ''),
			(string)($props['TRIGGER_TYPE'] ?? ''),
			(string)($props['SELECTION_KEY'] ?? ''),
		);
	}

	public function toArray(): array
	{
		return [
			'TEMPLATE_ID' => $this->templateId,
			'TRIGGER_NAME' => $this->triggerName,
			'TRIGGER_TYPE' => $this->triggerType,
			'SELECTION_KEY' => $this->selectionKey,
		];
	}
}
