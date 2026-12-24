<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Provider;

use Bitrix\AiAssistant\McpToken\Agent\McpTokenCleanerAgent;
use Bitrix\AiAssistant\McpToken\Service\TokenService;
use Bitrix\AiAssistant\Model\McpTokenTable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\UserTable;

/** Box rows for the shared connection grid, answering the same calls as the cloud provider. */
final class BoxMcpTokenRowSource
{
	/** Sort field of the shared grid -> column of the box table. */
	private const SORT_COLUMNS = [
		'TITLE' => 'TITLE',
		'USER_ID' => 'USER_ID',
		'CREATED_AT' => 'DATE_CREATE',
		'LAST_ACTIVITY_AT' => 'LAST_USED_AT',
		'EXPIRES_AT' => 'EXPIRES_AT',
	];

	private readonly int $viewerId;
	private readonly DateTime $now;
	private ConditionTree $filter;
	private ?bool $connectionAvailable = null;

	public function __construct(array $filter = [], ?int $connectionId = null)
	{
		$this->viewerId = (int)CurrentUser::get()->getId();
		$this->now = new DateTime();
		// A revoked box connection keeps its row instead of being deleted, so it is excluded here;
		// an expired one stays visible for the retention window of the cleaner agent, and a
		// connection issued without a term (EXPIRES_AT IS NULL) never leaves the list.
		$this->filter = Query::filter()
			->whereNull('REVOKED_AT')
			->where(
				Query::filter()
					->logic('or')
					->whereNull('EXPIRES_AT')
					->where('EXPIRES_AT', '>=', (clone $this->now)->add('-' . McpTokenCleanerAgent::RETENTION_DAYS . ' days'))
			)
		;
		// The same portal-admin answer the shared filter and row actions of this grid already use.
		$isAdmin = McpTokenGridProvider::isCurrentUserAdmin();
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
			$column = is_string($field) ? (self::SORT_COLUMNS[$field] ?? null) : null;
			if ($column !== null && is_string($direction))
			{
				$direction = strtoupper($direction);
				if (in_array($direction, ['ASC', 'DESC'], true))
				{
					$sorting[$column] = $direction;
				}
			}
		}
		$sorting = ($sorting ?: ['DATE_CREATE' => 'DESC']) + ['ID' => 'DESC'];

		$pageSize = $pagination->getPageSize();
		$pagination->allowAllRecords(false);
		$pagination->setPageSize(in_array($pageSize, [5, 10, 20, 50, 100], true) ? $pageSize : 20);
		$pagination->setCurrentPage(max(1, min($pagination->getCurrentPage(), max(1, $pagination->getPageCount()))));

		$fetched = $this->createQuery()
			->setSelect(['ID', 'USER_ID', 'TITLE', 'ACCESS_SNAPSHOT', 'DATE_CREATE', 'LAST_USED_AT', 'EXPIRES_AT'])
			->setOrder($sorting)
			->setLimit($pagination->getLimit())
			->setOffset($pagination->getOffset())
			->fetchAll()
		;
		if ($fetched === [])
		{
			return [];
		}

		$owners = UserTable::query()
			->setSelect(['ID', 'ACTIVE', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN', 'PERSONAL_PHOTO'])
			->whereIn('ID', array_unique(array_column($fetched, 'USER_ID')))
			->fetchAll()
		;
		$owners = array_column($owners, null, 'ID');
		$avatars = $this->resizeAvatars(array_map('intval', array_column($owners, 'PERSONAL_PHOTO')));

		$rows = [];
		foreach ($fetched as $fetchedRow)
		{
			$userId = (int)$fetchedRow['USER_ID'];
			$owner = $owners[$userId] ?? null;
			$avatarId = (int)($owner['PERSONAL_PHOTO'] ?? 0);
			$rows[] = [
				'ID' => (int)$fetchedRow['ID'],
				'USER_ID' => $userId,
				'TITLE' => (string)$fetchedRow['TITLE'],
				// Codes of the snapshot taken at issue time, never the current catalog; the strict
				// reading of the column stays in the token service alone.
				'SCOPES' => array_keys(TokenService::decodeAccessSnapshot($fetchedRow['ACCESS_SNAPSHOT'] ?? null)),
				'CREATED_AT' => $fetchedRow['DATE_CREATE'],
				'LAST_ACTIVITY_AT' => $fetchedRow['LAST_USED_AT'],
				'EXPIRES_AT' => $fetchedRow['EXPIRES_AT'],
				// A connection without a term never expires.
				'IS_EXPIRED' => $fetchedRow['EXPIRES_AT'] instanceof DateTime
					&& $fetchedRow['EXPIRES_AT']->getTimestamp() <= $this->now->getTimestamp(),
				'OWNER_EXISTS' => $owner !== null,
				'OWNER_ACTIVE' => $owner !== null && $owner['ACTIVE'] === 'Y',
				'OWNER_NAME' => $owner === null ? '' : \CUser::FormatName(\CSite::GetNameFormat(), $owner, true, false),
				'OWNER_AVATAR_ID' => $avatarId,
				'OWNER_AVATAR_SRC' => $avatars[$avatarId] ?? null,
			];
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
		return McpTokenTable::query()->where(clone $this->filter);
	}
}
