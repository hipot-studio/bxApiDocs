<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Disk;

use Bitrix\Main\Engine\Response\BFile;
use Bitrix\Main\Web\HttpHeaders;

/** Lets the platform stream protected files, including Range for local and front-end served files. */
final class ExecutorProofFileResponse extends BFile
{
	public function __construct(array $file, string $name, bool $inline)
	{
		parent::__construct($file, $name);
		$this->showInline($inline);
		$this->setCacheTime(0);
		$videoInline = $inline && str_starts_with($file['CONTENT_TYPE'], 'video/');
		$headers = new class($videoInline) extends HttpHeaders {
			public function __construct(private readonly bool $videoInline)
			{
				parent::__construct();
			}

			public function add($name, $value): void
			{
				switch (strtolower((string)$name))
				{
					case 'cache-control':
						$this->delete($name);
						$value = 'private, no-store';
						break;
					case 'pragma':
						$value = 'no-cache';
						break;
					case 'content-disposition':
						if ($this->videoInline && is_string($value) && str_starts_with($value, 'attachment;'))
						{
							$value = 'inline' . substr($value, strlen('attachment'));
						}
						break;
				}

				parent::add($name, $value);
			}
		};
		$this->setHeaders($headers);
		$this->addHeader('Cache-Control', 'private, no-store');
		$this->addHeader('X-Content-Type-Options', 'nosniff');
		$this->addHeader('Content-Security-Policy', "default-src 'none'; sandbox");
	}
}
