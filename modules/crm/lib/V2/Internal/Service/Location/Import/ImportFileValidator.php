<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Location\Import;

use Bitrix\Main\IO\File;

final class ImportFileValidator
{
	private const MAX_RECORD_SIZE = 1024 * 1024;

	public function isValid(string $path): bool
	{
		$stream = (new File($path))->open('rb');
		try
		{
			$line = fgets($stream, self::MAX_RECORD_SIZE + 2);
			if ($line === false || strlen($line) > self::MAX_RECORD_SIZE)
			{
				return false;
			}

			$header = array_map('trim', explode(';', preg_replace('/^\xEF\xBB\xBF/', '', $line)));
			$isLegacy = $header === ['en'];
			if (!$isLegacy && array_diff(['CODE', 'TYPE_CODE'], $header) !== [])
			{
				return false;
			}

			$requiredColumns = $isLegacy ? [] : [
				array_search('CODE', $header, true),
				array_search('TYPE_CODE', $header, true),
			];
			$record = '';
			$quoteCount = 0;
			$hasData = false;
			while (($line = fgets($stream, self::MAX_RECORD_SIZE + 2)) !== false)
			{
				if (strlen($record) + strlen($line) > self::MAX_RECORD_SIZE)
				{
					return false;
				}

				$record .= $line;
				$quoteCount += substr_count($line, '"');
				if ($quoteCount % 2 !== 0)
				{
					continue;
				}
				if (trim($record) === '')
				{
					$record = '';

					continue;
				}

				$row = str_getcsv($record, $isLegacy ? ',' : ';', '"', '');
				if (count($row) < 2)
				{
					return false;
				}
				foreach ($requiredColumns as $column)
				{
					if (trim($row[$column] ?? '') === '')
					{
						return false;
					}
				}
				$hasData = true;
				$record = '';
				$quoteCount = 0;
			}

			return $hasData && $record === '';
		}
		finally
		{
			fclose($stream);
		}
	}
}
