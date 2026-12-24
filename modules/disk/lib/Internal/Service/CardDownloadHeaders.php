<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service;

use Bitrix\Main\Web\HttpHeaders;

final class CardDownloadHeaders extends HttpHeaders
{
	private const CACHE_CONTROL = 'private, no-store';

	public function __construct(HttpHeaders $source)
	{
		parent::__construct($source->getHeaders());
		$this->setVersion($source->getVersion() ?? '1.1');
		$this->setStatus($source->getStatus(), $source->getReasonPhrase());
		$this->set('Cache-Control', self::CACHE_CONTROL);
	}

	public function add($name, $value): void
	{
		if (strcasecmp((string)$name, 'Cache-Control') === 0)
		{
			parent::delete($name);
			parent::add($name, self::CACHE_CONTROL);

			return;
		}

		if (strcasecmp((string)$name, 'Pragma') === 0)
		{
			$value = array_filter(
				(array)$value,
				static fn ($item): bool => strcasecmp(trim((string)$item), 'public') !== 0,
			);
			if ($value === [])
			{
				return;
			}
		}

		parent::add($name, $value);
	}
}
