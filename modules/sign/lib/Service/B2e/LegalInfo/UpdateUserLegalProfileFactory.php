<?php

namespace Bitrix\Sign\Service\B2e\LegalInfo;

use Bitrix\Sign\Operation\Rest\UpdateUserLegalProfile;

class UpdateUserLegalProfileFactory
{
	public function __construct(
		private readonly LegalFieldCatalog $catalog,
		private readonly LegalValueValidator $validator,
		private readonly CollabGuestChecker $collabGuestChecker,
		private readonly LegacyUserFieldAdapter $userFields,
	) {}

	public function create(int $userId, array $values): UpdateUserLegalProfile
	{
		return new UpdateUserLegalProfile(
			$userId,
			$values,
			$this->catalog,
			$this->validator,
			$this->collabGuestChecker,
			$this->userFields,
		);
	}
}
