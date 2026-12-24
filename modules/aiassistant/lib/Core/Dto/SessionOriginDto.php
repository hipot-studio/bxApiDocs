<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

final class SessionOriginDto
{
	public const TYPE_CHAT = 'chat';
	public const TYPE_EXTERNAL_MENTION_ANALYTICS = 'external_mention';
	public const TYPE_SCHEDULED_TASK = 'scheduled_task';

	private function __construct(
		public readonly string $type,
		public readonly ?int $id,
	)
	{
	}

	public static function chat(): self
	{
		return new self(self::TYPE_CHAT, null);
	}

	public static function externalMentionAnalytics(int $messageId): self
	{
		if ($messageId < 1)
		{
			throw new \InvalidArgumentException('Message ID must be positive');
		}

		return new self(self::TYPE_EXTERNAL_MENTION_ANALYTICS, $messageId);
	}

	public static function scheduledTask(int $runId): self
	{
		if ($runId < 1)
		{
			throw new \InvalidArgumentException('Run ID must be positive');
		}

		return new self(self::TYPE_SCHEDULED_TASK, $runId);
	}
}
