<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Dto;

use JsonSerializable;

final class FileLaunchBannerStateDto implements JsonSerializable
{
	public const BANNER_ID = 'bitrixgpt-files-onboarding';

	public function __construct(
		public readonly bool $show,
		public readonly string $sourceSection,
		public readonly ?int $readyAtTs,
		public readonly string $portalAudience,
		public readonly string $userAudience,
		public readonly ?string $reason,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'show' => $this->show,
			'bannerId' => self::BANNER_ID,
			'sourceSection' => $this->sourceSection,
			'readyAtTs' => $this->readyAtTs,
			'portalAudience' => $this->portalAudience,
			'userAudience' => $this->userAudience,
			'reason' => $this->reason,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
