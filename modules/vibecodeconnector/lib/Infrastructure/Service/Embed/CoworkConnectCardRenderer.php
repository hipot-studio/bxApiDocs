<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Service\Embed;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Uri;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\CoworkConnectState;

final class CoworkConnectCardRenderer
{
	private const MESSAGE_PREFIX = 'VIBECODECONNECTOR_COWORK_CONNECT_CARD_';

	public function render(CoworkConnectState $state, string $baseUrl): string
	{
		$body = $state === CoworkConnectState::Connect
			? $this->connectBody($baseUrl)
			: $this->unavailableBody($state)
		;

		return sprintf(
			'<div class="vibecodeconnector-cowork-connect" data-vcc-cowork-connect-state="%s" style="padding:24px;">'
			. '<h3 style="margin:0 0 8px;">%s</h3>'
			. '%s'
			. '</div>',
			htmlspecialcharsbx($state->value),
			$this->message('TITLE'),
			$body,
		);
	}

	private function connectBody(string $baseUrl): string
	{
		return sprintf(
			'<p style="margin:0 0 16px;">%s</p>'
			. '<button type="button" class="ui-btn ui-btn-primary" data-vcc-cowork-connect'
			. ' data-vcc-cowork-connect-base-url="%s">%s</button>'
			. '<div role="alert" data-vcc-cowork-connect-error style="margin:12px 0 0;"></div>'
			. '%s',
			$this->message('HOST', ['#HOST#' => (new Uri($baseUrl))->getHost()]),
			htmlspecialcharsbx($baseUrl),
			$this->message('BUTTON'),
			$this->settingsLink(hidden: true),
		);
	}

	private function unavailableBody(CoworkConnectState $state): string
	{
		$reason = match ($state)
		{
			CoworkConnectState::EndpointNotStandard => 'ENDPOINT_NOT_STANDARD',
			CoworkConnectState::NotHttps => 'NOT_HTTPS',
			CoworkConnectState::DemoLicence => 'DEMO_LICENCE',
		};

		return sprintf(
			'<p style="margin:0 0 16px;">%s</p>%s',
			$this->message($reason),
			$this->settingsLink(hidden: false),
		);
	}

	private function settingsLink(bool $hidden): string
	{
		return sprintf(
			'<a%s data-vcc-cowork-connect-settings href="%s">%s</a>',
			$hidden ? ' hidden' : '',
			htmlspecialcharsbx('/bitrix/admin/settings.php?mid=vibecodeconnector&lang=' . Loc::getCurrentLang()),
			$this->message('SETTINGS_LINK'),
		);
	}

	private function message(string $code, array $replace = []): string
	{
		return htmlspecialcharsbx((string)Loc::getMessage(self::MESSAGE_PREFIX . $code, $replace));
	}
}
