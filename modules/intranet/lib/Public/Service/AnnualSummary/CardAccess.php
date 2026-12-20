<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Service\AnnualSummary;

final class CardAccess
{
	public function canReadOwn(int $actorId, int $ownerId): bool
	{
		return $ownerId > 0 && $ownerId === $actorId;
	}

	public function canPublish(int $actorId, int $ownerId, string $type): bool
	{
		return $this->canReadOwn($actorId, $ownerId) && $this->isShareableType($type);
	}

	public function canReadPublished(int $ownerId, int $publicationOwnerId, string $type): bool
	{
		return $ownerId > 0 && $ownerId === $publicationOwnerId && $this->isShareableType($type);
	}

	private function isShareableType(string $type): bool
	{
		return $type !== '' && $type !== 'welcome' && $type !== 'gift';
	}
}
