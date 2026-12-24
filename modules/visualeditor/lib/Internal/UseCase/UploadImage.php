<?php

namespace Bitrix\VisualEditor\Internal\UseCase;

use Bitrix\Main\Context;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\VisualEditor\Public\Adapter\AdapterRegistry;
use Bitrix\VisualEditor\Public\Adapter\EditorRefusal;
use Bitrix\VisualEditor\Public\Adapter\EditorUploadInterface;
use Bitrix\VisualEditor\Public\Adapter\UploadedImage;

final class UploadImage
{
	private const MAX_BYTES = 10485760;
	private const MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

	public function __construct(private readonly AdapterRegistry $registry = new AdapterRegistry())
	{
	}

	public function execute(string $adapterId, array $context, string $page, array $file): Result
	{
		$adapter = $this->registry->get($adapterId);
		if (!$adapter instanceof EditorUploadInterface)
		{
			return $this->adapterError();
		}

		if ($page === '' || str_contains($page, "\0"))
		{
			return (new Result())->addError(self::createUploadError());
		}
		$image = $this->readImage($file);
		if ($image instanceof Error)
		{
			return (new Result())->addError($image);
		}

		$result = $adapter->upload($context, $page, $image);
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		if (
			($data['ok'] ?? null) !== true
			|| array_key_exists('mode', $data)
			|| !$this->isSafeSource($data['src'] ?? null)
			|| !$this->isRelativePath($data['path'] ?? null)
		)
		{
			return $this->adapterError();
		}

		return (new Result())->setData(['ok' => true, 'src' => $data['src'], 'path' => $data['path']]);
	}

	public static function createUploadError(): Error
	{
		return self::uploadError('VISUALEDITOR_UPLOAD_FAILED');
	}

	private function readImage(array $file): UploadedImage|Error
	{
		$error = $file['error'] ?? null;
		if ($error === UPLOAD_ERR_INI_SIZE)
		{
			$limit = min(@ini_parse_quantity((string)ini_get('upload_max_filesize')), self::MAX_BYTES);
			$unit = match (true)
			{
				$limit >= 1024 * 1024 => 1024 * 1024,
				$limit >= 1024 => 1024,
				default => 1,
			};
			if ($limit > 0)
			{
				$size = \CFile::FormatSize($limit);
				// The formatter may round the limit when converting it to a larger unit.
				if (
					preg_match('/\A[0-9]+(?:\.[0-9]+)?(?= )/', $size, $matches) === 1
					&& (float)$matches[0] * $unit === (float)$limit
				)
				{
					$amount = $matches[0];
					$decimalSeparator = Context::getCurrent()?->getCulture()?->getNumberDecimalSeparator() ?: '.';
					$size = substr_replace($size, str_replace('.', $decimalSeparator, $amount), 0, strlen($amount));

					return self::uploadError('VISUALEDITOR_UPLOAD_TOO_LARGE', ['#SIZE#' => $size]);
				}
			}
		}
		if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE)
		{
			return self::uploadError('VISUALEDITOR_UPLOAD_SIZE_LIMIT');
		}

		$temporary = $file['tmp_name'] ?? null;
		if (
			$error !== UPLOAD_ERR_OK
			|| !is_string($temporary)
			|| !is_uploaded_file($temporary)
			|| !is_string($file['name'] ?? null)
		)
		{
			return self::createUploadError();
		}

		$size = @filesize($temporary);
		if (!is_int($size) || $size < 1)
		{
			return self::createUploadError();
		}
		if ($size > self::MAX_BYTES)
		{
			return self::uploadError('VISUALEDITOR_UPLOAD_TOO_LARGE', ['#SIZE#' => \CFile::FormatSize(self::MAX_BYTES)]);
		}
		$bytes = @file_get_contents($temporary, false, null, 0, self::MAX_BYTES + 1);
		if (!is_string($bytes) || strlen($bytes) !== $size)
		{
			return self::createUploadError();
		}

		$info = @getimagesizefromstring($bytes);
		if (
			($info === false && $this->hasSupportedImageSignature($bytes))
			|| (is_array($info) && (($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1))
		)
		{
			return self::createUploadError();
		}
		$mimeType = $info['mime'] ?? null;
		if (!in_array($mimeType, self::MIME_TYPES, true))
		{
			return self::uploadError('VISUALEDITOR_UPLOAD_UNSUPPORTED_FORMAT');
		}

		return new UploadedImage($file['name'], $mimeType, $bytes);
	}

	private function hasSupportedImageSignature(string $bytes): bool
	{
		return str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
			|| str_starts_with($bytes, "\xff\xd8\xff")
			|| str_starts_with($bytes, 'GIF87a')
			|| str_starts_with($bytes, 'GIF89a')
			|| (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP')
		;
	}

	private function isSafeSource(mixed $source): bool
	{
		if (!is_string($source) || $source === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $source) !== 0)
		{
			return false;
		}
		if (str_starts_with($source, '//'))
		{
			return false;
		}
		if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $source) === 1)
		{
			return preg_match('#^https?://[^/]+(?:/|$)#i', $source) === 1;
		}

		return true;
	}

	private function isRelativePath(mixed $path): bool
	{
		if (!is_string($path) || $path === '')
		{
			return false;
		}
		$decoded = rawurldecode($path);
		if (
			str_starts_with($decoded, '/')
			|| preg_match('/[\x00-\x20\x7f\\\\:%?#]/', $decoded) !== 0
		)
		{
			return false;
		}
		foreach (explode('/', $decoded) as $segment)
		{
			if ($segment === '' || $segment === '.' || $segment === '..')
			{
				return false;
			}
		}

		return true;
	}

	private function adapterError(): Result
	{
		Loc::loadMessages(__DIR__ . '/ListFiles.php');

		return (new Result())->addError(new Error(Loc::getMessage('VISUALEDITOR_ADAPTER_NOT_FOUND'), 'adapter-error'));
	}

	private static function uploadError(string $phraseCode, ?array $replace = null): Error
	{
		Loc::loadMessages(__DIR__ . '/../Service/Editor/ChangeSetApplier.php');
		$message = (string)Loc::getMessage('VISUALEDITOR_CHANGESET_REJECTED');
		Loc::loadMessages(__FILE__);
		$displayText = (string)Loc::getMessage($phraseCode, $replace);

		return trim($displayText) !== ''
			? new EditorRefusal($message, 'write-rejected', $displayText)
			: new Error($message, 'write-rejected');
	}
}
