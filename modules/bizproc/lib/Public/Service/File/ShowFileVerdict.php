<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\File;

/**
 * What /bitrix/tools/bizproc_show_file.php does with a request: shows the file, or dies with the error text.
 */
final class ShowFileVerdict
{
	/**
	 * @param int|array|null $file an id or a row of b_file, as CFile::ViewByUser() takes it; null for a denial
	 * @param string $error the text the script dies with; an empty string is a silent denial
	 */
	private function __construct(
		public readonly int|array|null $file,
		public readonly bool $forceDownload,
		public readonly string $error,
	)
	{
	}

	public static function allow(int|array $file, bool $forceDownload): self
	{
		return new self($file, $forceDownload, '');
	}

	public static function deny(string $error): self
	{
		return new self(null, false, $error);
	}

	public function isAllowed(): bool
	{
		return $this->file !== null;
	}
}
