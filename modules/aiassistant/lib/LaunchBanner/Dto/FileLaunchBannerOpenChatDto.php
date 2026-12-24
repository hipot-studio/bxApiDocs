<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Dto;

use JsonSerializable;

final class FileLaunchBannerOpenChatDto implements JsonSerializable
{
	public function __construct(
		public readonly bool $ok,
		public readonly bool $used,
		public readonly ?int $chatId,
		public readonly bool $isNew,
		public readonly bool $templateAnswerSent,
		public readonly ?string $errorCode,
	)
	{
	}

	public static function success(int $chatId, bool $isNew): self
	{
		return new self(
			ok: true,
			used: true,
			chatId: $chatId,
			isNew: $isNew,
			templateAnswerSent: true,
			errorCode: null,
		);
	}

	public static function failure(string $errorCode, bool $used = true): self
	{
		return new self(
			ok: false,
			used: $used,
			chatId: null,
			isNew: false,
			templateAnswerSent: false,
			errorCode: $errorCode,
		);
	}

	public function toArray(): array
	{
		return [
			'ok' => $this->ok,
			'used' => $this->used,
			'chatId' => $this->chatId,
			'isNew' => $this->isNew,
			'templateAnswerSent' => $this->templateAnswerSent,
			'errorCode' => $this->errorCode,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
