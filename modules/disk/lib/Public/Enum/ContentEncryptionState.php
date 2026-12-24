<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Enum;

/**
 * Whether the content of a file or a version is an Office document encrypted with a password.
 * The value is stored in ENCRYPTION_STATE of b_disk_object and b_disk_version; a content not checked
 * yet has no state at all (null).
 */
enum ContentEncryptionState: int
{
	case Plain = 0;
	case Encrypted = 1;
}
