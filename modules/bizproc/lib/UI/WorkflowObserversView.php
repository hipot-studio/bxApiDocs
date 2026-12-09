<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\UI;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanEditObserversRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Internal\Service\WorkflowObserver\WorkflowObserverService;
use Bitrix\Bizproc\Public\Provider\WorkflowObserverProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\UserTable;

/**
 * The observers of a process as the card shows them, with the right of the acting user to edit them.
 * The feature flag of the observers is checked by the callers.
 */
final class WorkflowObserversView implements \JsonSerializable
{
	private const AVATAR_SIZE = 100;

	/** @var list<array{id: int, name: string, avatar: ?string, profileUrl: string}>|null */
	private ?array $items = null;
	private ?bool $canEdit = null;

	public function __construct(
		private readonly string $workflowId,
		private readonly int $actingUserId,
	)
	{
	}

	/**
	 * @return list<array{id: int, name: string, avatar: ?string, profileUrl: string}> by id, ascending
	 */
	public function getItems(): array
	{
		if ($this->items === null)
		{
			$this->items = $this->loadItems();
		}

		return $this->items;
	}

	public function canEdit(): bool
	{
		if ($this->canEdit === null)
		{
			$this->canEdit = $this->loadCanEdit();
		}

		return $this->canEdit;
	}

	/**
	 * @return array{items: list<array{id: int, name: string, avatar: ?string, profileUrl: string}>, canEdit: bool}
	 */
	public function jsonSerialize(): array
	{
		return [
			'items' => $this->getItems(),
			'canEdit' => $this->canEdit(),
		];
	}

	private function loadCanEdit(): bool
	{
		if ($this->actingUserId <= 0)
		{
			return false;
		}

		/** @var WorkflowAccessService $accessService */
		$accessService = ServiceLocator::getInstance()->get(WorkflowObserverService::ACCESS_SERVICE_ID);

		return $accessService
			->canEditObservers(new CanEditObserversRequest($this->workflowId, $this->actingUserId))
			->isSuccess()
		;
	}

	private function loadItems(): array
	{
		$userIds = array_values(array_unique(array_filter(
			array_map('intval', (new WorkflowObserverProvider())->getUserIds($this->workflowId)),
			static fn(int $userId): bool => $userId > 0,
		)));
		if (!$userIds)
		{
			return [];
		}
		sort($userIds);

		$users = $this->loadUsers($userIds);
		$avatars = $this->loadAvatars(array_column($users, 'PERSONAL_PHOTO'));

		$items = [];
		foreach ($userIds as $userId)
		{
			$user = $users[$userId] ?? null;
			if ($user === null)
			{
				continue;
			}

			$photoId = (int)$user['PERSONAL_PHOTO'];
			$items[] = [
				'id' => $userId,
				'name' => $this->formatName($user),
				'avatar' => $avatars[$photoId] ?? null,
				'profileUrl' => '/company/personal/user/' . $userId . '/',
			];
		}

		return $items;
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, array> rows of the users by id
	 */
	private function loadUsers(array $userIds): array
	{
		$rows = UserTable::query()
			->setSelect(['ID', 'LOGIN', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'PERSONAL_PHOTO'])
			->whereIn('ID', $userIds)
			->exec()
		;

		$users = [];
		while ($row = $rows->fetch())
		{
			$users[(int)$row['ID']] = $row;
		}

		return $users;
	}

	/**
	 * @param list<mixed> $photoIds
	 * @return array<int, string> URLs of the avatars by file id; a file without a resized copy is left out
	 */
	private function loadAvatars(array $photoIds): array
	{
		$photoIds = array_values(array_unique(array_filter(
			array_map('intval', $photoIds),
			static fn(int $photoId): bool => $photoId > 0,
		)));
		if (!$photoIds)
		{
			return [];
		}

		$avatars = [];
		$files = \CFile::GetList([], ['@ID' => $photoIds]);
		while ($file = $files->Fetch())
		{
			$file['SRC'] = \CFile::GetFileSRC($file);
			$resized = \CFile::ResizeImageGet(
				$file,
				['width' => self::AVATAR_SIZE, 'height' => self::AVATAR_SIZE],
				BX_RESIZE_IMAGE_EXACT,
				false,
				false,
				true,
			);

			$src = is_array($resized) ? (string)($resized['src'] ?? '') : '';
			if ($src !== '')
			{
				$avatars[(int)$file['ID']] = $src;
			}
		}

		return $avatars;
	}

	private function formatName(array $user): string
	{
		return \CUser::FormatName(
			\CSite::GetNameFormat(),
			[
				'LOGIN' => $user['LOGIN'],
				'NAME' => $user['NAME'],
				'LAST_NAME' => $user['LAST_NAME'],
				'SECOND_NAME' => $user['SECOND_NAME'],
				'EMAIL' => $user['EMAIL'],
			],
			true,
			false,
		);
	}
}
