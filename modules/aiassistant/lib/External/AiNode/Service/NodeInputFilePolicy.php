<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AiAssistant\External\AiNode\Dto\MartaFilePolicyDto;
use Bitrix\Im\V2\Chat\Copilot\FileUploadPolicy;
use Bitrix\Main\Loader;
use RuntimeException;

final class NodeInputFilePolicy
{
	private readonly MartaFilePolicyDto $dto;

	public function __construct(?array $policy = null)
	{
		if ($policy === null)
		{
			if (!Loader::includeModule('im'))
			{
				throw new RuntimeException('File policy is unavailable.');
			}

			$policy = FileUploadPolicy::toPublicData();
		}

		$this->dto = MartaFilePolicyDto::fromArray($policy);
	}

	public function getDto(): MartaFilePolicyDto
	{
		return $this->dto;
	}

	public function validateCount(int $count): void
	{
		if ($count > $this->dto->maxFilesPerMessage)
		{
			throw new RuntimeException('Too many input files.');
		}
	}

	public function validateFile(
		string $name,
		int $size,
		string $mimeType,
		int $width,
		int $height,
	): void
	{
		if ($size <= 0)
		{
			throw new RuntimeException('Empty files are not supported.');
		}

		$dotPosition = mb_strrpos($name, '.');
		$extension = $dotPosition === false ? '' : mb_strtolower(mb_substr($name, $dotPosition + 1));
		if ($extension === '' || !in_array($extension, $this->dto->allowedExtensions, true))
		{
			throw new RuntimeException('Input file format is not allowed.');
		}

		if ($size > $this->dto->maxFileSize)
		{
			throw new RuntimeException('Input file is too large.');
		}

		$mimeType = mb_strtolower(trim(explode(';', $mimeType, 2)[0]));
		$isImage = str_starts_with($mimeType, 'image/') || $width > 0 || $height > 0;
		if (!$isImage)
		{
			return;
		}
		if (!in_array($mimeType, $this->dto->allowedImageMimeTypes, true))
		{
			throw new RuntimeException('Input image type is not allowed.');
		}
		if (
			$width < $this->dto->minImageSidePx
			|| $height < $this->dto->minImageSidePx
			|| $width > $this->dto->maxImageSidePx
			|| $height > $this->dto->maxImageSidePx
		)
		{
			throw new RuntimeException('Input image dimensions are not allowed.');
		}
	}
}
