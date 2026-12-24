<?php
declare(strict_types=1);

namespace Bitrix\Intranet\Public\Facade\Invitation;

use Bitrix\HumanResources;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Intranet\Entity\Collection\DepartmentCollection;
use Bitrix\Intranet\Exception\InvitationFailedException;
use Bitrix\Intranet\Public\Type\EmailInvitation;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Entity\Department;
use Bitrix\Intranet\Enum\InvitationType;
use Bitrix\Intranet\Internal\Util\TransferUser;
use Bitrix\Intranet\Integration\HumanResources\DepartmentAssigner;
use Bitrix\Intranet\Integration\HumanResources\PermissionInvitation;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Intranet\Public\Service\InvitationService;
use Bitrix\Intranet\Public\Service\RegistrationService;
use Bitrix\Intranet\Internal\Factory\Message\IntranetInvitationMessageFactory;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;

class IntranetInvitationFacade extends InvitationFacade
{
	private readonly DepartmentCollection $departmentCollection;

	/**
	 * @throws ArgumentException
	 */
	public function __construct(
		DepartmentCollection $departmentCollection,
		private readonly array $groupIds = [],
	)
	{
		$this->departmentCollection = $this->resolveDepartmentCollection($departmentCollection);

		parent::__construct(new InvitationService(
			new UserRepository(),
			RegistrationService::createByIntranet(),
		));

		EventManager::getInstance()->addEventHandler(
			'intranet',
			'onBeforeInviteUser',
			function (Event $event) {
				$invitation = $event->getParameter('invitation');
				if (!($invitation instanceof EmailInvitation))
				{
					return;
				}
				$fields = $invitation->toArray();
				$userCollection = (new UserRepository)->findEmailOrShopUsersByLogins([$fields['LOGIN']]);
				if ($user = $userCollection->first())
				{
					$this->transfer($user);
				}
			},
		);

		EventManager::getInstance()->addEventHandlerCompatible(
			'intranet',
			'OnTransferEMailUser',
			[$this, 'onAfterUserAdd'],
			false,
			10,
		);

		EventManager::getInstance()->addEventHandlerCompatible(
			'main',
			'OnAfterUserAdd',
			[$this, 'onAfterUserAdd'],
			false,
			10,
		);

		EventManager::getInstance()->addEventHandler(
			'intranet',
			'onSendInviteUser',
			[$this, 'sendInvitation'],
		);
	}

	private function resolveDepartmentCollection(DepartmentCollection $selection): DepartmentCollection
	{
		$selection = clone $selection;

		if ($selection->empty() || !Loader::includeModule('humanresources'))
		{
			return $selection;
		}

		$nodes = HumanResources\Public\Service\Container::getNodeService()->findAllByIds(
			nodeIds: $selection->map(static fn(Department $department): ?int => $department->getId()),
			nodeTypes: [NodeEntityType::DEPARTMENT, NodeEntityType::TEAM],
		);
		$hasTeams = !$nodes->filter(
			static fn(HumanResources\Item\Node $node): bool => $node->type === NodeEntityType::TEAM,
		)->empty();
		$hasDepartments = !$nodes->filter(
			static fn(HumanResources\Item\Node $node): bool => $node->type === NodeEntityType::DEPARTMENT,
		)->empty();

		if (!$hasTeams || $hasDepartments)
		{
			return $selection;
		}

		$defaultDepartment = PermissionInvitation::createByCurrentUser()->findFirstPossibleAvailableDepartment();
		if ($defaultDepartment === null)
		{
			throw new InvitationFailedException(new ErrorCollection([
				new Error('No department is available for the invitation.', 'department_unavailable'),
			]));
		}

		$selection->add($defaultDepartment);

		return $selection;
	}

	public function sendInvitation(Event $event): void
	{
		$user = $event->getParameter('invitedUser');
		$invitationType = $event->getParameter('invitation')->getType();
		$isFirstInvitation = $event->getParameter('isFirstInvitation');
		$transport = new IntranetInvitationMessageFactory(
			$user,
			$this->departmentCollection,
		);

		if ($invitationType === InvitationType::EMAIL)
		{
			if (!$transport->createEmailEvent()->sendImmediatelyWithResult())
			{
				throw new InvitationFailedException(
					new ErrorCollection([new Error('Invitation email delivery failed.', 'delivery_unavailable')]),
				);
			}
		}
		elseif ($invitationType === InvitationType::PHONE && !$isFirstInvitation)
		{
			$transport->createSmsEvent()->sendImmediately();
		}
	}

	public function onAfterUserAdd($fields): void
	{
		if (!is_array($fields) || empty($fields['ID']))
		{
			return;
		}
		$user = User::initByArray($fields);
		$departmentAssigner = new DepartmentAssigner($this->departmentCollection);
		$departmentAssigner->assignUser($user);

		$groupCodes = array_map(fn($code) => "SG{$code}", $this->groupIds);
		if (!empty($groupCodes))
		{
			\CIntranetInviteDialog::RequestToSonetGroups(
				$user->getId(),
				$groupCodes,
				"",
			);
		}
	}

	/**
	 * @throws LoaderException
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function transfer(User $user): void
	{
		(new TransferUser(new UserRepository()))->transfer($user);
	}
}
