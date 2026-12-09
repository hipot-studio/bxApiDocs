<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\WorkflowRun;

use Bitrix\Main\Type\DateTime;

/**
 * The first unhandled error of a run. Kept in the serialized root of the run, hence the array form.
 */
final readonly class WorkflowRunFault
{
	public const MESSAGE_LIMIT = 1000;

	private const ELLIPSIS = '…';

	/**
	 * @param ?string $activityName the top level node of the error, null for WorkflowFaultType::Other
	 * @param int $statusAtFault a status of \CBPWorkflowStatus
	 */
	public function __construct(
		public WorkflowFaultType $type,
		public ?string $activityName,
		public ?string $activityTitle,
		public string $message,
		public int $statusAtFault,
		public DateTime $occurredAt,
	)
	{
	}

	public static function fromThrowable(
		WorkflowFaultType $type,
		\Throwable $e,
		?string $activityName,
		?string $activityTitle,
		int $statusAtFault,
	): self
	{
		return new self(
			$type,
			$activityName,
			$activityTitle,
			self::prepareMessage(self::prefixCode($e) . $e->getMessage()),
			$statusAtFault,
			new DateTime(),
		);
	}

	public function toArray(): array
	{
		return [
			'type' => $this->type->value,
			'activityName' => $this->activityName,
			'activityTitle' => $this->activityTitle,
			'message' => $this->message,
			'statusAtFault' => $this->statusAtFault,
			'occurredAt' => $this->occurredAt->getTimestamp(),
		];
	}

	public static function fromArray(array $data): ?self
	{
		$type = is_string($data['type'] ?? null) ? WorkflowFaultType::tryFrom($data['type']) : null;
		$activityName = $data['activityName'] ?? null;
		$activityTitle = $data['activityTitle'] ?? null;
		$message = $data['message'] ?? null;
		$statusAtFault = $data['statusAtFault'] ?? null;
		$occurredAt = $data['occurredAt'] ?? null;

		if (
			$type === null
			|| !is_string($message)
			|| !is_int($statusAtFault)
			|| !is_int($occurredAt)
			|| ($activityName !== null && !is_string($activityName))
			|| ($activityTitle !== null && !is_string($activityTitle))
		)
		{
			return null;
		}

		return new self(
			$type,
			$activityName,
			$activityTitle,
			$message,
			$statusAtFault,
			DateTime::createFromTimestamp($occurredAt),
		);
	}

	/**
	 * The code is shown the way the journal of the run shows it: only when there is one.
	 */
	private static function prefixCode(\Throwable $e): string
	{
		$code = $e->getCode();

		return $code ? '[' . $code . '] ' : '';
	}

	private static function prepareMessage(string $message): string
	{
		$message = mb_scrub($message, 'UTF-8');
		$message = (string)preg_replace('/[^\P{Cc}\t\n\r]/u', '', $message);

		if (mb_strlen($message) > self::MESSAGE_LIMIT)
		{
			$message = mb_substr($message, 0, self::MESSAGE_LIMIT - 1) . self::ELLIPSIS;
		}

		return $message;
	}
}
