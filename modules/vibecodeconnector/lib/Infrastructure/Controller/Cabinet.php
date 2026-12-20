<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\HttpResponse;
use Bitrix\Vibecodeconnector\Infrastructure\Controller\ActionFilter\CheckCatalogAvailability;
use Bitrix\Vibecodeconnector\Infrastructure\Service\Catalog\Cabinet\CabinetTransitionService;
use Bitrix\Vibecodeconnector\Infrastructure\Service\Catalog\Cabinet\CoworkDesktopTransitionService;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

final class Cabinet extends Controller
{
	private CabinetTransitionService $transitionService;
	private CoworkDesktopTransitionService $coworkDesktopService;

	public function init(): void
	{
		parent::init();
		$this->transitionService = new CabinetTransitionService();
		$this->coworkDesktopService = new CoworkDesktopTransitionService(
			availabilityService: ServiceLocator::getInstance()->get(AvailabilityService::class),
		);
	}

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();
		$configureActions['page'] = [
			'-prefilters' => [
				ActionFilter\Authentication::class,
				ActionFilter\Csrf::class,
				ActionFilter\HttpMethod::class,
			],
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET]),
				new ActionFilter\Authentication(true),
				new ActionFilter\Csrf(false),
				new CheckCatalogAvailability(
					ServiceLocator::getInstance()->get(AvailabilityService::class),
				),
			],
		];
		$configureActions['coworkDesktop'] = [
			'-prefilters' => [
				ActionFilter\Authentication::class,
				ActionFilter\HttpMethod::class,
				ActionFilter\Csrf::class,
			],
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_GET]),
				new ActionFilter\Csrf(false),
				new ActionFilter\Authentication(true),
			],
		];

		return $configureActions;
	}

	public function pageAction(CurrentUser $currentUser): HttpResponse
	{
		return $this->transitionService->renderPageResponse((int)$currentUser->getId());
	}

	public function coworkDesktopAction(CurrentUser $currentUser): HttpResponse
	{
		return $this->coworkDesktopService->renderResponse((int)$currentUser->getId());
	}
}
