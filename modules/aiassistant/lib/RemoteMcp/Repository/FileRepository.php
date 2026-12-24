<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Repository;

class FileRepository
{
	public function getFileSourceMap(array $fileIds): array
	{
		if (empty($fileIds))
		{
			return [];
		}

		$avatarMap = [];
		$dbFiles = \CFile::GetList([], ['@ID' => $fileIds]);
		while ($file = $dbFiles->Fetch())
		{
			$avatarMap[(int)$file['ID']] = \CFile::GetFileSRC($file);
		}

		return $avatarMap;
	}
}
