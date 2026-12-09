<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

/** The loaded executable version and the accepted event IDs carried by the root of one workflow. */
final class LastValuesContext
{
	/** @param array<string, array{id: int, workflowId: string}> $events */
	public function __construct(
		public readonly int $templateId,
		public readonly int $modified,
		public readonly string $executableHash,
		private readonly array $events = [],
	)
	{
	}

	public function withEvent(string $blockId, int $id, string $workflowId): self
	{
		return new self($this->templateId, $this->modified, $this->executableHash,
			array_replace($this->events, [$blockId => ['id' => $id, 'workflowId' => $workflowId]]));
	}

	/** @return array{id: int, workflowId: string}|null */
	public function getEvent(string $blockId): ?array
	{
		return $this->events[$blockId] ?? null;
	}

	/** @return array<string, array{id: int, workflowId: string}> */
	public function getEvents(): array
	{
		return $this->events;
	}

	public function hasSameVersion(self $other): bool
	{
		return $this->templateId === $other->templateId
			&& $this->modified === $other->modified
			&& $this->executableHash === $other->executableHash;
	}
}
