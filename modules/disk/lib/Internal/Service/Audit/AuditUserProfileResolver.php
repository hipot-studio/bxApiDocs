<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Intranet\Integration\HumanResources\HrUserService;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Uri;
use Bitrix\Socialnetwork\Integration\UI\EntitySelector\UserProvider;
use CSite;
use CUser;
use Throwable;

final class AuditUserProfileResolver
{
	private const ACCOUNTS_WITHOUT_PROFILES = [
		'bot', '__controller', 'imconnector', 'call', 'document_editor', 'rest_system',
	];

	/**
	 * @param int[] $userIds
	 * @return array<int, array{name: ?string, url: ?string, photoId: int, hasMiniProfile: bool}>
	 */
	public function resolve(array $userIds): array
	{
		if ($userIds === [])
		{
			return [];
		}

		try
		{
			$users = UserTable::getList([
				'select' => [
					'ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'EMAIL', 'PERSONAL_PHOTO', 'EXTERNAL_AUTH_ID',
				],
				'filter' => ['@ID' => $userIds],
			])->fetchAll();
			$nameFormat = CSite::getNameFormat();
		}
		catch (Throwable)
		{
			return [];
		}

		$profiles = [];
		foreach ($users as $user)
		{
			$hasMiniProfile = !in_array($user['EXTERNAL_AUTH_ID'], self::ACCOUNTS_WITHOUT_PROFILES, true);
			$name = $hasMiniProfile ? trim(CUser::formatName($nameFormat, $user, true, false)) : '';
			$profiles[(int)$user['ID']] = [
				'name' => $name === '' ? null : $name,
				'url' => null,
				'photoId' => (int)$user['PERSONAL_PHOTO'],
				'hasMiniProfile' => $hasMiniProfile,
			];
		}

		if ($profiles === [])
		{
			return [];
		}

		try
		{
			if (!Loader::includeModule('socialnetwork'))
			{
				return $profiles;
			}

			$hasExtranetSite = Loader::includeModule('extranet') && Option::get('extranet', 'extranet_site') !== '';
			$employeeIds = $hasExtranetSite && Loader::includeModule('intranet')
				? (new HrUserService())->filterEmployeesByUserIds(array_keys($profiles))
				: [];
			$employees = array_fill_keys($employeeIds, true);
		}
		catch (Throwable)
		{
			return $profiles;
		}

		foreach ($profiles as $id => $profile)
		{
			if ($profile['name'] === null)
			{
				continue;
			}

			try
			{
				$url = $hasExtranetSite && !isset($employees[$id])
					? UserProvider::getExtranetUserUrl($id)
					: UserProvider::getIntranetUserUrl($id)
				;
				if ($this->isWebUrl($url))
				{
					$profiles[$id]['url'] = $url;
				}
			}
			catch (Throwable)
			{
				continue;
			}
		}

		return $profiles;
	}

	private function isWebUrl(string $url): bool
	{
		$uri = new Uri($url);
		if ($uri->getScheme() === '')
		{
			return str_starts_with($url, '/') && !str_starts_with($url, '//') && !str_starts_with($url, '/\\');
		}

		return in_array($uri->getScheme(), ['http', 'https'], true) && $uri->getHost() !== '';
	}
}
