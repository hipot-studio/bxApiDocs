<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\Intranet\User;
use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\Main\ArgumentOutOfRangeException;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\UserTable;
use CBitrix24;
use CUser;

class UserProvider extends AbstractDataProvider
{
	protected string $moduleId = 'main';

	protected array $supportedKeys = [
		'ID',
		'LOGIN',
		'EMAIL',
		'TITLE',
		'NAME',
		'SECOND_NAME',
		'LAST_NAME',
		'PERSONAL_PHOTO',
		'PERSONAL_GENDER',
		'AUTO_TIME_ZONE',
		'TIME_ZONE',
		'UF_DEPARTMENT',
	];

	private array $keysToFormat = [
		'ID',
		'LOGIN',
		'EMAIL',
		'TITLE',
		'NAME',
		'SECOND_NAME',
		'LAST_NAME',
	];

	public function getData(int $userId, string $entityId, array $keys): array
	{
		$keys = $this->sanitizeKeys($keys);

		$data = $this->isAuthorizedUser($userId)
			? $this->fetchForAuthorizedUser($userId, $keys)
			: $this->fetchById($userId, $keys)
		;

		// A profile field is authored by its own owner and never passes the decoder, while the prompt
		// reads any tag literal of TagRegistry in the User Context block as a confirmed address.
		return IdPreservingDecoder::defuseResidualTagsDeep($data);
	}

	protected function isAuthorizedUser(int $userId): bool
	{
		return isset($GLOBALS['USER'])
			&& ($GLOBALS['USER'] instanceof CUser)
			&& $GLOBALS['USER']->GetID() == $userId;
	}

	protected function fetchForAuthorizedUser(int $userId, array $keys): array
	{
		$return = [];
		foreach ($keys as $key)
		{
			$return[$key] = match ($key){
				'ID' => $userId,
				'NAME' => CUser::formatName(
					\CSite::getNameFormat(false),
					[
						'ID' => $userId,
						'NAME' => (string)$GLOBALS['USER']->GetFirstName(),
						'LAST_NAME' => (string)$GLOBALS['USER']->GetLastName(),
						'SECOND_NAME' => (string)$GLOBALS['USER']->GetSecondName(),
						'LOGIN' => (string)$GLOBALS['USER']->GetLogin(),
						'EMAIL' => (string)$GLOBALS['USER']->GetEmail(),
						'TITLE' => (string)$GLOBALS['USER']->GetParam('TITLE'),
					],
					true,
					false,
				),
				default => $GLOBALS['USER']->GetParam($key),
			};
		}

		$return['IS_ADMIN'] = $this->isAdmin($userId);

		return $return;
	}

	protected function fetchById(int $userId, array $keys): array
	{
		$needName = in_array('NAME', $keys);
		$keysToFetch = $needName ? array_merge($keys, $this->keysToFormat) : $keys;

		$user = $this
			->queryUser()
			->where('ID', $userId)
			->setSelect($keysToFetch)
			->fetch()
		;

		if (!$user)
		{
			return [];
		}

		$user['IS_ADMIN'] = $this->isAdmin($userId);
		if ($needName)
		{
			$user['NAME'] = CUser::formatName(
				\CSite::getNameFormat(false),
				array_merge(['ID' => $userId], $user),
				true,
				false,
			);
		}

		return $user;
	}

	protected function queryUser(): Query
	{
		return UserTable::query();
	}

	public function getEntityType(): string
	{
		return 'USER';
	}

	protected function isAdmin(int $userId): bool
	{
		if ($this->isBox())
		{
			return $this->isBoxAdmin($userId);
		}

		return CBitrix24::isPortalAdmin($userId);
	}

	protected function isBox(): bool
	{
		return !ModuleManager::isModuleInstalled('bitrix24')
			|| !Loader::includeModule('bitrix24');
	}

	/**
	 * @throws ArgumentOutOfRangeException
	 */
	protected function isBoxAdmin(int $userId): bool
	{
		return (new User($userId))->isAdmin();
	}

	public function getUserFormatedNames(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		$result = [];
		$users = UserTable::getList([
			'filter' => ['=ID' => $userIds]
		])->fetchCollection();

		foreach ($users as $user)
		{
			$result[$user->getId()]['name'] = \CUser::formatName(
				\CSite::getNameFormat(false),
				[
					'NAME' => $user->getName(),
					'LAST_NAME' => $user->getLastName(),
					'SECOND_NAME' => $user->getSecondName(),
					'LOGIN' => $user->getLogin(),
					'EMAIL' => $user->getEmail(),
					'TITLE' => $user->getTitle(),
				],
				true,
				false,
			);
			$result[$user->getId()]['avatar'] = $user->getPersonalPhoto();
		}

		return $result;
	}
}
