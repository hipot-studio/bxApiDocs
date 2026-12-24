<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Provider;

use Bitrix\AiAssistant\Grid\McpToken\Column\McpTokenDataProvider;
use Bitrix\AiAssistant\McpToken\Service\PortalAdmin;
use Bitrix\AiAssistant\Model\McpIssuedTokenTable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\UserTable;

final class McpTokenGridProvider
{
	private readonly int $viewerId;
	private readonly DateTime $now;
	private ConditionTree $filter;
	private ?bool $connectionAvailable = null;

	public function __construct(array $filter = [], ?int $connectionId = null)
	{
		$this->viewerId = (int)CurrentUser::get()->getId();
		$this->now = new DateTime();
		$this->filter = Query::filter()->where('EXPIRES_AT', '>=', (clone $this->now)->add('-30 days'));
		$isAdmin = self::isCurrentUserAdmin();
		if (!$isAdmin)
		{
			$this->filter->where('USER_ID', $this->viewerId);
		}

		if ($connectionId !== null)
		{
			$this->connectionAvailable = $this->viewerId > 0
				&& $connectionId > 0
				&& (bool)$this->createQuery()->setSelect(['ID'])->where('ID', $connectionId)->fetch()
			;
			if ($this->connectionAvailable)
			{
				$this->filter->where('ID', $connectionId);
			}
		}

		$title = $filter['TITLE'] ?? '';
		if (is_string($title) && trim($title) !== '')
		{
			$this->filter->whereLike('TITLE', '%' . trim($title) . '%');
		}
		if ($isAdmin && isset($filter['USER_ID']) && $filter['USER_ID'] !== '')
		{
			$ownerId = filter_var($filter['USER_ID'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			$this->filter->where('USER_ID', $ownerId ?: 0);
		}
	}

	public static function isCurrentUserAdmin(): bool
	{
		// One portal-admin answer for the grid and the backend that revokes what the grid shows.
		return PortalAdmin::isAdmin((int)CurrentUser::get()->getId());
	}

	public function isConnectionAvailable(): ?bool
	{
		return $this->connectionAvailable;
	}

	public function getCount(): int
	{
		return $this->viewerId > 0 ? (int)$this->createQuery()->queryCountTotal() : 0;
	}

	public function getList(array $order, PageNavigation $pagination): array
	{
		if ($this->viewerId <= 0)
		{
			return [];
		}

		$sorting = [];
		foreach ($order as $field => $direction)
		{
			if (in_array($field, McpTokenDataProvider::SORTABLE_FIELDS, true) && is_string($direction))
			{
				$direction = strtoupper($direction);
				if (in_array($direction, ['ASC', 'DESC'], true))
				{
					$sorting[$field] = $direction;
				}
			}
		}
		$sorting = ($sorting ?: ['CREATED_AT' => 'DESC']) + ['ID' => 'DESC'];

		$pageSize = $pagination->getPageSize();
		$pagination->allowAllRecords(false);
		$pagination->setPageSize(in_array($pageSize, [5, 10, 20, 50, 100], true) ? $pageSize : 20);
		$pagination->setCurrentPage(max(1, min($pagination->getCurrentPage(), max(1, $pagination->getPageCount()))));

		$rows = $this->createQuery()
			->setSelect(['ID', 'USER_ID', 'TITLE', 'SCOPES', 'CREATED_AT', 'LAST_ACTIVITY_AT', 'EXPIRES_AT'])
			->setOrder($sorting)
			->setLimit($pagination->getLimit())
			->setOffset($pagination->getOffset())
			->fetchAll()
		;
		if ($rows === [])
		{
			return [];
		}

		$owners = UserTable::query()
			->setSelect(['ID', 'ACTIVE', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'PERSONAL_PHOTO'])
			->whereIn('ID', array_unique(array_column($rows, 'USER_ID')))
			->fetchAll()
		;
		$owners = array_column($owners, null, 'ID');
		$avatars = $this->resizeAvatars(array_map('intval', array_column($owners, 'PERSONAL_PHOTO')));
		foreach ($rows as $index => $row)
		{
			$owner = $owners[$row['USER_ID']] ?? null;
			$row['ID'] = (int)$row['ID'];
			$row['USER_ID'] = (int)$row['USER_ID'];
			$row['SCOPES'] = (string)$row['SCOPES'] === '' ? [] : explode(',', (string)$row['SCOPES']);
			$row['IS_EXPIRED'] = $row['EXPIRES_AT']->getTimestamp() <= $this->now->getTimestamp();
			$row['OWNER_EXISTS'] = $owner !== null;
			$row['OWNER_ACTIVE'] = $owner !== null && $owner['ACTIVE'] === 'Y';
			$row['OWNER_NAME'] = $owner === null ? '' : \CUser::FormatName(\CSite::GetNameFormat(), $owner, true, false);
			$row['OWNER_AVATAR_ID'] = (int)($owner['PERSONAL_PHOTO'] ?? 0);
			$row['OWNER_AVATAR_SRC'] = $avatars[$row['OWNER_AVATAR_ID']] ?? null;
			$rows[$index] = $row;
		}

		return $rows;
	}

	/**
	 * One file query for the whole page instead of one per row; the size is the one the shared
	 * user cell renders.
	 *
	 * @return array<int, string> src by file id
	 */
	private function resizeAvatars(array $fileIds): array
	{
		$fileIds = array_values(array_unique(array_filter($fileIds)));
		if ($fileIds === [])
		{
			return [];
		}

		$avatars = [];
		$files = \CFile::GetList([], ['@ID' => implode(',', $fileIds)]);
		while ($file = $files->Fetch())
		{
			// GetList rows carry no SRC, and the kernel needs it when the image is already small enough.
			$file['SRC'] = \CFile::GetFileSRC($file);
			$preview = \CFile::ResizeImageGet($file, ['width' => 28, 'height' => 28], BX_RESIZE_IMAGE_EXACT, false, false, true);
			if (!empty($preview['src']))
			{
				$avatars[(int)$file['ID']] = (string)$preview['src'];
			}
		}

		return $avatars;
	}

	private function createQuery(): Query
	{
		return McpIssuedTokenTable::query()->where(clone $this->filter);
	}
}
