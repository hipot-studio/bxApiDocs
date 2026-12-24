<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Dto;

use JsonSerializable;

final class ImageLaunchBannerOpenChatDto implements JsonSerializable
{
	public function __construct(
		public readonly bool $ok,
		public readonly ?int $chatId,
		public readonly bool $isNew,
		public readonly ?string $error,
		public readonly bool $used,
	)
	{
	}

	public static function success(int $chatId, bool $isNew): self
	{
		return new self(
			ok: true,
			chatId: $chatId,
			isNew: $isNew,
			error: null,
			used: true,
		);
	}

	/**
	 * The one-shot is recorded together with the chat, so a refusal carries the state the announcement
	 * was left in: a failed publication leaves the employee free to try again.
	 */
	public static function failure(string $error, bool $used): self
	{
		return new self(
			ok: false,
			chatId: null,
			isNew: false,
			error: $error,
			used: $used,
		);
	}

	public function toArray(): array
	{
		return [
			'ok' => $this->ok,
			'chatId' => $this->chatId,
			'isNew' => $this->isNew,
			'error' => $this->error,
			'used' => $this->used,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
