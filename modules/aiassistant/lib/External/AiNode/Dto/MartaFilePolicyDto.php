<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\Main\Type\Contract\Arrayable;
use InvalidArgumentException;

final class MartaFilePolicyDto implements Arrayable
{
	public const MIN_IMAGE_SIDE_PX = 16;
	public const MAX_IMAGE_SIDE_PX = 4096;
	public const ALLOWED_IMAGE_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/webp',
		'image/gif',
	];

	/**
	 * @param list<string> $allowedExtensions
	 * @param list<string> $allowedImageMimeTypes
	 */
	public function __construct(
		public readonly int $maxFileSize,
		public readonly int $maxFilesPerMessage,
		public readonly array $allowedExtensions,
		public readonly int $minImageSidePx = self::MIN_IMAGE_SIDE_PX,
		public readonly int $maxImageSidePx = self::MAX_IMAGE_SIDE_PX,
		public readonly array $allowedImageMimeTypes = self::ALLOWED_IMAGE_MIME_TYPES,
	)
	{
		if (
			$maxFileSize <= 0
			|| $maxFilesPerMessage <= 0
			|| $allowedExtensions === []
			|| $minImageSidePx <= 0
			|| $maxImageSidePx < $minImageSidePx
			|| $allowedImageMimeTypes === []
		)
		{
			throw new InvalidArgumentException('Invalid file policy.');
		}

		foreach ($allowedExtensions as $extension)
		{
			if (!is_string($extension) || $extension === '')
			{
				throw new InvalidArgumentException('Invalid file policy extension.');
			}
		}
		foreach ($allowedImageMimeTypes as $mimeType)
		{
			if (!is_string($mimeType) || !str_starts_with($mimeType, 'image/'))
			{
				throw new InvalidArgumentException('Invalid image MIME policy.');
			}
		}
	}

	public static function fromArray(array $policy): self
	{
		return new self(
			maxFileSize: (int)($policy['maxFileSize'] ?? 0),
			maxFilesPerMessage: (int)($policy['maxFilesPerMessage'] ?? 0),
			allowedExtensions: array_values($policy['allowedExtensions'] ?? []),
			minImageSidePx: (int)($policy['imagePolicy']['minSidePx'] ?? self::MIN_IMAGE_SIDE_PX),
			maxImageSidePx: (int)($policy['imagePolicy']['maxSidePx'] ?? self::MAX_IMAGE_SIDE_PX),
			allowedImageMimeTypes: array_values(
				$policy['imagePolicy']['allowedMimeTypes'] ?? self::ALLOWED_IMAGE_MIME_TYPES,
			),
		);
	}

	public function toArray(): array
	{
		return [
			'maxFileSize' => $this->maxFileSize,
			'maxFilesPerMessage' => $this->maxFilesPerMessage,
			'allowedExtensions' => $this->allowedExtensions,
			'imagePolicy' => [
				'minSidePx' => $this->minImageSidePx,
				'maxSidePx' => $this->maxImageSidePx,
				'allowedMimeTypes' => $this->allowedImageMimeTypes,
			],
		];
	}
}
