<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage tasks
 * @copyright 2001-2021 Bitrix
 */

namespace Bitrix\Tasks\Access\Model;

use Bitrix\Main\Access\AccessibleItem;
use Bitrix\Main\Access\User\AccessibleUser;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Tasks\Access\Permission\TasksTemplatePermissionTable;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Access\AccessibleTask;
use Bitrix\Tasks\CheckList\Template\TemplateCheckListFacade;
use Bitrix\Tasks\Internals\Task\Template\TemplateMemberTable;
use Bitrix\Tasks\V2\Internal\Access\Registry\TemplateRegistry;
use Bitrix\Tasks\V2\Internal\DI\Container;

class TemplateModel implements AccessibleTask
{
	private static $cache = [];

	public const ROLE_OWNER = 'OWNER';

	private ?string $description = null;
	private $id = 0;
	private ?array $members = null;
	private array $membersDepartments = [];
	private $groupId;
	private ?int $createdBy = null;
	private $replicate;

	private $permissions;
	private ?int $parentId = null;
	private ?int $parentTaskId = null;
	private ?int $taskId = null;

	private ?array $template = null;


	/**
	 * @param int $templateId
	 */
	public static function invalidateCache(int $templateId)
	{
		unset(static::$cache[$templateId]);
	}

	/**
	 * @return static
	 */
	public static function createNew(): AccessibleItem
	{
		$model = new self();
		return $model;
	}

	/**
	 * @param int $id
	 * @return AccessibleItem
	 */
	public static function createFromId(int $id): AccessibleItem
	{
		if (!array_key_exists($id, static::$cache))
		{
			$model = new self();
			$model->setId($id);
			static::$cache[$id] = $model;
		}

		return static::$cache[$id];
	}

	/**
	 * Builds the state an operation results in. With $current given the fields are a patch over the stored
	 * template: a missing field keeps its stored value, a passed one replaces it, an empty list clears its
	 * own role only. Without $current the fields describe a brand new template.
	 *
	 * Only $current names the template being changed: the id of the request never selects a stored state,
	 * otherwise a creation could be checked against a template of somebody else.
	 *
	 * @param array $fields
	 * @param static|null $current
	 * @return static
	 */
	public static function createFromArray(array $fields, ?TemplateModel $current = null): static
	{
		$model = new self();

		$model->setId($current?->getId() ?? 0);

		if ($current !== null)
		{
			$model->template = $current->template;
			$model->permissions = $current->permissions;
		}

		$model->setGroupId(
			array_key_exists('GROUP_ID', $fields)
				? (int)$fields['GROUP_ID']
				: ($current?->getGroupId() ?? 0)
		);

		$model->setMembers(self::mergeMembers($fields, $current));
		$model->createdBy = (int)($model->getMembers(RoleDictionary::ROLE_DIRECTOR)[0] ?? 0);
		$model->setRegular(self::mergeRegularity($fields, $current));
		self::mergeRelations($model, $fields, $current);

		if (isset($fields['TASK_ID']))
		{
			$model->taskId = (int)$fields['TASK_ID'];
		}

		return $model;
	}

	/**
	 * An empty role is dropped, so the map keeps the shape of the stored members: a cleared role and a role
	 * that never had members are the same state for the rules.
	 */
	private static function mergeMembers(array $fields, ?TemplateModel $current): array
	{
		$members = [
			RoleDictionary::ROLE_DIRECTOR => self::mergeDirector($fields, $current),
			RoleDictionary::ROLE_RESPONSIBLE => self::mergeResponsibles($fields, $current),
			RoleDictionary::ROLE_ACCOMPLICE => self::mergeRole(
				$fields,
				'ACCOMPLICES',
				RoleDictionary::ROLE_ACCOMPLICE,
				$current,
			),
			RoleDictionary::ROLE_AUDITOR => self::mergeRole(
				$fields,
				'AUDITORS',
				RoleDictionary::ROLE_AUDITOR,
				$current,
			),
		];

		return array_filter($members, static fn (array $ids): bool => $ids !== []);
	}

	/**
	 * Zero alone names no director, exactly as the write path reads it: it keeps the stored author for a zero
	 * and writes any other id, so an invalid one stays visible to the rules instead of being silently dropped.
	 *
	 * @see \Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\OrmTemplateMapper::mapFromEntity()
	 */
	private static function mergeDirector(array $fields, ?TemplateModel $current): array
	{
		$directorId = (int)($fields['CREATED_BY'] ?? 0);

		if ($directorId !== 0)
		{
			return [$directorId];
		}

		return self::normalizeMemberIds($current?->getMembers(RoleDictionary::ROLE_DIRECTOR) ?? []);
	}

	private static function mergeRole(array $fields, string $field, string $role, ?TemplateModel $current): array
	{
		$passed = self::castMemberList($fields[$field] ?? null);

		if ($passed !== null)
		{
			return self::normalizeMemberIds($passed);
		}

		return self::normalizeMemberIds($current?->getMembers($role) ?? []);
	}

	/**
	 * A passed list owns the whole role, so a single id no longer extends it.
	 *
	 * @see \Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\OrmTemplateMapper::mapToEntity()
	 */
	private static function mergeResponsibles(array $fields, ?TemplateModel $current): array
	{
		$responsibles = self::castMemberList($fields['RESPONSIBLES'] ?? null);

		if ($responsibles !== null)
		{
			return self::normalizeMemberIds($responsibles);
		}

		if (isset($fields['RESPONSIBLE_ID']))
		{
			return self::normalizeMemberIds([$fields['RESPONSIBLE_ID']]);
		}

		return self::normalizeMemberIds($current?->getMembers(RoleDictionary::ROLE_RESPONSIBLE) ?? []);
	}

	private static function mergeRegularity(array $fields, ?TemplateModel $current): bool
	{
		if (!isset($fields['REPLICATE']))
		{
			return $current?->isRegular() ?? false;
		}

		return self::isRegularityEnabled($fields['REPLICATE']);
	}

	/**
	 * The write path takes 'Y' and true alike, and the stored value reaches the model as a boolean,
	 * because the ORM casts the field.
	 */
	private static function isRegularityEnabled(mixed $value): bool
	{
		return $value === 'Y' || $value === true;
	}

	/**
	 * Base template and parent task exclude each other: an explicit positive value of one drops the other,
	 * inherited included. Both fields missing keeps both stored links.
	 */
	private static function mergeRelations(self $model, array $fields, ?TemplateModel $current): void
	{
		$baseTemplateId = isset($fields['BASE_TEMPLATE_ID']) ? (int)$fields['BASE_TEMPLATE_ID'] : null;
		$parentTaskId = isset($fields['PARENT_ID']) ? (int)$fields['PARENT_ID'] : null;

		if ($baseTemplateId > 0)
		{
			$model->parentId = $baseTemplateId;
			$model->parentTaskId = 0;

			return;
		}

		if ($parentTaskId > 0)
		{
			$model->parentId = 0;
			$model->parentTaskId = $parentTaskId;

			return;
		}

		$model->parentId = $baseTemplateId ?? $current?->getParentId();
		$model->parentTaskId = $parentTaskId ?? $current?->getParentTaskId();
	}

	/**
	 * Only an array names a role composition, exactly as the write path reads it: a serialized string or any
	 * other value is an absent field there, so the checked state must not read it either.
	 *
	 * @see \Bitrix\Tasks\V2\Internal\Repository\Mapper\Template\OrmTemplateMapper::mapToEntity()
	 */
	private static function castMemberList(mixed $value): ?array
	{
		return is_array($value) ? $value : null;
	}

	/**
	 * Must read members exactly as the writer OrmTemplateMapper does, otherwise the check decides
	 * on a member set that never reaches b_tasks_template_member.
	 */
	private static function normalizeMemberIds(?array $ids): array
	{
		$memberIds = [];
		foreach ($ids ?? [] as $id)
		{
			$memberId = is_scalar($id) ? (int)$id : 0;
			if ($memberId > 0)
			{
				$memberIds[] = $memberId;
			}
		}

		return array_values(array_unique($memberIds));
	}

	private function __construct()
	{
	}

	/**
	 * @return int
	 */
	public function getId(): int
	{
		return $this->id;
	}

	/**
	 * @param int $id
	 * @return $this
	 */
	public function setId(int $id): self
	{
		$this->id = $id;
		return $this;
	}

	/**
	 * @param string|null $role
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getMembers(string $role = null): array
	{
		if ($this->members === null)
		{
			$this->members = [];
			if (!$this->id)
			{
				return $this->members;
			}

			$members =
				TemplateMemberTable::query()
					->addSelect('USER_ID')
					->addSelect('TYPE')
					->where('TEMPLATE_ID', $this->id)
					->exec()
					->fetchAll()
			;

			if (!$members)
			{
				return $this->members;
			}

			foreach ($members as $member)
			{
				$this->members[$member['TYPE']][] = $member['USER_ID'];
			}
		}
		if (!$role)
		{
			return $this->members;
		}

		if (array_key_exists($role, $this->members))
		{
			return $this->members[$role];
		}

		return [];
	}

	public function setMembers(?array $members): self
	{
		$this->members = $members;

		return $this;
	}

	public function preloadMembers(array $members): self
	{
		$this->members ??= $members;

		return $this;
	}

	/**
	 * @param int $userId
	 * @param string|null $role
	 * @return bool
	 */
	public function isMember(int $userId, string $role = null): bool
	{
		$roles = $this->getUserRoles($userId);
		if (!$role)
		{
			return !empty($roles);
		}
		return in_array($role, $roles);
	}

	/**
	 * @param int $userId
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getUserRoles(int $userId): array
	{
		$roles = [];
		if (!$userId)
		{
			return $roles;
		}
		foreach ($this->getMembers() as $role => $members)
		{
			if (
				(
					is_array($members)
					&& in_array($userId, $members)
				)
				|| $userId === $members
			)
			{
				$roles[] = $role;
			}
		}

		return $roles;
	}

	/**
	 * @param AccessibleUser $user
	 * @param $permissionId
	 * @return int
	 */
	public function getTemplatePermission(AccessibleUser $user, $permissionId): int
	{
		$permissions = $this->getTemplatePermissions();

		$value = 0;
		foreach ($user->getAccessCodes() as $ac)
		{
			if (!array_key_exists($ac, $permissions))
			{
				continue;
			}
			if (isset($permissions[$ac][$permissionId]))
			{
				$value = ($permissions[$ac][$permissionId] > $value) ? $permissions[$ac][$permissionId] : $value;
			}
		}

		return $value;
	}

	/**
	 * @return int
	 */
	public function getGroupId(): int
	{
		if (is_null($this->groupId))
		{
			$template = $this->loadTemplate();
			$this->groupId = $template ? (int)$template['GROUP_ID'] : 0;
		}
		return $this->groupId;
	}

	public function getCreatedBy(): int
	{
		if (is_null($this->createdBy))
		{
			$template = $this->loadTemplate();
			$this->createdBy = $template ? (int)$template['CREATED_BY'] : 0;
		}

		return $this->createdBy;
	}

	public function getDescription(): string
	{
		if (is_null($this->description))
		{
			$template = $this->loadTemplate() ;
			$this->description = $template ? $template['DESCRIPTION'] : '';
		}

		return $this->description;
	}

	/**
	 * @param int $groupId
	 * @return $this
	 */
	public function setGroupId(int $groupId): self
	{
		$this->groupId = $groupId;
		return $this;
	}

	/**
	 * @return bool
	 */
	public function isClosed(): bool
	{
		return false;
	}

	/**
	 * @return bool
	 */
	public function isDeleted(): bool
	{
		$template = $this->loadTemplate();

		return ($template && $template['ZOMBIE'] === 'Y');
	}

	/**
	 * @return int|null
	 */
	public function getStatus(): ?int
	{
		return null;
	}

	/**
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\NotImplementedException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getChecklist()
	{
		if (!$this->id)
		{
			return [];
		}
		return TemplateCheckListFacade::getByEntityId($this->id);
	}

	/**
	 * @param string[] $membersRoles - RoleDictionary::ROLE_* constants
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 *
	 * @see Method TaskModel::isInMembersDepartments() has smilar logic
	 */
	public function isInMembersDepartments(int $userId, array $membersRoles = []): bool
	{
		$userDepartments = Container::getInstance()->getUserDepartmentsInMemoryFacade()->getByUserId($userId);
		if (empty($userDepartments))
		{
			return false;
		}

		$templateMembersDepartments = $this->getMembersDepartments($membersRoles);

		$matchedDepartments = array_intersect($userDepartments, $templateMembersDepartments);

		return !empty($matchedDepartments);
	}

	public function getParentId(): ?int
	{
		if ($this->id > 0)
		{
			$this->parentId ??= TemplateRegistry::getInstance()->get($this->id)?->getParent()?->getParentTemplateId();
		}

		return $this->parentId;
	}

	public function getParentTaskId(): ?int
	{
		if ($this->id > 0)
		{
			$this->parentTaskId ??= TemplateRegistry::getInstance()->get($this->id)?->getParentId();
		}

		return $this->parentTaskId;
	}

	public function getTaskId(): ?int
	{
		if (!$this->id)
		{
			return $this->taskId;
		}

		$this->taskId ??= TemplateRegistry::getInstance()->get($this->id)?->getTaskId();

		return $this->taskId;
	}

	/**
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function isRegular(): bool
	{
		if (is_null($this->replicate))
		{
			$template = $this->loadTemplate();
			$this->replicate = self::isRegularityEnabled($template['REPLICATE'] ?? null);
		}
		return $this->replicate;
	}

	/**
	 * @param bool $value
	 * @return bool
	 */
	public function setRegular(bool $value): self
	{
		$this->replicate = $value;
		return $this;
	}

	/**
	 * @return array
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function getTemplatePermissions(): array
	{
		if ($this->permissions === null)
		{
			$this->permissions = [];

			$res = TasksTemplatePermissionTable::query()
				->addSelect('ACCESS_CODE')
				->addSelect('PERMISSION_ID')
				->addSelect('VALUE')
				->where('TEMPLATE_ID', $this->id)
				->exec()
				->fetchAll();

			foreach ($res as $row)
			{
				$this->permissions[$row['ACCESS_CODE']][$row['PERMISSION_ID']] = (int) $row['VALUE'];
			}

		}
		return $this->permissions;
	}

	public function preloadPermissions(array $permissions): self
	{
		$this->permissions ??= $permissions;

		return $this;
	}

	private function loadTemplate(): ?array
	{
		if (!$this->id)
		{
			return null;
		}

		if ($this->template !== null)
		{
			return $this->template;
		}

		$object = TemplateRegistry::getInstance()->get($this->id);
		if ($object !== null)
		{
			$this->template = $object->collectValues();
		}

		return $this->template;
	}

	/**
	 * @param string[] $membersRoles
	 * @return int[]
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 *
	 * @see Method TaskModel::getMembersDepartments() has smilar logic
	 */
	private function getMembersDepartments(array $membersRoles): array
	{
		$cacheKey = $this->getMembersDepartmentsCacheKey($membersRoles);

		if (!isset($this->membersDepartments[$cacheKey]))
		{
			$this->loadMembersDepartments($membersRoles);
		}

		return $this->membersDepartments[$cacheKey];
	}

	/**
	 * @see Method TaskModel::getMembersDepartmentsCacheKey() has smilar logic
	 */
	private function getMembersDepartmentsCacheKey(array $membersRoles): string
	{
		return $this->getId() . '_' . implode('_', $membersRoles);
	}

	/**
	 * @param string[] $membersRoles
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 *
	 * @see Method TaskModel::loadMembersDepartments() has smilar logic
	 */
	private function loadMembersDepartments(array $membersRoles = []): void
	{
		$members = $this->getMembers();

		$membersRolesMap = array_flip($membersRoles);

		$userIds = [];
		foreach ($members as $role => $ids)
		{
			if (empty($membersRoles) || isset($membersRolesMap[$role]))
			{
				$userIds = array_merge($userIds, $ids);
			}
		}

		$cacheKey = $this->getMembersDepartmentsCacheKey($membersRoles);

		if (empty($userIds))
		{
			$this->membersDepartments[$cacheKey] = [];

			return;
		}

		$userIds = array_map('intval', $userIds);

		$this->membersDepartments[$cacheKey] = Container::getInstance()
			->getUserDepartmentsInMemoryFacade()
			->getByUsersIds($userIds)
		;
	}
}
