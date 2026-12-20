<?php

namespace Bitrix\Intranet\Repository;

use Bitrix\Intranet\Entity\Collection\UserCollection;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Enum\InvitationStatus;
use Bitrix\Intranet\Exception\CreationFailedException;
use Bitrix\Intranet\Exception\DeleteFailedException;
use Bitrix\Intranet\Exception\UpdateFailedException;
use Bitrix\Intranet\Exception\WrongIdException;
use Bitrix\Intranet\Internal\Repository\Mapper\UserMapper;
use Bitrix\Intranet\Internals\ApplicationExceptionCode;
use Bitrix\Intranet\Internals\Trait\UserUpdateError;
use Bitrix\Intranet\UserTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\EO_User;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;

class UserRepository implements \Bitrix\Intranet\Contract\Repository\UserRepository
{
	use UserUpdateError;

	public function getGroupMemberships(int $userId): array
	{
		$groups = [];
		foreach (\Bitrix\Main\UserGroupTable::getList(['filter' => ['=USER_ID' => $userId]])->fetchAll() as $group)
		{
			$groups[(int)$group['GROUP_ID']] = [
				'GROUP_ID' => (int)$group['GROUP_ID'],
				'DATE_ACTIVE_FROM' => $group['DATE_ACTIVE_FROM']?->toString(),
				'DATE_ACTIVE_TO' => $group['DATE_ACTIVE_TO']?->toString(),
			];
		}
		ksort($groups);

		return array_values($groups);
	}

	public function updateGroupMemberships(int $userId, array $groups): bool
	{
		return (new \CUser())->Update($userId, ['GROUP_ID' => $groups]);
	}

	public function allGroupsExist(array $groupIds): bool
	{
		$groups = \Bitrix\Main\GroupTable::getList([
			'select' => ['ID'], 'filter' => ['@ID' => $groupIds],
		])->fetchAll();

		return !array_diff($groupIds, array_map('intval', array_column($groups, 'ID')));
	}

	public function findUsersByLogins(array $logins): UserCollection
	{
		if (empty($logins))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('LOGIN', $logins)
			->setSelect([
				'*',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findEmailOrShopUsersByLogins(array $logins): UserCollection
	{
		if (empty($logins))
		{
			return new UserCollection();
		}
		$userList = UserTable::query()
			->whereIn('LOGIN', $logins)
			->whereIn('EXTERNAL_AUTH_ID', ['email', 'shop'])
			->setSelect([
				'*',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findActivatedUsersByLogins(array $logins, array $notUserTypes = []): UserCollection
	{
		if (empty($logins))
		{
			return new UserCollection();
		}
		$userList = UserTable::query()
			->whereIn('LOGIN', $logins)
			->where(Query::filter()
				->logic('or')
				->whereNotIn('EXTERNAL_AUTH_ID', $notUserTypes)
				->whereNull('EXTERNAL_AUTH_ID'),
			)
			->where(Query::filter()
				->logic('or')
				->where('CONFIRM_CODE', '')
				->whereNull('CONFIRM_CODE')
			)
			->setSelect([
				'*',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	/**
	 * @throws ObjectPropertyException
	 * @throws LoaderException
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public function findInvitedUsersByLogins(array $logins, array $notUserTypes = []): UserCollection
	{
		if (empty($logins))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('LOGIN', $logins)
			->where(Query::filter()
				->logic('or')
				->whereNotIn('EXTERNAL_AUTH_ID', $notUserTypes)
				->whereNull('EXTERNAL_AUTH_ID'),
			)
			->whereNot('CONFIRM_CODE', '')
			->setSelect([
				'*',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findRealUsersByLogins(array $logins, array $notUserTypes = []): UserCollection
	{
		if (empty($logins))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('LOGIN', $logins)
			->where(Query::filter()
				->logic('or')
				->whereNotIn('EXTERNAL_AUTH_ID', $notUserTypes)
				->whereNull('EXTERNAL_AUTH_ID'),
			)
			->setSelect([
				'*',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByEmails(array $emails): UserCollection
	{
		if (empty($emails))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('EMAIL', $emails)
			->setSelect([
				'ID',
				'NAME',
				'LAST_NAME',
				'SECOND_NAME',
				'ACTIVE',
				'CONFIRM_CODE',
				'LOGIN',
				'EMAIL',
				'UF_DEPARTMENT',
				'EXTERNAL_AUTH_ID',
				'PERSONAL_MOBILE',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByPhoneNumbers(array $phoneNumbers): UserCollection
	{
		if (empty($phoneNumbers))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('AUTH_PHONE_NUMBER', $phoneNumbers)
			->setSelect([
				'ID',
				'NAME',
				'LAST_NAME',
				'SECOND_NAME',
				'ACTIVE',
				'CONFIRM_CODE',
				'LOGIN',
				'EXTERNAL_AUTH_ID',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
				'UF_DEPARTMENT',
				'PERSONAL_MOBILE',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByIds(array $ids): UserCollection
	{
		if (empty($ids))
		{
			return new UserCollection();
		}
		$userList = $this->createUserQuery()
			->whereIn('ID', $ids)
			->setSelect([
				'ID',
				'NAME',
				'LAST_NAME',
				'SECOND_NAME',
				'ACTIVE',
				'CONFIRM_CODE',
				'LOGIN',
				'EMAIL',
				'EXTERNAL_AUTH_ID',
				'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
				'UF_DEPARTMENT',
				'PERSONAL_MOBILE',
				'PERSONAL_PHOTO',
				'PERSONAL_GENDER',
				'WORK_POSITION',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findSubordinateUsersByIds(array $ids): UserCollection
	{
		if (empty($ids))
		{
			return new UserCollection();
		}

		$userList = UserTable::query()
			->whereIn('ID', $ids)
			->setSelect([
				'ID',
				'NAME',
				'LAST_NAME',
				'SECOND_NAME',
				'ACTIVE',
				'CONFIRM_CODE',
				'LOGIN',
				'EXTERNAL_AUTH_ID',
				'PERSONAL_PHOTO',
				'WORK_POSITION',
			])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByFilter(array $filter): UserCollection
	{
		if (empty($filter))
		{
			return new UserCollection();
		}

		$query = UserTable::query()->setFilter($filter);
		$userList = $this->injectDefaultSelect($query)->fetchAll();

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findRealUsersByIds(array $ids): UserCollection
	{
		if (empty($ids))
		{
			return new UserCollection();
		}

		$query = UserTable::query()
			->whereIn('ID', $ids)
			->where('REAL_USER', 'expr', true)
		;

		return $this->makeUserCollectionFromModelArray($this->injectDefaultSelect($query)->fetchAll());
	}

	public function findRealUsersByFilter(array $filter): UserCollection
	{
		if (empty($filter))
		{
			return new UserCollection();
		}

		$query = UserTable::query()
			->setFilter($filter)
			->where('REAL_USER', 'expr', true)
		;

		return $this->makeUserCollectionFromModelArray($this->injectDefaultSelect($query)->fetchAll());
	}

	public function findSystemUsersByIds(array $ids): UserCollection
	{
		if (empty($ids))
		{
			return new UserCollection();
		}

		$query = UserTable::query()
			->whereIn('ID', $ids)
			->where('EXTERNAL_AUTH_ID', User::EXTERNAL_AUTH_ID_SYSTEM)
		;

		return $this->makeUserCollectionFromModelArray($this->injectDefaultSelect($query)->fetchAll());
	}

	public function findSystemUsersByFilter(array $filter): UserCollection
	{
		if (empty($filter))
		{
			return new UserCollection();
		}

		$query = UserTable::query()
			->setFilter($filter)
			->where('EXTERNAL_AUTH_ID', User::EXTERNAL_AUTH_ID_SYSTEM)
		;

		return $this->makeUserCollectionFromModelArray($this->injectDefaultSelect($query)->fetchAll());
	}

	private function injectDefaultSelect(Query $query): Query
	{
		return $query->setSelect([
			'ID',
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
			'ACTIVE',
			'CONFIRM_CODE',
			'LOGIN',
			'EMAIL',
			'PERSONAL_PHOTO',
			'EXTERNAL_AUTH_ID',
			'XML_ID',
			'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			'UF_DEPARTMENT',
			'PERSONAL_MOBILE',
			'PERSONAL_GENDER',
		]);
	}

	public function getUserById(int $id): ?User
	{
		$query = UserTable::query()->where('ID', $id);
		$user = $this->injectDefaultSelect($query)->fetch();

		if (!$user)
		{
			return null;
		}

		return User::initByArray($user);
	}

	public function findUsersByLoginsAndEmails(array $emails): UserCollection
	{
		if (empty($emails))
		{
			return new UserCollection();
		}

		$fields = [
			'ID',
			'NAME',
			'LAST_NAME',
			'SECOND_NAME',
			'EXTERNAL_AUTH_ID',
			'ACTIVE',
			'CONFIRM_CODE',
			'LOGIN',
			'EMAIL',
			'UF_DEPARTMENT',
			'LANGUAGE_ID',
			'PERSONAL_MOBILE',
		];
		$userList = UserTable::query()
			->whereIn('LOGIN', $emails)
			->setSelect($fields)
			->union(
				UserTable::query()
					->whereIn('EMAIL', $emails)
					->setSelect($fields),
			)
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByLoginsAndPhoneNumbers(array $phoneNumbers): UserCollection
	{
		if (empty($phoneNumbers))
		{
			return new UserCollection();
		}

		$fields = [
			'ID',
			'NAME',
			'EXTERNAL_AUTH_ID',
			'LAST_NAME',
			'SECOND_NAME',
			'ACTIVE',
			'CONFIRM_CODE',
			'LOGIN',
			'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			'UF_DEPARTMENT',
			'PERSONAL_MOBILE',
		];
		$userList = UserTable::query()
			->whereIn('LOGIN', $phoneNumbers)
			->setSelect($fields)
			->union(
				UserTable::query()
					->whereIn('AUTH_PHONE_NUMBER', $phoneNumbers)
					->setSelect($fields),
			)
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findUsersByUserGroup(int $userGroup): UserCollection
	{
		if ($userGroup < 0)
		{
			return new UserCollection();
		}

		$userList = [];
		$dbUserList = \CGroup::GetGroupUserEx($userGroup);

		while($user = $dbUserList->fetch())
		{
			$user['ID'] = (int)$user['USER_ID'];
			$userList[] = $user;
		}

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findActiveUsersWithDepartmentsOnline(int $limitOnlineSeconds, int $limitRows = 0): UserCollection
	{
		$date = new DateTime();

		$fields = [
			'ID',
			'PERSONAL_PHOTO',
		];
		$userList = UserTable::query()
			->where('ACTIVE', true)
			->where('REAL_USER', 'expr', true)
			->where('LAST_ACTIVITY_DATE', '>=', $date->add('-' . $limitOnlineSeconds . ' seconds'))
			->where('UF_DEPARTMENT', '!=', false)
			->setSelect($fields)
			->setLimit($limitRows)
			->setOrder(['LAST_ACTIVITY_DATE' => 'DESC'])
			->fetchAll()
		;

		return $this->makeUserCollectionFromModelArray($userList);
	}

	public function findActiveUsersWithDepartmentsOnlineCount(int $limitOnlineSeconds): int
	{
		$date = new DateTime();

		return (int)UserTable::query()
			->where('ACTIVE', true)
			->where('REAL_USER', 'expr', true)
			->where('LAST_ACTIVITY_DATE', '>=', $date->add('-' . $limitOnlineSeconds . ' seconds'))
			->where('UF_DEPARTMENT', '!=', false)
			->queryCountTotal()
		;
	}

	public function isConfirmedAuthPhone(int $userId, string $phoneNumber): bool
	{
		$fields = [
			'ID',
			'AUTH_PHONE_NUMBER' => 'PHONE_AUTH.PHONE_NUMBER',
			'AUTH_PHONE_CONFIRMED' => 'PHONE_AUTH.CONFIRMED',
		];
		$user = UserTable::query()
			->where('ID', $userId)
			->where('AUTH_PHONE_NUMBER', $phoneNumber)
			->setSelect($fields)
			->setLimit(1)
			->fetch();

		return is_array($user) && $user['AUTH_PHONE_CONFIRMED'] === 'Y';
	}

	public function getTsSentConfirmationCode(int $userId): ?int
	{
		$fields = [
			'ID',
			'LAST_SENT_CONFIRMATION_CODE' => 'PHONE_AUTH.DATE_SENT',
		];
		$user = UserTable::query()
			->where('ID', $userId)
			->setSelect($fields)
			->setLimit(1)
			->fetch();
		/** @var DateTime $dateTime */
		$dateTime = $user['LAST_SENT_CONFIRMATION_CODE'] ?? null;

		return $dateTime?->getTimestamp();
	}

	/**
	 * @param EO_User[] $modelCollection
	 * @return UserCollection
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function makeUserCollectionFromModelArray(array $modelCollection): UserCollection
	{
		$collection = new UserCollection();
		$mapper = new UserMapper();
		foreach ($modelCollection as $model)
		{
			$model['PASSWORD'] = null;
			$collection->add($mapper->convertFromArray($model));
		}

		return $collection;
	}

	/**
	 * @throws ArgumentException
	 */
	public function create(User $user): User
	{
		$userFields = [
			'LOGIN' => $user->getLogin(),
			'EMAIL' => $user->getEmail(),
			'PASSWORD' => \CUser::GeneratePasswordByPolicy($user->getGroupIds() ?? []),
			'CONFIRM_CODE' => $user->getConfirmCode(),
			'NAME' => $user->getName(),
			'LAST_NAME' => $user->getLastName(),
			'SECOND_NAME' => $user->getSecondName(),
			'GROUP_ID' => $user->getGroupIds(),
			'LID' => $user->getLid(), //SITE_ID
			'LANGUAGE_ID' => $user->getLanguageId() ?? (($site = \CSite::GetArrayByID($user->getLid())) ? $site['LANGUAGE_ID'] : LANGUAGE_ID),
			'PHONE_NUMBER' => $user->getPhoneNumber(),
			'PERSONAL_MOBILE' => $user->getPhoneNumber(),
			'ACTIVE' => $user->getActive(),
			'XML_ID' => $user->getXmlId(),
		];

		$userApi = new \CUser();
		$exceptionStackOffset = ApplicationExceptionCode::getStackOffset();
		$id = $userApi->Add($userFields);
		if ($id === false)
		{
			$lastError = (string)$userApi->LAST_ERROR;
			$errorCode = ApplicationExceptionCode::findByErrorMessage(
				$lastError,
				$exceptionStackOffset,
				ApplicationExceptionCode::INVITATION_PUBLIC_CODES,
			) ?? 0;

			throw new CreationFailedException(new ErrorCollection([new Error($lastError, $errorCode)]));
		}
		$user->setId((int)$id);

		return $user;
	}

	/**
	 * @throws UpdateFailedException
	 */
	public function update(User $user): User
	{
		$changedFields = $user->getChangedFields();
		$userData = (new UserMapper())->convertToArray($user, empty($changedFields) ? null : $changedFields);
		$this->updateFields($user->getId(), $userData);
		$user->clearChangedFields();

		return $user;
	}

	/**
	 * @throws UpdateFailedException
	 */
	private function updateFields(int $id, array $fields): void
	{
		if (empty($fields))
		{
			return;
		}

		$result = \CUser::GetByID($id);

		if (!$result->fetch())
		{
			throw new UpdateFailedException(new ErrorCollection([new Error('User not found')]));
		}

		$userApi = new \CUser();

		if (array_key_exists('PASSWORD', $fields) && empty($fields['PASSWORD']))
		{
			unset($fields['PASSWORD']);
		}

		if (!$userApi->Update($id, $fields))
		{
			throw $this->getUpdateExceptionFromLastError($userApi->LAST_ERROR);
		}
	}

	/**
	 * @throws DeleteFailedException
	 * @throws ObjectNotFoundException
	 * @throws WrongIdException
	 */
	public function delete(User $user): void
	{
		if ($user->getId() <= 0)
		{
			throw new WrongIdException();
		}

		$result = \CUser::GetByID($user->getId());

		if (!$result->fetch())
		{
			throw new ObjectNotFoundException('User not found');
		}

		$userApi = new \CUser();

		if (!$userApi->delete($user->getId()))
		{
			throw new DeleteFailedException($this->getUpdateErrorCollectionFromLastError($userApi->LAST_ERROR));
		}
	}

	public function getActiveConfirmedUserIds(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		$rows = UserTable::query()
			->whereIn('ID', $userIds)
			->where('ACTIVE', true)
			->where(Query::filter()
				->logic('or')
				->where('CONFIRM_CODE', '')
				->whereNull('CONFIRM_CODE')
			)
			->setSelect(['ID'])
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ID'));
	}

	public function getUserActivityById(int $id): bool
	{
		$user = UserTable::query()
			->where('ID', $id)
			->setSelect([
				'ACTIVE',
			])
			->setLimit(1)
			->fetch()
		;

		return $user && $user['ACTIVE'] === 'Y';
	}

	public function findUsersByInvitationStatusFilter(
		?array $invitationStatuses,
		?string $userEmail,
		?int $filterUserId,
		?int $departmentId,
		int $limit,
		int $offset,
	): UserCollection
	{
		$query = $this->buildInvitationStatusQuery(
			$invitationStatuses,
			$userEmail,
			$filterUserId,
			$departmentId,
		);

		$query
			->setLimit($limit)
			->setOffset($offset)
		;

		return $this->makeUserCollectionFromModelArray($query->fetchAll());
	}


	public function countUsersByInvitationStatusFilter(
		?array $invitationStatuses,
		?string $userEmail,
		?int $filterUserId,
		?int $departmentId,
	): int
	{
		$query = $this->buildInvitationStatusQuery(
			$invitationStatuses,
			$userEmail,
			$filterUserId,
			$departmentId,
		);

		return (int)$query->queryCountTotal();
	}

	public function hasMoreThanOneActiveUser(): bool
	{
		$requiredUserCount = 2;
		$activeUsersWithoutExternalAuthId = $this
			->buildActiveUsersWithoutExternalAuthIdQuery($requiredUserCount)
			->fetchAll()
		;

		if (count($activeUsersWithoutExternalAuthId) >= $requiredUserCount)
		{
			return true;
		}

		$remainingUserCount = $requiredUserCount - count($activeUsersWithoutExternalAuthId);
		$activeUsersWithRealExternalAuthId = $this
			->buildActiveUsersWithRealExternalAuthIdQuery($remainingUserCount)
			->fetchAll()
		;

		return count($activeUsersWithoutExternalAuthId) + count($activeUsersWithRealExternalAuthId)
			>= $requiredUserCount;
	}

	public function hasInvitedUsers(): bool
	{
		$requiredUserCount = 2;
		$users = UserTable::query()
			->setSelect(['ID'])
			->where('ACTIVE', 'Y')
			->where('USER_TYPE', 'employee')
			->setLimit($requiredUserCount)
			->fetchAll()
		;

		return count($users) >= $requiredUserCount;
	}

	protected function buildActiveUsersWithoutExternalAuthIdQuery(int $limit): Query
	{
		return $this->buildActiveUsersQuery($limit)
			->whereNull('EXTERNAL_AUTH_ID')
		;
	}

	protected function buildActiveUsersWithRealExternalAuthIdQuery(int $limit): Query
	{
		return $this->buildActiveUsersQuery($limit)
			->whereNotNull('EXTERNAL_AUTH_ID')
			->whereNotIn('EXTERNAL_AUTH_ID', UserTable::getExternalUserTypes())
		;
	}

	private function buildActiveUsersQuery(int $limit): Query
	{
		return $this->createUserQuery()
			->setSelect(['ID'])
			->addFilter('=ACTIVE', 'Y')
			->addFilter('=CONFIRM_CODE', false)
			->setLimit($limit)
		;
	}

	protected function createUserQuery(): Query
	{
		return UserTable::query();
	}

	/** @return list<int> */
	public function findNextActiveRealUserIds(int $lastId, int $limit = 3): array
	{
		$users = $this->createUserQuery()
			->setSelect(['ID'])
			->where('ID', '>', $lastId)
			->where('ACTIVE', true)
			->where('REAL_USER', 'expr', true)
			->where('DATE_REGISTER', '<', new DateTime('2026-10-01', 'Y-m-d'))
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;

		return array_map(static fn (array $user): int => (int)$user['ID'], $users);
	}

	/**
	 * @param InvitationStatus[] $invitationStatuses
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	private function buildInvitationStatusQuery(
		?array $invitationStatuses,
		?string $userEmail,
		?int $filterUserId,
		?int $departmentId,
	): Query
	{
		$query = UserTable::query()
			->setSelect([
				'ID',
				'NAME',
				'LAST_NAME',
				'LOGIN',
				'EMAIL',
				'ACTIVE',
				'CONFIRM_CODE',
				'UF_DEPARTMENT',
				'PERSONAL_MOBILE',
			])
			->where('REAL_USER', 'expr', true)
			->setOrder(['ID' => 'DESC']);

		if ($filterUserId !== null)
		{
			$query->where('ID', $filterUserId);
		}
		elseif ($userEmail !== null)
		{
			$query->where('EMAIL', $userEmail);
		}

		if ($departmentId !== null)
		{
			$query->where('UF_DEPARTMENT', $departmentId);
		}

		if (!empty($invitationStatuses) && !in_array(null, $invitationStatuses, true))
		{
			$statusFilters = [];

			foreach ($invitationStatuses as $status)
			{
				if (!$status instanceof InvitationStatus)
				{
					continue;
				}

				if (($filter = $this->buildInvitationStatusCondition($status)) !== null)
				{
					$statusFilters[] = $filter;
				}
			}

			if ($statusFilters === [])
			{
				throw new ArgumentException('No valid invitation status provided');
			}

			$orFilter = Query::filter()->logic('or');
			foreach ($statusFilters as $filter)
			{
				$orFilter->where($filter);
			}

			$query->where($orFilter);
		}

		return $query;
	}

	private function buildInvitationStatusCondition(InvitationStatus $status): ?ConditionTree
	{
		return match ($status) {
			InvitationStatus::ACTIVE => Query::filter()
				->where('ACTIVE', true)
				->where(
					Query::filter()
						->logic('or')
						->where('CONFIRM_CODE', '')
						->whereNull('CONFIRM_CODE')
				),

			InvitationStatus::INVITED => Query::filter()
				->where('ACTIVE', true)
				->whereNot('CONFIRM_CODE', ''),

			InvitationStatus::INVITE_AWAITING_APPROVE => Query::filter()
				->where('ACTIVE', false)
				->whereNot('CONFIRM_CODE', ''),

			InvitationStatus::FIRED => Query::filter()
				->where('ACTIVE', false)
				->where(
					Query::filter()
						->logic('or')
						->where('CONFIRM_CODE', '')
						->whereNull('CONFIRM_CODE')
				),

			InvitationStatus::NOT_REGISTERED => null,
		};
	}
}
