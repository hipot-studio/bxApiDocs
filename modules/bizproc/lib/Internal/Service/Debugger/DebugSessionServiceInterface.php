<?php

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Internal\Entity\Debugger\Debug;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Entity\Debugger\DocumentId;
use Bitrix\Bizproc\Internal\Entity\Debugger\Logs;
use Bitrix\Bizproc\Internal\Entity\Debugger\Metrics;
use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;

interface DebugSessionServiceInterface
{
	public function getDebugSession(): DebugSession;

	public function createSession(Debug $debug, DocumentId $documentId): DebugSession;

	/**
	 * Makes an already existing session the current one of the hit; null leaves the hit without one.
	 */
	public function restoreSession(?DebugSession $session): void;

	public function findDebugSession(): ?DebugSession;

	/** @return array{name: string, title: string, note: string}|null */
	public function sanitizeTestRunTrackingForWorkflow(
		string $workflowId,
		int $type,
		string $name,
		string $title,
		string $note,
	): ?array;

	public function recordUnexpectedThrowable(
		\Throwable $throwable,
		string $source,
		?string $confirmedNode = null,
	): void;

	public function hasRecordedThrowable(DebugSession $session): bool;

	public function addTrace(
		TraceType $type,
		string $key,
		string $message,
		array|null $context = null,
		array|null $data = null,
	): DebugTrace;

	public function finish(): void;

	public function flush(): void;

	/**
	 * Saves like {@see flush()}, but leaves the stored row of the session as it is when none of its fields has
	 * changed since the last save of the session in this hit: only the traces are written then.
	 */
	public function flushTraces(): void;

	public function getLogs(): Logs;

	public function getMetrics(): Metrics;
}
