<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Disk;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\File\Image;
use Bitrix\Main\File\Image\Rectangle;
use Bitrix\Main\HttpResponse;
use CFile;

final class ExecutorProofThumbnail
{
	private const CACHE_TTL = 3600;
	private const CACHE_DIR = '/stafftrack/executor-proof-thumbnails/v1';
	private const MAX_SIDE = 320;
	private const MAX_SOURCE_BYTES = 33554432;
	private const MAX_SOURCE_PIXELS = 20000000;

	public function supports(array $file): bool
	{
		$size = (int)($file['FILE_SIZE'] ?? 0);
		$width = (int)($file['WIDTH'] ?? 0);
		$height = (int)($file['HEIGHT'] ?? 0);
		if (
			$size <= 0 || $size > self::MAX_SOURCE_BYTES
			|| $width <= 0 || $height <= 0 || $width * $height > self::MAX_SOURCE_PIXELS
			|| !function_exists('imagejpeg')
		)
		{
			return false;
		}

		return match (strtolower((string)($file['CONTENT_TYPE'] ?? '')))
		{
			'image/jpeg' => function_exists('imagecreatefromjpeg'),
			'image/png' => function_exists('imagecreatefrompng'),
			'image/gif' => function_exists('imagecreatefromgif'),
			'image/bmp', 'image/x-ms-bmp' => function_exists('imagecreatefrombmp'),
			'image/webp' => function_exists('imagecreatefromwebp'),
			default => false,
		};
	}

	public function createResponse(array $file): ?HttpResponse
	{
		if (!$this->supports($file))
		{
			return null;
		}

		$cache = Cache::createInstance();
		$cache->noOutput();
		$key = hash('sha256', serialize([
			(int)$file['ID'], (string)$file['TIMESTAMP_X'], $file['FILE_SIZE'],
		]));
		if ($cache->startDataCache(self::CACHE_TTL, $key, self::CACHE_DIR))
		{
			try
			{
				$bytes = $this->render($file);
				if ($bytes !== null)
				{
					$cache->endDataCache(['jpeg' => $bytes]);
				}
			}
			finally
			{
				$cache->abortDataCache();
			}
		}
		else
		{
			$bytes = $cache->getVars()['jpeg'] ?? $this->render($file);
		}

		return $bytes === null ? null : (new HttpResponse())
			->addHeader('Content-Type', 'image/jpeg')
			->addHeader('Cache-Control', 'private, no-store')
			->addHeader('X-Content-Type-Options', 'nosniff')
			->addHeader('Content-Security-Policy', "default-src 'none'; sandbox")
			->setContent($bytes)
		;
	}

	private function render(array $file): ?string
	{
		$sourceFile = CFile::MakeFileArray((int)$file['ID']);
		$path = $sourceFile['tmp_name'] ?? null;
		if (!is_string($path) || !is_file($path))
		{
			return null;
		}

		$image = new Image($path);
		$info = $image->getInfo();
		if (
			$info === null
			|| !$info->isSupported()
			|| $info->getWidth() * $info->getHeight() > self::MAX_SOURCE_PIXELS
			|| !$image->load()
		)
		{
			return null;
		}

		if ($info->getFormat() === Image::FORMAT_JPEG)
		{
			$image->autoRotate((int)($image->getExifData()['Orientation'] ?? 1));
		}

		$source = $image->getDimensions();
		$target = new Rectangle(self::MAX_SIDE, self::MAX_SIDE);
		if ($source->resize($target, Image::RESIZE_PROPORTIONAL) && !$image->resize($source, $target))
		{
			return null;
		}

		// Keep the derivative outside the URL-addressable resize cache.
		$thumbnail = tempnam(sys_get_temp_dir(), 'stafftrack-proof-');
		if ($thumbnail === false)
		{
			return null;
		}

		try
		{
			if (!$image->saveAs($thumbnail, 80, Image::FORMAT_JPEG))
			{
				return null;
			}
			$bytes = file_get_contents($thumbnail);
		}
		finally
		{
			unlink($thumbnail);
		}

		return $bytes === false || $bytes === '' ? null : $bytes;
	}
}
