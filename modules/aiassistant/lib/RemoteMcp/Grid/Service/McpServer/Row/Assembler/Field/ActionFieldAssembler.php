<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\Main\Context;
use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\UI\Buttons\Button;
use Bitrix\UI\Buttons\Color;

/**
 * Field assembler for authorization.name
 */
class ActionFieldAssembler extends FieldAssembler
{
	protected function prepareRow(array $row): array
	{
		$serverData = is_array($row['data']) ? $row['data'] : [];
		$availableActions =
			(isset($serverData['availableActions']) && is_array($serverData['availableActions']))
			? $serverData['availableActions']
			: []
		;

		$isLocked = (bool) ($availableActions['isLocked'] ?? false);

		$formattedConnectionDate = $this->formatDateString(
			empty($serverData['updatedAt'])
				? ($serverData['createdAt'] ?? null)
				: ($serverData['updatedAt'] ?? null)
		);

		$row['data']['action'] =
			($formattedConnectionDate === '')
			? $this->createConnectButton($serverData, $isLocked)->render()
			: $formattedConnectionDate
		;

		return $row;
	}

	private function buildOnClick(array $serverInfo): string
	{
		$payload = Json::encode([
			'mcpServerId' => $serverInfo['id'] ?? null,
			'authId' => null,
		]);

		return "BX.AiAssistant.McpGrid.connect({$payload}); return false;";
	}

	private function createConnectButton(array $serverInfo, bool $isLocked): Button
	{
		$button = new Button();
		$button->setText(Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACTION_CONNECT_BTN'));
		$button->setColor(Color::SUCCESS);
		$button->setAirDesign(true);
		$button->addClass('mcp-action-connect-button');
		$button->addAttribute('onclick', $this->buildOnClick($serverInfo));

		if ($isLocked)
		{
			$button->setDisabled(true);
		}

		return $button;
	}

	private function formatDateString(mixed $dateString): string
	{
		if (!is_string($dateString) || $dateString === '')
		{
			return '';
		}

		$timestamp = strtotime($dateString);
		if ($timestamp === false)
		{
			return '';
		}

		$dateTime = DateTime::createFromTimestamp($timestamp);
		$dateTime->toUserTime();
		$userTimestamp = $dateTime->getTimestamp();

		return FormatDate($this->getHumanDateFormat($userTimestamp), $userTimestamp);
	}

	private function getHumanDateFormat(int $timestamp): string
	{
		$culture = $this->getCurrentCulture();
		if ($culture === null)
		{
			return '';
		}

		if (date('Y') !== date('Y', $timestamp))
		{
			return $culture->getLongDateFormat();
		}

		return $culture->getDayMonthFormat() . ', H:i';
	}

	private function getCurrentCulture(): ?Context\Culture
	{
		return Context::getCurrent()?->getCulture();
	}
}