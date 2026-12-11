<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Location\Import;

use Bitrix\Main\IO\File;

final class ImportFileNormalizer
{
	public function normalize(string $path): void
	{
		$stream = (new File($path))->open('r+b');
		try
		{
			if (fread($stream, 3) !== "\xEF\xBB\xBF")
			{
				return;
			}

			// The legacy import reader excludes the BOM from its progress offset.
			$readOffset = 3;
			$writeOffset = 0;
			while (true)
			{
				fseek($stream, $readOffset);
				$chunk = fread($stream, 8192);
				if ($chunk === false)
				{
					throw new \RuntimeException('Could not read the location import file.');
				}
				if ($chunk === '')
				{
					break;
				}

				$length = strlen($chunk);
				fseek($stream, $writeOffset);
				if (fwrite($stream, $chunk) !== $length)
				{
					throw new \RuntimeException('Could not normalize the location import file.');
				}
				$readOffset += $length;
				$writeOffset += $length;
			}
			if (!ftruncate($stream, $writeOffset))
			{
				throw new \RuntimeException('Could not truncate the location import file.');
			}
		}
		finally
		{
			fclose($stream);
			clearstatcache(true, $path);
		}
	}
}
