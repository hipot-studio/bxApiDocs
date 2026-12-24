<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp;

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Contract\Arrayable;

class Agreement implements Arrayable
{
	public function getTitle(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_RISK_CONFIRMATION_TITLE') ?? '';
	}

	public function getDataExchangeItem(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_RISK_CONFIRMATION_ITEM_1') ?? '';
	}

	public function getSecurityConcernItem(): string
	{
		$link = $this->getMcpDisclaimerLink();

		return Loc::getMessage('AIASSISTANT_MCP_RISK_CONFIRMATION_ITEM_2', [
			'#LINK_START#' => '<a href="'. $link .'" target="_blank">',
			'#LINK_END#' => '</a>',
		]) ?? '';
	}

	public function getDisconnectInfoItem(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_RISK_CONFIRMATION_ITEM_3') ?? '';
	}

	public function getDisclaimer(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_RISK_CONFIRMATION_DISCLAIMER') ?? '';
	}

	public function getCompiledText(): string
	{
		return $this->getDataExchangeItem() . '<br/>'
			. $this->getSecurityConcernItem() . '<br/>'
			. $this->getDisconnectInfoItem() . '<br/>'
			. $this->getDisclaimer()
		;
	}

	public function toArray(): array
	{
		return [
			'title' => $this->getTitle(),
			'dataExchangeItem' => $this->getDataExchangeItem(),
			'securityConcernItem' => $this->getSecurityConcernItem(),
			'disconnectInfoItem' => $this->getDisconnectInfoItem(),
			'disclaimer' => $this->getDisclaimer(),
		];
	}

	private function getMcpDisclaimerLink(): string
	{
		$region = Application::getInstance()->getLicense()->getRegion();

		return
			in_array($region, ['ru', 'by', 'kz', 'uz'], true)
				? 'https://www.bitrix24.ru/about/mcpdisclaimer.php'
				: 'https://www.bitrix24.com/terms/mcp-disclaimer.php'
			;
	}
}
