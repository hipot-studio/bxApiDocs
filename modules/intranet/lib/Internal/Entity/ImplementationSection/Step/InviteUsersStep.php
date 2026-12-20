<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

use Bitrix\Intranet\Repository\UserRepository;

final class InviteUsersStep extends Step
{
	public const CODE = 'invite_users';

	public function __construct(private readonly ?UserRepository $users = null)
	{
	}

	public function getAction(): ?Action
	{
		return Action::slider('/bitrix/services/main/ajax.php?action=getSliderContent&c=bitrix%3Aintranet.invitation&mode=ajax');
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return ($this->users ?? new UserRepository())->hasInvitedUsers();
	}
}
