<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\FileUploader;

use Bitrix\Main\Error;
use Bitrix\Main\File\Image;
use Bitrix\Main\Result;
use Bitrix\Main\Web\MimeType;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileData;

final class OutputFileValidator
{
	public function validate(array $artifact, string $path, Configuration $configuration): Result
	{
		$result = new Result();
		if (
			$path === ''
			|| !is_file($path)
			|| filesize($path) !== (int)$artifact['SIZE_BYTES']
			|| !hash_equals((string)$artifact['SHA256'], (string)hash_file('sha256', $path))
		)
		{
			return $result->addError(new Error('Uploaded file content does not match the prepared manifest.'));
		}

		$declaredMimeType = MimeType::normalize((string)$artifact['MIME_TYPE']);
		$image = new Image($path);
		$imageInfo = $image->getInfo(false);
		$actualMimeType = MimeType::normalize(
			$imageInfo === null ? \CFile::GetContentType($path, true) : $imageInfo->getMime(),
		);
		if (
			(
				$imageInfo !== null
				|| MimeType::isImage($declaredMimeType)
				|| MimeType::isImage($actualMimeType)
			)
			&& !hash_equals($declaredMimeType, $actualMimeType)
		)
		{
			return $result->addError(new Error('Uploaded file content type does not match the prepared manifest.'));
		}

		if ($imageInfo === null || $configuration->shouldTreatOversizeImageAsFile())
		{
			return $result;
		}

		$width = $imageInfo->getWidth();
		$height = $imageInfo->getHeight();
		if ($imageInfo->getFormat() === Image::FORMAT_JPEG)
		{
			$exifData = $image->getExifData();
			if (isset($exifData['Orientation']) && $exifData['Orientation'] >= 5 && $exifData['Orientation'] <= 8)
			{
				[$width, $height] = [$height, $width];
			}
		}

		$fileData = new FileData(
			(string)$artifact['NAME'],
			$actualMimeType,
			(int)$artifact['SIZE_BYTES'],
		);
		$fileData->setWidth($width);
		$fileData->setHeight($height);

		return $configuration->validateImage($fileData);
	}
}
