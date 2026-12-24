<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;

/**
 * Field assembler for server name
 */
class NameFieldAssembler extends FieldAssembler
{
	/**
	 * Prepare row with server name display
	 */
	protected function prepareRow(array $row): array
	{
		$data = $row['data'] ?? [];

		$name = (string)($data['name'] ?? '');
		if ($name === '')
		{
			return $row;
		}

		$provider = (string)($data['provider'] ?? $name);
		$iconUrl = (string)($data['iconUrl'] ?? '');
		$authorizationName = (string)($data['authorization']['name'] ?? '');
		$isLocked = isset($data['availableActions']['isLocked']) && $data['availableActions']['isLocked'] === true;
		$lockReason = (string)($data['availableActions']['lockReason'] ?? '');
		$sliderCode = (string)($data['availableActions']['sliderCode'] ?? '');
		$sliderFeatureId = (string)($data['availableActions']['sliderFeatureId'] ?? '');

		$iconHtml = $this->buildIconHtml($iconUrl);
		$lockedHtml = $this->buildLockedHtml($isLocked, $lockReason, $sliderCode, $sliderFeatureId);
		$providerLabel = $this->getProviderLabel($authorizationName);
		$encodedName = $this->htmlEncode($name);
		$encodedProvider = $this->htmlEncode($providerLabel);

		$row['data']['name'] = <<<HTML
			<div class="mcp-server-name">
				$iconHtml
				<div class="mcp-server-info">
				<div class="mcp-server-title">{$encodedName}</div>
				<div class="mcp-server-provider">{$encodedProvider}</div>
				</div>
			</div>
			$lockedHtml
			HTML
		;

		return $row;
	}

	private function htmlEncode($string): string
	{
		return HtmlFilter::encode($string);
	}

	private function buildIconHtml(string $iconUrl): string
	{
		if ($iconUrl === '')
		{
			return '<div class="mcp-server-icon mcp-server-icon-default"></div>';
		}

		$urlEsc = HtmlFilter::encode($iconUrl);

		return '<div class="mcp-server-icon mcp-server-icon-image"><img src="' . $urlEsc . '" alt=""></div>';
	}

	/**
	 * The way out of the lock travels next to the reason: the client opens the slider by whichever
	 * of the two attributes came and never works the code out of the reason itself.
	 */
	private function buildLockedHtml(
		bool $isLocked,
		string $lockReason,
		string $sliderCode,
		string $sliderFeatureId,
	): string
	{
		if (!$isLocked)
		{
			return '';
		}

		$attributes = $this->buildDataAttribute('data-lock-reason', $lockReason)
			. $this->buildDataAttribute('data-slider-code', $sliderCode)
			. $this->buildDataAttribute('data-slider-feature-id', $sliderFeatureId);

		return '<div class="mcp-server-item-indicator--locked"' . $attributes . '><div class="ui-icon-set --lock-l"></div></div>';
	}

	private function buildDataAttribute(string $name, string $value): string
	{
		return $value !== '' ? ' ' . $name . '="' . HtmlFilter::encode($value) . '"' : '';
	}

	private function getProviderLabel(string $authorizationName): string
	{
		return $authorizationName !== '' ? $authorizationName : Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_NAME_PLACEHOLDER');
	}
}