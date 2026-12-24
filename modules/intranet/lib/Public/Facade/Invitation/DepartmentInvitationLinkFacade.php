<?php

namespace Bitrix\Intranet\Public\Facade\Invitation;

use Bitrix\Intranet\Entity\Collection\DepartmentCollection;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Entity\Department;
use Bitrix\Intranet\Integration\HumanResources\HrUserService;
use Bitrix\Intranet\Enum\LinkEntityType;
use Bitrix\Intranet\Infrastructure\InvitationLinkValidator;
use Bitrix\Intranet\Integration\HumanResources\DepartmentAssigner;
use Bitrix\Intranet\Integration\HumanResources\PermissionInvitation;
use Bitrix\Intranet\Internal\Access\InvitationLinkPermission;
use Bitrix\Intranet\Repository\HrDepartmentRepository;
use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Main\EventManager;

class DepartmentInvitationLinkFacade extends InvitationLinkFacade
{
	private PermissionInvitation $permission;
	private HrDepartmentRepository $departmentRepository;
	private InvitationLinkPermission $linkPermission;

	/**
	 * @throws LoaderException
	 */
	public function __construct(mixed $payload)
	{
		parent::__construct($payload);
		$this->departmentRepository = new HrDepartmentRepository(allowTeams: true);
		$this->permission = new PermissionInvitation($this->getInvitingUserId());
		$this->linkPermission = new InvitationLinkPermission();

		EventManager::getInstance()->addEventHandlerCompatible(
			'main',
			'OnAfterUserAdd',
			[$this, 'onAfterUserRegistration'],
		);
	}

	public function isActual(): bool
	{
		return (new InvitationLinkValidator($this->payload->inviting_user_id, LinkEntityType::USER))
			->validate($this->payload->link_code);
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function getDepartmentCollection(): DepartmentCollection
	{
		$departmentIds = is_array($this->payload->departments_ids) ? $this->payload->departments_ids : [];

		return $this->departmentRepository->findAllByIds($departmentIds);
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function filteredByPermissionDepartmentCollection(): DepartmentCollection
	{
		return $this->getDepartmentCollection()
			->filter(fn($department) => $this->permission->canInviteToDepartment($department));
	}

	public function getGroupCodes(): array
	{
		$workgroupIds = is_array($this->payload->workgroup_ids) ? $this->payload->workgroup_ids : [];

		return array_map(fn($code) => "SG{$code}", $workgroupIds);
	}

	/**
	 * @throws AccessDeniedException
	 */
	public function checkAccess(): void
	{
		if (!$this->linkPermission->isEnabled())
		{
			throw new AccessDeniedException('Quick registration is disabled.');
		}

		if (!$this->isActual())
		{
			throw new AccessDeniedException('The invitation link is invalid or expired.');
		}

		if ($this->filteredByPermissionDepartmentCollection()->empty())
		{
			throw new AccessDeniedException('You do not have permission to invite users to the selected departments.');
		}
	}

	protected function afterRegister(User $user): User
	{
		return $user;
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 */
	public function onAfterUserRegistration($fields): void
	{
		if (!is_array($fields) || empty($fields['ID']))
		{
			return;
		}
		$user = User::initByArray($fields);
		$departmentAssigner = new DepartmentAssigner($this->filteredByPermissionDepartmentCollection());
		$departmentAssigner->assignUser($user);
		$groupCodes = $this->getGroupCodes();

		if (!empty($groupCodes))
		{
			\CIntranetInviteDialog::RequestToSonetGroups(
				$user->getId(),
				$groupCodes,
				'',
				false,
				$this->getInvitingUserId()
			);
		}
	}

	public function assignUserToStructure(User $user): Result
	{
		$selectedNodes = $this->filteredByPermissionDepartmentCollection();
		$departments = (new HrDepartmentRepository())->findAllByIds($selectedNodes->map(
			static fn(Department $node): ?int => $node->getId(),
		));
		$departmentIds = $departments->map(static fn(Department $department): ?int => $department->getId());
		$teams = $selectedNodes->filter(
			static fn(Department $node): bool => !in_array($node->getId(), $departmentIds, true),
		);

		if ($departments->empty() && !(new HrUserService())->isEmployee($user))
		{
			$defaultDepartment = $this->permission->findFirstPossibleAvailableDepartment();

			if ($defaultDepartment === null)
			{
				return (new Result())->addError(new Error(
					'No department is available for the invitation.',
					'department_unavailable',
				));
			}

			$departmentIds[] = $defaultDepartment->getId();
		}

		return (new DepartmentAssigner($teams))->assignUserToTeamsAndDepartments($user, $departmentIds);
	}

	public function onBeforeUserRegister(array &$data): void
	{
		$data['SITE_ID'] = SITE_ID;
		// iblock department ids are needed to execute CAccess::RecalculateForUser
		// in OnAfterUserAdd method of CIntranetAuthProvider class
		$departmentIblockIds = [];

		foreach ($this->filteredByPermissionDepartmentCollection() as $department)
		{
			$iblockSectionId = $department->getIblockSectionId();
			if ($iblockSectionId)
			{
				$departmentIblockIds[] = $iblockSectionId;
			}
		}

		if ($departmentIblockIds === [])
		{
			$defaultDepartmentId = $this->permission->findFirstPossibleAvailableDepartment()?->getIblockSectionId();

			if ($defaultDepartmentId === null)
			{
				throw new AccessDeniedException('No department is available for the invitation.');
			}

			$departmentIblockIds[] = $defaultDepartmentId;
		}

		$data['UF_DEPARTMENT'] = $departmentIblockIds;
	}
}
