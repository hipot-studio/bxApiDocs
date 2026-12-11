<?php

namespace Bitrix\Crm\Service\Operation\Dynamic;

use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\PhotoUploadGrant;
use Bitrix\Main\Result;

interface PhotoOperationInterface
{
	public function setPhotoWriteInput(array|int|null $input): self;

	public function setPhotoUploadGrant(PhotoUploadGrant $grant): self;

	public function requiresPhotoRoot(): bool;

	public function getPhotoRootOutcome(): ?string;

	public function launchWithPhotoCopyFrom(ItemIdentifier $source): Result;

	public function launchWithPhotoRestoreFromBin(int $binId): Result;
}
