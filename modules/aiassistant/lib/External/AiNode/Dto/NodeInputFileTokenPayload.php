<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\Main\Type\Contract\Arrayable;
use InvalidArgumentException;

final class NodeInputFileTokenPayload implements Arrayable
{
	public function __construct(
		public readonly int $fileId,
		public readonly string $contentVersion,
		public readonly string $requestId,
		public readonly int $userId,
		public readonly string $workflowId,
		public readonly string $activityName,
	)
	{
		if (
			$fileId <= 0
			|| trim($contentVersion) === ''
			|| trim($requestId) === ''
			|| $userId <= 0
			|| trim($workflowId) === ''
			|| trim($activityName) === ''
		)
		{
			throw new InvalidArgumentException('Invalid input file token payload.');
		}
	}

	public static function fromArray(array $payload): self
	{
		if (
			!is_int($payload['fileId'] ?? null)
			|| !is_string($payload['contentVersion'] ?? null)
			|| !is_string($payload['requestId'] ?? null)
			|| !is_int($payload['userId'] ?? null)
			|| !is_string($payload['workflowId'] ?? null)
			|| !is_string($payload['activityName'] ?? null)
		)
		{
			throw new InvalidArgumentException('Invalid input file token payload.');
		}

		return new self(
			fileId: $payload['fileId'],
			contentVersion: $payload['contentVersion'],
			requestId: $payload['requestId'],
			userId: $payload['userId'],
			workflowId: $payload['workflowId'],
			activityName: $payload['activityName'],
		);
	}

	public function toArray(): array
	{
		return [
			'fileId' => $this->fileId,
			'contentVersion' => $this->contentVersion,
			'requestId' => $this->requestId,
			'userId' => $this->userId,
			'workflowId' => $this->workflowId,
			'activityName' => $this->activityName,
		];
	}
}
