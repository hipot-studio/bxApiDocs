<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class StoredHtmlReader
{
	public function read(File $realFile, bool $includeVersion = true): Result
	{
		$limit = Configuration::getMaxSizeForHtmlViewer();
		if ((int)$realFile->getSize() > $limit)
		{
			return $this->error('content_too_large');
		}

		$fileId = (int)$realFile->getFileId();
		try
		{
			$array = \CFile::makeFileArray($fileId);
			if (empty($array['tmp_name']) || !is_file($array['tmp_name']))
			{
				return $this->error('access_denied');
			}
			$content = file_get_contents($array['tmp_name'], false, null, 0, $limit + 1);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return $this->error('access_denied');
		}
		if ($content === false)
		{
			return $this->error('access_denied');
		}
		if (strlen($content) > $limit)
		{
			return $this->error('content_too_large');
		}

		$data = ['content' => $content];
		if (!$includeVersion)
		{
			return (new Result())->setData($data);
		}

		try
		{
			$version = $realFile->getLastVersion();
			if (
				$version !== null
				&& (int)$version->getObjectId() === (int)$realFile->getId()
				&& (int)$version->getFileId() === $fileId
				&& (int)$version->getId() > 0
			)
			{
				$data['meta'] = ['diskVersionId' => (int)$version->getId()];
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}

		return (new Result())->setData($data);
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
