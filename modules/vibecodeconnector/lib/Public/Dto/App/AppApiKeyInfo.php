<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Dto\App;

use Bitrix\Main\Type\DateTime;

final readonly class AppApiKeyInfo
{
	public function __construct(
		public int $id,
		public int $userId,
		public int $catalogItemId,
		public string $lastChars,
		public int $savedBy,
		public string $savedByName,
		public DateTime $savedAt,
	) {
	}
}
