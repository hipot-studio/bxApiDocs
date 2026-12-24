<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;

/**
 * Field assembler for connected-by user display according to design.
 */
class ConnectedByFieldAssembler extends FieldAssembler
{
	private const DEFAULT_AVATAR_PATH = '/bitrix/js/aiassistant/mcp-connection-wizard/assets/empty-avatar.svg';

	protected function prepareRow(array $row): array
	{
		$authorization = $row['data']['authorization'] ?? [];

		$userId = (int) ($authorization['userId'] ?? 0);
		$displayName =
			(string) ($authorization['connectedBy']
			?? Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_NOT_CONNECTED'))
		;
		$avatarId = isset($authorization['avatarId']) ? (int) $authorization['avatarId'] : null;

		// A caller that has already resized avatars in a batch hands the ready src in.
		$avatarUrl = isset($authorization['avatarSrc']) ? (string)$authorization['avatarSrc'] : $this->getUserAvatar($avatarId);
		$avatarHtml = $this->buildAvatarHtml($avatarUrl);

		$nameClass = $userId ? 'mcp-server-user-name' : 'mcp-server-user-name-empty';

		$row['data']['connectedBy'] = sprintf(
			'<div class="mcp-server-user">'
				. '<div class="mcp-server-user-avatar">%s</div>'
				. '<div class="%s">%s</div>'
				. '</div>',
			$avatarHtml,
			HtmlFilter::encode($nameClass),
			HtmlFilter::encode($displayName)
		);

		return $row;
	}

	private function buildAvatarHtml(string $src): string
	{
		return sprintf('<img src="%s" alt="">', HtmlFilter::encode($src));
	}

	private function getUserAvatar(?int $avatarId): string
	{
		if (!$avatarId)
		{
			return self::DEFAULT_AVATAR_PATH;
		}

		$preview = \CFile::resizeImageGet(
			$avatarId,
			['width' => 28, 'height' => 28],
			BX_RESIZE_IMAGE_EXACT,
			false,
			false,
			true
		);

		return $preview['src'] ?? self::DEFAULT_AVATAR_PATH;
	}
}