<?php

namespace Bitrix\Sign\Service\Sign\Wizard;

use Bitrix\Main\Loader;
use Bitrix\Sign\Item\Document\WizardRecipientComposition;
use Bitrix\Socialnetwork\Integration\UI\EntitySelector\UserProvider;

final class RecipientCompositionPreviewService
{
	private const USER_BATCH_SIZE = 300;

	private readonly ?\Closure $nameLoader;

	/** @param callable(list<int>, int): (array<int, string|null>|null)|null $nameLoader */
	public function __construct(?callable $nameLoader = null)
	{
		$this->nameLoader = $nameLoader === null ? null : \Closure::fromCallable($nameLoader);
	}

	public function present(WizardRecipientComposition $composition, int $currentUserId): array
	{
		$preview = $composition->toPreviewArray();
		$overlapIds = $composition->getOverlapIds();
		$preview['overlapNames'] = $preview['overlapCount'] === 0
			? []
			: $this->getOverlapNames($overlapIds, $preview['overlapCount'], $currentUserId);

		return $preview;
	}

	/**
	 * @param list<int>|null $overlapIds
	 * @return list<string>|null
	 */
	private function getOverlapNames(?array $overlapIds, int $overlapCount, int $currentUserId): ?array
	{
		if ($overlapIds === null || count($overlapIds) !== $overlapCount || $currentUserId < 1)
		{
			return null;
		}

		try
		{
			$names = [];
			foreach (array_chunk($overlapIds, self::USER_BATCH_SIZE) as $chunk)
			{
				$loadedNames = $this->nameLoader === null
					? $this->loadNames($chunk, $currentUserId)
					: ($this->nameLoader)($chunk, $currentUserId);
				if (!is_array($loadedNames))
				{
					return null;
				}
				foreach ($chunk as $id)
				{
					$name = $loadedNames[$id] ?? null;
					if (!is_string($name) || preg_match('/\S/u', $name) !== 1)
					{
						return null;
					}
					$names[] = $name;
				}
			}

			return array_slice($names, 0, $overlapCount === 2 ? 2 : 1);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, string>|null
	 */
	private function loadNames(array $userIds, int $currentUserId): ?array
	{
		if (!Loader::includeModule('socialnetwork') || !class_exists(UserProvider::class))
		{
			return null;
		}

		$provider = new UserProvider(['intranetUsersOnly' => true]);
		if (!$provider->isAvailable())
		{
			return null;
		}
		$options = $provider->getOptions();
		$users = $provider->getUserCollection([
			'currentUserId' => $currentUserId,
			'userId' => $userIds,
			'order' => ['ID' => 'ASC'],
		]);
		$names = [];
		foreach ($users as $user)
		{
			$names[$user->getId()] = UserProvider::formatUserName($user, $options);
		}

		return $names;
	}
}
