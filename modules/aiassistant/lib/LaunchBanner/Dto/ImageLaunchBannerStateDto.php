<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Dto;

use JsonSerializable;

final class ImageLaunchBannerStateDto implements JsonSerializable
{
	public function __construct(
		public readonly bool $show,
		public readonly ?string $section,
		public readonly ?string $reason,
		public readonly ?int $readyAtTs,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'show' => $this->show,
			'section' => $this->section,
			'reason' => $this->reason,
			'readyAtTs' => $this->readyAtTs,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
