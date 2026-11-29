<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Sign\Config;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\HandOut\FailureReason;

/**
 * Whether a recipient of a hand-out can be issued to at all, and if not, why.
 *
 * Two classes of data decide it, and only one of them stops the issue. The full name and the position
 * fall back from the legal field to the profile one, so both being empty is an anomaly of the data and
 * not a normal state of an employee outside electronic signing: such a recipient is skipped by name.
 * The legal fields without a fallback - the insurance number, the address and the rest - are empty for
 * the very audience the hand-out is built for, and a dash takes their place in the document.
 */
class RecipientEligibilityService
{
	/**
	 * Fields whose emptiness a hand-out does not survive. Named by their legal names: the provider
	 * falls back to the profile value of each of them on its own.
	 */
	private const REQUIRED_FIELDS = [
		'UF_LEGAL_LAST_NAME',
		'UF_LEGAL_NAME',
		'UF_LEGAL_POSITION',
	];

	public function __construct(
		private readonly Service\Providers\ProfileProvider $profileProvider,
		private readonly Service\UserService $userService,
	)
	{
	}

	/**
	 * @return FailureReason|null null when the recipient can be issued to
	 */
	public function check(int $userId): ?FailureReason
	{
		foreach (self::REQUIRED_FIELDS as $fieldName)
		{
			if (trim($this->loadFieldValue($userId, $fieldName)) === '')
			{
				return FailureReason::IncompleteProfile;
			}
		}

		return $this->checkActive($userId);
	}

	public function checkActive(int $userId): ?FailureReason
	{
		return $this->isActiveIntranetUser($userId) ? null : FailureReason::UserInactive;
	}

	/**
	 * The single point the profile of the recipient is read at: the value of a legal field, or of the
	 * profile field behind it when the legal one is empty.
	 */
	protected function loadFieldValue(int $userId, string $fieldName): string
	{
		return $this->profileProvider->loadFieldData($userId, $fieldName)->value;
	}

	/**
	 * A dismissed employee is a deactivated one - the trait the module tells them apart by everywhere
	 * else. An extranet or an external user is not an employee of the portal to begin with.
	 */
	private function isActiveIntranetUser(int $userId): bool
	{
		return $this->userService->getUserById($userId)?->isActive === true
			&& Config\User::instance()->canUserParticipateInSigning($userId);
	}
}
