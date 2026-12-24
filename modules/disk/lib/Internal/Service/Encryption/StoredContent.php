<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * Access to the bytes of a stored b_file for the encryption check.
 */
interface StoredContent
{
	/**
	 * Null when the row of b_file is unknown.
	 */
	public function isInCloud(int $fileId): ?bool;

	/**
	 * Path of local content, null for content in a cloud or missing.
	 */
	public function getLocalPath(int $fileId): ?string;

	/**
	 * Leading bytes of the content, null when they could not be read.
	 */
	public function readHead(int $fileId): ?string;
}
