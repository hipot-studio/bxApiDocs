<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\AiAssistant\DataProviders\UserProvider;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\AiAssistant\Integrations\HumanResources\DepartmentService;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingCollection;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpAuthSharingDto;
use Bitrix\AiAssistant\RemoteMcp\Dto\McpRecipientsByTypeDto;
use Bitrix\AiAssistant\RemoteMcp\Enum\SharingEntityType;
use Bitrix\AiAssistant\RemoteMcp\Service\SharingService;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;

/**
 * Field assembler for access info according to Figma design
 */
class AccessToFieldAssembler extends FieldAssembler
{
	private const MAX_VISIBLE_AVATARS = 4;
	private const MAX_TEXT_LENGTH = 10;
	private const AVATAR_SIZE = 20;
	private const ASSETS_PATH = '/bitrix/js/aiassistant/mcp-connection-wizard/assets/';

	/**
	 * Prepare all rows using a batch lookup of sharing recipients
	 */
	public function prepareRows(array $rowList): array
	{
		$sharingCollectionsByAuthId = $this->getSharingCollectionsByAuthId($rowList);

		foreach ($rowList as &$row)
		{
			$row = $this->prepareRowWithSharing($row, $sharingCollectionsByAuthId);
		}

		return $rowList;
	}

	protected function prepareRow(array $row): array
	{
		return $this->prepareRowWithSharing($row, []);
	}

	/**
	 * @param array<int, McpAuthSharingCollection> $sharingCollectionsByAuthId
	 */
	private function prepareRowWithSharing(array $row, array $sharingCollectionsByAuthId): array
	{
		$currentUser = User::getInstance();
		$userId = (int)($currentUser?->getId() ?? 0);
		$isAdmin = $this->isAdmin($userId, $currentUser);
		$isAuthorized = (bool)($row['data']['isAuthorized'] ?? false);
		$authorizationId = $this->getAuthorizationId($row);

		$sharingCollection =
			$isAuthorized && $authorizationId > 0
			? ($sharingCollectionsByAuthId[$authorizationId] ?? new McpAuthSharingCollection())
			: new McpAuthSharingCollection()
		;

		$row['data']['accessTo'] =
			$isAdmin
			? $this->renderAdminRow($row, $isAuthorized, $sharingCollection)
			: $this->renderUserRow($row, $isAuthorized, $sharingCollection)
		;

		return $row;
	}

	/**
	 * @param array $rowList
	 * @return array<int, McpAuthSharingCollection>
	 */
	private function getSharingCollectionsByAuthId(array $rowList): array
	{
		$authorizationIds = [];
		foreach ($rowList as $row)
		{
			if (!(bool)($row['data']['isAuthorized'] ?? false))
			{
				continue;
			}

			$authorizationId = $this->getAuthorizationId($row);
			if ($authorizationId > 0)
			{
				$authorizationIds[$authorizationId] = $authorizationId;
			}
		}

		if ($authorizationIds === [])
		{
			return [];
		}

		$sharingService = ServiceLocator::getInstance()->get(SharingService::class);
		$userProvider = ServiceLocator::getInstance()->get(UserProvider::class);
		$sharingCollectionsByAuthId = $sharingService->getSharingRecipientsByOwnerAuthIds(
			array_values($authorizationIds),
		);
		$userIds = [];
		foreach ($sharingCollectionsByAuthId as $sharingCollection)
		{
			$userIds = [...$userIds, ...$sharingCollection->getUserSharings()->getEntityIds()];
		}
		$formatedUserNames = $userIds === []
			? []
			: $userProvider->getUserFormatedNames(array_values(array_unique($userIds)));

		foreach ($sharingCollectionsByAuthId as $authorizationId => $sharingCollection)
		{
			$sharingCollectionsByAuthId[$authorizationId] = $sharingCollection->enrichWithNames(
				$userProvider,
				$formatedUserNames,
			);
		}

		return $sharingCollectionsByAuthId;
	}

	private function getAuthorizationId(array $row): int
	{
		return (int)($row['data']['authorization']['id'] ?? 0);
	}

	private function renderAdminRow(
		array $row,
		bool $isAuthorized,
		McpAuthSharingCollection $authSharingCollection
	): string
	{
		$serverInfo = is_array($row['data']) ? $row['data'] : [];
		if (!$isAuthorized)
		{
			return $this->buildImg(self::ASSETS_PATH . 'access-empty.svg');
		}

		$canEdit = (bool)($row['data']['availableActions']['canEdit'] ?? false);
		$onClick = $this->buildOnClickHandler($serverInfo, $canEdit);

		return $this->buildAccessHtml($this->getMcpRecipientsTypeDtoFromCollection($authSharingCollection), $onClick);
	}

	private function getMcpRecipientsTypeDtoFromCollection(
		McpAuthSharingCollection $mcpAuthSharingCollection
	): McpRecipientsByTypeDto
	{
		return McpRecipientsByTypeDto::createFromCollection($mcpAuthSharingCollection);
	}

	private function renderUserRow(
		array $row,
		bool $isAuthorized,
		McpAuthSharingCollection $authSharingCollection
	): string
	{
		$serverInfo = is_array($row['data']) ? $row['data'] : [];
		$onClick = $this->buildOnClickHandler($serverInfo, true);

		if (!$isAuthorized)
		{
			return $this->buildImg(self::ASSETS_PATH . 'access-empty.svg');
		}

		$canEdit = (bool)($row['data']['availableActions']['canEdit'] ?? false);
		$onClick = $canEdit ? $onClick : 'return false;';

		return $this->buildAccessHtml($this->getMcpRecipientsTypeDtoFromCollection($authSharingCollection), $onClick);
	}

	private function buildOnClickHandler(array $serverData, bool $enabled): string
	{
		if (!$enabled)
		{
			return 'return false;';
		}

		return htmlspecialcharsbx(sprintf(
			"BX.AiAssistant.McpGrid.connect(%s); return false;",
			Json::encode([
				'mcpServerId' => $serverData['id'],
				'authId' => $serverData['authorization']['id'] ?? null,
			])
		), ENT_QUOTES);
	}

	private function buildAccessHtml(McpRecipientsByTypeDto $groupedRecipients, string $onClick): string
	{
		$htmlParts = [];

		foreach ($groupedRecipients->others as $recipient)
		{
			$htmlParts[] = $this->buildAccessButton($recipient, $onClick);
		}

		if (!empty($groupedRecipients->departments))
		{
			$htmlParts[] = $this->buildDepartmentGroupButton($groupedRecipients->departments, $onClick);
		}

		if (!empty($groupedRecipients->users))
		{
			$htmlParts[] = $this->buildUserGroupButton($groupedRecipients->users, $onClick);
		}

		return '<div class="mcp-server-access-group">' . implode('', $htmlParts) . '</div>';
	}

	private function buildAccessButton(McpAuthSharingDto $sharing, string $onClick): string
	{
		$iconSvg = $this->getIconImg($sharing);
		$text = $this->getDisplayText($sharing);
		$cssClass = $this->getAccessCssClass($onClick);

		return sprintf(
			'<div class="%s" onclick="%s">
				<div class="mcp-server-access-icon">%s</div>
				<div class="mcp-server-access-text">%s</div>
				<div class="mcp-server-access-dropdown"></div>
			</div>',
			$cssClass,
			$onClick,
			$iconSvg,
			HtmlFilter::encode($text)
		);
	}

	private function buildUserGroupButton(array $users, string $onClick): string
	{
		$count = count($users);
		$maxVisible = min(self::MAX_VISIBLE_AVATARS, $count);
		$avatarsHtml = $this->buildAvatarGroupHtml($users, $maxVisible);
		$plusCount = ($count > $maxVisible) ? '+' . ($count - $maxVisible) : '';
		$text =
			(($count === 1) && ($users[0] instanceof McpAuthSharingDto))
			? $this->getUserName($users[0])
			:  $plusCount
		;
		$cssClass = $this->getAccessCssClass($onClick);
		$paddingStyle =
			($count > 1)
			? 'width:' . (17 * $maxVisible) . 'px;padding-right: 6px'
			: ''
		;
		$style = sprintf(
			'display:flex;align-items:center;%s',
			$paddingStyle
		);

		return sprintf(
			'<div class="%s" onclick="%s">
				<div class="mcp-server-access-icon" style="%s">%s</div>
				<div class="mcp-server-access-text">&nbsp;%s</div>
				<div class="mcp-server-access-dropdown"></div>
			</div>',
			$cssClass,
			$onClick,
			$style,
			$avatarsHtml,
			HtmlFilter::encode($text)
		);
	}

	private function buildAvatarGroupHtml(array $users, int $maxVisible): string
	{
		$avatars = [];

		for ($i = 0; $i < $maxVisible; $i++)
		{
			$avatarSrc = HtmlFilter::encode($this->getUserAvatarSrc($users[$i]));

			$avatars[] = sprintf(
				'<img src="%s" alt="" class="%s">',
				$avatarSrc,
				($i === 0) ? 'mcp-user-img' : 'mcp-group-user-img'
			);
		}

		return implode('', $avatars);
	}

	private function buildDepartmentGroupButton(array $departments, string $onClick): string
	{
		$departmentNamesById = ServiceLocator::getInstance()
			->get(DepartmentService::class)
			->getDepartmentNames(array_map(
				static fn(McpAuthSharingDto $department): int => (int)$department->entityId,
				$departments,
			))
		;

		$departmentNames = array_map(
			static fn(McpAuthSharingDto $department): string =>
				$departmentNamesById[(int)$department->entityId] ?? '',
			$departments
		);

		$cssClass = $this->getAccessCssClass($onClick);
		$text = $this->truncateText(implode(', ', $departmentNames), 14);
		if (count($departmentNames) > 1)
		{
			$text .= ' +' . (count($departments) - 1);
		}

		return sprintf(
			'<div class="%s" onclick="%s">
				<div class="mcp-server-access-icon">%s</div>
				<div class="mcp-server-access-text">%s</div>
				<div class="mcp-server-access-dropdown"></div>
			</div>',
			$cssClass,
			$onClick,
			$this->getDepartmentIconSvg(),
			HtmlFilter::encode($text)
		);
	}

	private function getAccessCssClass(string $onClick): string
	{
		return $onClick === 'return false;'
			? 'mcp-server-access mcp-server-access--disabled'
			: 'mcp-server-access';
	}

	private function getIconImg(McpAuthSharingDto $sharing): string
	{
		return match($sharing->entityType)
		{
			SharingEntityType::AllUsers => $this->buildImg(self::ASSETS_PATH . 'all-users-icon.svg'),
			SharingEntityType::Department => $this->getDepartmentIconSvg(),
			SharingEntityType::User => $this->buildImg(
				HtmlFilter::encode($this->getUserAvatarSrc($sharing)),
				'',
				'border-radius: 19px'
			),
		};
	}

	private function isAdmin(int $userId, ?\CUser $user): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (Loader::includeModule('bitrix24'))
		{
			return \CBitrix24::isPortalAdmin($userId);
		}

		return $user?->isAdmin() ?? false;
	}

	private function getDisplayText(McpAuthSharingDto $sharing): string
	{
		return match($sharing->entityType)
		{
			SharingEntityType::AllUsers => Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACCESS_ALL_USERS'),
			SharingEntityType::Department => $this->getDepartmentName($sharing->entityId),
			SharingEntityType::User => $this->getUserName($sharing),
		};
	}

	private function buildImg(string $src, string $alt = '', string $style = ''): string
	{
		return sprintf(
			'<img src="%s" alt="%s" style="%s">',
			htmlspecialcharsbx($src, ENT_QUOTES),
			htmlspecialcharsbx($alt, ENT_QUOTES),
			htmlspecialcharsbx($style, ENT_QUOTES)
		);
	}

	private function getDepartmentIconSvg(): string
	{
		return $this->buildImg(self::ASSETS_PATH . 'department-icon.svg');
	}

	private function getUserAvatarSrc(McpAuthSharingDto $sharingDto): string
	{
		if (!$sharingDto->avatarId)
		{
			return self::ASSETS_PATH . 'empty-avatar-blue.svg';
		}

		$preview = \CFile::resizeImageGet(
			$sharingDto->avatarId,
			['width' => self::AVATAR_SIZE, 'height' => self::AVATAR_SIZE],
			BX_RESIZE_IMAGE_EXACT,
			false,
			false,
			true
		);

		return $preview['src'] ?? '';
	}

	private function getUserName(McpAuthSharingDto $sharing): string
	{
		return $this->truncateText($sharing->name);
	}

	private function getDepartmentName(int $departmentId, bool $truncate = true): string
	{
		$departmentName = ServiceLocator::getInstance()
			->get(DepartmentService::class)
			->getDepartmentName($departmentId) ?? ''
		;

		return $truncate ? $this->truncateText($departmentName) : $departmentName;
	}

	private function truncateText(string $text, int $maxLength = self::MAX_TEXT_LENGTH): string
	{
		return mb_strlen($text) > $maxLength
			? mb_substr($text, 0, $maxLength) . '...'
			: $text;
	}
}
