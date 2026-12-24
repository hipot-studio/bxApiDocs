<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Service\Embed;

use Bitrix\Main\HttpResponse;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\Vibecodeconnector\Internal\Dto\Embed\SignedFormPayload;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\CoworkConnectGate;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\CoworkConnectState;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedCoworkAdminSettings;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedCreateGuard;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedCreateSettings;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedOpenPayloadBuilder;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedView;
use Bitrix\Vibecodeconnector\Internal\Service\Embed\EmbedViewSwitch;

final class EmbedOpenLayoutService
{
	private const ERROR_BUILD_FAILED = 'BUILD_FAILED';
	private const ERROR_BAD_VIEW = 'BAD_VIEW';
	private const ERROR_CREATE_DISABLED = 'CREATE_DISABLED';
	private const ERROR_SCREEN_DISABLED = 'SCREEN_DISABLED';

	private const SURFACE = 'embed-create';

	private readonly EmbedViewSwitch $viewSwitch;

	public function __construct(
		private readonly EmbedCreateGuard $guard = new EmbedCreateGuard(),
		private readonly EmbedCreateSettings $settings = new EmbedCreateSettings(),
		private readonly EmbedOpenPayloadBuilder $payloadBuilder = new EmbedOpenPayloadBuilder(),
		private readonly SignedFormRenderer $renderer = new SignedFormRenderer(self::SURFACE),
		EmbedCoworkAdminSettings $coworkAdminSettings = new EmbedCoworkAdminSettings(),
		private readonly CoworkConnectGate $connectGate = new CoworkConnectGate(),
	) {
		$this->viewSwitch = new EmbedViewSwitch($settings, $coworkAdminSettings);
	}

	public function render(string $view, int $userId, ?string $initialPrompt = null): string
	{
		return $this->open($view, $userId, $initialPrompt)['html'];
	}

	public function renderPageResponse(int $userId): HttpResponse
	{
		$layout = $this->open(EmbedView::CreateHub->value, $userId);
		$origin = Json::encode($layout['origin']);
		$html = $layout['html'];
		$response = new HttpResponse();
		$response->addHeader('Content-Type', 'text/html; charset=UTF-8');
		$response->addHeader('Cache-Control', 'private, no-store');
		$response->addHeader('Content-Security-Policy', "frame-ancestors 'none'");
		$response->setContent(<<<HTML
			<!DOCTYPE html>
			<html>
			<head>
				<meta charset="UTF-8">
				<meta name="viewport" content="width=device-width, initial-scale=1">
				<style>html,body{height:100%;margin:0}</style>
			</head>
			<body>
				{$html}
				<script>
				(function() {
					const origin = {$origin};
					const iframe = document.querySelector('iframe');
					if (!origin || !iframe)
					{
						return;
					}

					const messages = {
						CLOSE: 'vibe:embed-close',
						OPEN_TARIFF: 'vibe:open-tariff',
						OPEN_TARIFF_ACK: 'vibe:open-tariff-ack',
					};
					let attachedBridge = null;

					window.addEventListener('message', function(event) {
						if (event.origin !== origin || event.source !== iframe.contentWindow)
						{
							return;
						}

						const type = event.data && event.data.type;
						const bridge = window.BXNativeBridge;
						if ((type === messages.CLOSE || type === messages.OPEN_TARIFF)
							&& bridge && typeof bridge.sendEvent === 'function')
						{
							bridge.sendEvent(type, {});
						}
					});

					function attachBridge()
					{
						const bridge = window.BXNativeBridge;
						if (!bridge || bridge === attachedBridge || typeof bridge.onReceiveEvent !== 'function')
						{
							return;
						}

						attachedBridge = bridge;
						bridge.onReceiveEvent(function(event) {
							const type = typeof event === 'string'
								? event
								: event && (event.eventType || event.type || event.name || (event.data && event.data.type));
							if (type === messages.OPEN_TARIFF_ACK)
							{
								iframe.contentWindow.postMessage({ type: messages.OPEN_TARIFF_ACK }, origin);
							}
						});
					}

					attachBridge();
					document.addEventListener('BXNativeBridgeReady', attachBridge);
					window.addEventListener('BXNativeBridgeReady', attachBridge);
				})();
				</script>
			</body>
			</html>
			HTML);

		return $response;
	}

	public function open(string $view, int $userId, ?string $initialPrompt = null): array
	{
		$error = $this->resolveError($view, $userId);
		if ($error !== null)
		{
			return $this->errorResult($error, $view);
		}

		$embedView = EmbedView::from($view);
		$connectCard = $this->renderConnectCard($embedView);
		if ($connectCard !== null)
		{
			return ['html' => $connectCard, 'origin' => ''];
		}

		$payload = $this->buildPayload($embedView, $userId, $initialPrompt);

		return $payload === null
			? $this->errorResult(self::ERROR_BUILD_FAILED, $view)
			: ['html' => $this->renderer->renderForm($payload), 'origin' => $payload->origin()];
	}

	private function renderConnectCard(EmbedView $view): ?string
	{
		$state = $this->connectGate->state($view);

		return $state === CoworkConnectState::Frame
			? null
			: (new CoworkConnectCardRenderer())->render($state, $this->connectGate->baseUrl())
		;
	}

	private function errorResult(string $code, string $view): array
	{
		return ['html' => $this->renderer->renderError(...$this->errorParams($code, $view)), 'origin' => ''];
	}

	private function resolveError(string $view, int $userId): ?string
	{
		$embedView = EmbedView::tryFrom($view);

		if ($embedView === null)
		{
			return $this->settings->isEnabled() ? self::ERROR_BAD_VIEW : self::ERROR_CREATE_DISABLED;
		}

		if (!$this->viewSwitch->isEnabled($embedView))
		{
			return in_array($embedView, [EmbedView::CoworkPersonal, EmbedView::CoworkAdmin], true)
				? self::ERROR_SCREEN_DISABLED
				: self::ERROR_CREATE_DISABLED
			;
		}

		return $this->guard->resolveErrorCode($embedView, $userId);
	}

	private function buildPayload(EmbedView $view, int $userId, ?string $initialPrompt): ?SignedFormPayload
	{
		try
		{
			return $this->payloadBuilder->build($view, $userId, $initialPrompt);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * @return array{string, string, string}
	 */
	private function errorParams(string $code, string $view): array
	{
		$scope = in_array(EmbedView::tryFrom($view), [EmbedView::CoworkPersonal, EmbedView::CoworkAdmin], true)
			? 'SCREEN'
			: 'CREATE'
		;

		return [
			$code,
			(string)Loc::getMessage('VIBECODECONNECTOR_EMBED_' . $scope . '_ERROR_TITLE'),
			(string)(
				Loc::getMessage('VIBECODECONNECTOR_EMBED_' . $scope . '_ERROR_' . $code)
				?: Loc::getMessage('VIBECODECONNECTOR_EMBED_CREATE_ERROR_' . $code)
				?: Loc::getMessage('VIBECODECONNECTOR_EMBED_' . $scope . '_ERROR_DEFAULT')
			),
		];
	}
}
