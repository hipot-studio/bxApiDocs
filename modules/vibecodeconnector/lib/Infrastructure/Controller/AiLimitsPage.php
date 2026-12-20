<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller;

use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\HttpResponse;
use Bitrix\Main\Request;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\CompanyUsagePresenter;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsPageProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUsageProvider;

final class AiLimitsPage extends Controller
{
	private readonly AiLimitsPageProvider $pageProvider;

	public function __construct(
		?Request $request = null,
		?AiLimitsPageProvider $pageProvider = null,
		private ?AiLimitsUsageProvider $usageProvider = null,
	)
	{
		$this->pageProvider = $pageProvider ?? new AiLimitsPageProvider();
		parent::__construct($request);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(true),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET]),
		];
	}

	public function companyUsageAction(string $windowId): HttpResponse
	{
		$provider = $this->usageProvider ??= ServiceLocator::getInstance()->get(AiLimitsUsageProvider::class);
		$usage = $provider->forCompany($windowId);
		Context::getCurrent()->getResponse()->addHeader('Cache-Control', 'private, no-store');
		$response = $this->renderComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'POPUP_COMPONENT_NAME' => 'bitrix:vibecodeconnector.ai.limits.usage',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => [
					'WINDOW_ID' => $windowId,
					'INITIAL_USAGE' => (new CompanyUsagePresenter())->toArray($usage),
				],
				'USE_PADDING' => false,
				'PAGE_MODE' => true,
				'HIDE_TOOLBAR' => true,
				'PLAIN_VIEW' => true,
				'USE_UI_TOOLBAR' => 'N',
				'USE_UI_TOOLBAR_MARGIN' => false,
				'USE_BACKGROUND_CONTENT' => false,
			],
		);
		$response->addHeader('Content-Type', 'text/html; charset=UTF-8');
		$response->addHeader('Cache-Control', 'private, no-store');

		return $response;
	}

	public function companyAction(): HttpResponse
	{
		$view = $this->pageProvider->companyPage();
		Context::getCurrent()->getResponse()->addHeader('Cache-Control', 'private, no-store');

		$response = $this->renderComponent(
			'bitrix:ui.sidepanel.wrapper',
			'',
			[
				'POPUP_COMPONENT_NAME' => 'bitrix:vibecodeconnector.ai.limits.company',
				'POPUP_COMPONENT_TEMPLATE_NAME' => '',
				'POPUP_COMPONENT_PARAMS' => ['VIEW' => $view],
				'USE_PADDING' => false,
				'PAGE_MODE' => true,
				'HIDE_TOOLBAR' => false,
				'PLAIN_VIEW' => true,
				'USE_UI_TOOLBAR' => 'Y',
				'USE_BACKGROUND_CONTENT' => false,
			],
		);
		$response->addHeader('Content-Type', 'text/html; charset=UTF-8');
		$response->addHeader('Cache-Control', 'private, no-store');

		return $response;
	}
}
