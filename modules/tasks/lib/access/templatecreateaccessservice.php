<?php

namespace Bitrix\Tasks\Access;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Tasks\Access\Model\TemplateModel;
use Bitrix\Tasks\Access\Role\RoleDictionary;
use Bitrix\Tasks\Integration\Intranet;
use Bitrix\Tasks\V2\Internal\Entity\Template\TypeDictionary;

class TemplateCreateAccessService
{
	public const REASON_TEMPLATE_CREATE_DENIED = 'TEMPLATE_CREATE_DENIED';
	public const REASON_PARENT_TEMPLATE_NOT_ACCESSIBLE = 'PARENT_TEMPLATE_NOT_ACCESSIBLE';
	public const REASON_PARENT_TASK_NOT_ACCESSIBLE = 'PARENT_TASK_NOT_ACCESSIBLE';
	public const REASON_TASK_BINDING_DENIED = 'TASK_BINDING_DENIED';
	public const REASON_SAVE_DENIED_REGULAR = 'SAVE_DENIED_REGULAR';
	public const REASON_SAVE_DENIED_NEW_USERS = 'SAVE_DENIED_NEW_USERS';
	public const REASON_ASSIGN_MEMBERS_DENIED = 'ASSIGN_MEMBERS_DENIED';

	/**
	 * Every transport creating a template asks here, so that a new one cannot miss a check.
	 * The order matters: once create, parent template, parent task and task binding are answered, the member
	 * assignment policy is the only reason left for a save denial on a non-regular template,
	 * which is what lets a transport name that reason to the user. A template for new users still gets
	 * a reason of its own, so that its transports keep the generic refusal they always gave.
	 */
	public function check(int $userId, array $fields): Result
	{
		$result = new Result();

		$template = TemplateModel::createFromArray($fields);

		if (!TemplateAccessController::can($userId, ActionDictionary::ACTION_TEMPLATE_CREATE, null, $template))
		{
			return $result->addError(
				new Error('Access to create template denied', self::REASON_TEMPLATE_CREATE_DENIED),
			);
		}

		$parentId = (int)$template->getParentId();
		if (
			$parentId > 0
			&& !TemplateAccessController::can($userId, ActionDictionary::ACTION_TEMPLATE_READ, $parentId)
		)
		{
			return $result->addError(
				new Error('Access to parent template denied', self::REASON_PARENT_TEMPLATE_NOT_ACCESSIBLE),
			);
		}

		$parentTaskId = (int)$template->getParentTaskId();
		if (
			$parentTaskId > 0
			&& !TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_READ, $parentTaskId)
		)
		{
			return $result->addError(
				new Error('Access to parent task denied', self::REASON_PARENT_TASK_NOT_ACCESSIBLE),
			);
		}

		$taskId = (int)$template->getTaskId();
		if (
			$taskId > 0
			&& !TaskAccessController::can($userId, ActionDictionary::ACTION_TASK_EDIT, $taskId)
		)
		{
			return $result->addError(
				new Error('Access to bind template to task denied', self::REASON_TASK_BINDING_DENIED),
			);
		}

		if (
			!TemplateAccessController::can(
				$userId,
				ActionDictionary::ACTION_TEMPLATE_SAVE,
				null,
				$this->makeSaveCheckModel($template, $fields),
			)
		)
		{
			return $result->addError($this->makeSaveDeniedError($template, $fields));
		}

		return $result;
	}

	private function makeSaveCheckModel(TemplateModel $template, array $fields): TemplateModel
	{
		if ($template->isRegular() || $this->isNewUsersTemplate($fields))
		{
			return $template;
		}

		return $this->withoutEmailMembers($template);
	}

	private function withoutEmailMembers(TemplateModel $template): TemplateModel
	{
		$members = $template->getMembers();
		$assignedMembers = array_diff_key($members, [RoleDictionary::ROLE_DIRECTOR => true]);
		$emailUserIds = array_flip($this->findEmailUserIds(array_merge(...array_values($assignedMembers))));

		foreach ($assignedMembers as $role => $memberIds)
		{
			$memberIds = array_values(array_filter(
				$memberIds,
				static fn(int $memberId): bool => !isset($emailUserIds[$memberId]),
			));

			if ($memberIds === [])
			{
				unset($members[$role]);
			}
			else
			{
				$members[$role] = $memberIds;
			}
		}

		return (clone $template)->setMembers($members);
	}

	private function findEmailUserIds(array $userIds): array
	{
		if (!Intranet::includeModule())
		{
			return [];
		}

		$userIds = array_values(array_unique(array_filter(
			array_map('intval', $userIds),
			static fn(int $userId): bool => $userId > 0,
		)));

		if ($userIds === [])
		{
			return [];
		}

		$users = UserTable::query()
			->setSelect(['ID', 'EXTERNAL_AUTH_ID'])
			->whereIn('ID', $userIds)
			->fetchAll()
		;

		$emailUserIds = [];
		foreach ($users as $user)
		{
			if ($user['EXTERNAL_AUTH_ID'] === 'email')
			{
				$emailUserIds[] = (int)$user['ID'];
			}
		}

		return $emailUserIds;
	}

	private function makeSaveDeniedError(TemplateModel $template, array $fields): Error
	{
		if ($this->isNewUsersTemplate($fields))
		{
			return new Error('Access to save template for new users denied', self::REASON_SAVE_DENIED_NEW_USERS);
		}

		if ($template->isRegular())
		{
			return new Error('Access to save template denied', self::REASON_SAVE_DENIED_REGULAR);
		}

		return new Error('Access to assign template members denied', self::REASON_ASSIGN_MEMBERS_DENIED);
	}

	private function isNewUsersTemplate(array $fields): bool
	{
		return (int)($fields['TPARAM_TYPE'] ?? 0) === TypeDictionary::NEW_USERS;
	}
}
