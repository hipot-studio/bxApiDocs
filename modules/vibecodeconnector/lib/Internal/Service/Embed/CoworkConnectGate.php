<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Embed;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Context;
use Bitrix\Main\Service\MicroService\Client;
use Bitrix\Vibecodeconnector\Internal\Config\Feature\RegisterFromCoworkCard;
use Bitrix\Vibecodeconnector\Internal\Integration\Main\MainPortalFieldsProvider;
use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

class CoworkConnectGate
{
	public function __construct(
		private readonly BaseEndpointProvider $endpoints = new BaseEndpointProvider(),
		private readonly MainPortalFieldsProvider $portalFields = new MainPortalFieldsProvider(),
		private readonly PairingRepository $pairings = new PairingRepository(),
	) {
	}

	public function state(EmbedView $view): CoworkConnectState
	{
		if (!Feature::isEnabled(RegisterFromCoworkCard::class) || !$this->isBox())
		{
			return CoworkConnectState::Frame;
		}

		if ($this->isDemoKey())
		{
			return CoworkConnectState::DemoLicence;
		}

		if ($view !== EmbedView::CoworkAdmin || $this->isPaired())
		{
			return CoworkConnectState::Frame;
		}

		if (!in_array(rtrim($this->baseUrl(), '/'), $this->endpoints->getAvailableUrls(), true))
		{
			return CoworkConnectState::EndpointNotStandard;
		}

		if (!$this->isHttps())
		{
			return CoworkConnectState::NotHttps;
		}

		return CoworkConnectState::Connect;
	}

	public function baseUrl(): string
	{
		return $this->endpoints->getBaseUrl();
	}

	protected function isHttps(): bool
	{
		return Context::getCurrent()->getRequest()->isHttps();
	}

	protected function isDemoKey(): bool
	{
		return Application::getInstance()->getLicense()->isDemoKey();
	}

	protected function isBox(): bool
	{
		return $this->portalFields->getPortalType() === Client::TYPE_BOX;
	}

	protected function isPaired(): bool
	{
		return $this->pairings->hasAny();
	}
}
