<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Controller\Filter;

use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Main\Application;
use Bitrix\Main\Engine\ActionFilter\Base;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Closure;

class RemoteMcpSubscriptionFilter extends Base
{
	/**
	 * Public because the refusal of the feature filter is worded by these very phrases: one
	 * wording, one translation, and a rename here that the other filter has to follow.
	 */
	public const MARKETPLACE_SUBSCRIPTION_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_MARKETPLACE_SUBSCRIPTION_REQUIRED_MSGVER_1';
	public const PAID_SUBSCRIPTION_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_PAID_SUBSCRIPTION_REQUIRED';
	public const VIBE_PLUS_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_B24_SERVER_VIBE_PLUS_REQUIRED';

	private const RUSSIA_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_B24_SERVER_RUSSIA_REQUIRED';
	private const CIS_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_B24_SERVER_CIS_TARIFF_REQUIRED';
	private const UNAVAILABLE_MESSAGE_KEY = 'AIASSISTANT_REMOTE_MCP_B24_SERVER_UNAVAILABLE';
	private const HTTP_CODE_PAYMENT_REQUIRED = 402;

	private readonly Closure $accessProvider;
	private readonly Closure $regionProvider;

	// Legacy providers remain accepted for both positional and named release callers.
	public function __construct(
		?Closure $accessProvider = null,
		?Closure $marketplaceAvailableProvider = null,
		?Closure $regionProvider = null,
		?Closure $matrixEnabledProvider = null,
		?Closure $tariffLineAvailableProvider = null,
	)
	{
		parent::__construct();

		$this->accessProvider = $accessProvider
			?? static fn(): bool => RemoteMcpFeature::getInstance()->isBitrixMcpAvailableByTariff();
		$this->regionProvider = $regionProvider ?? static function (): string {
			if (!ModuleManager::isModuleInstalled('bitrix24') || !Loader::includeModule('bitrix24'))
			{
				return '';
			}

			return Application::getInstance()->getLicense()->getRegion() ?? '';
		};
	}

	public function onBeforeAction(Event $event)
	{
		$error = $this->getRefusalError();
		if ($error === null)
		{
			return null;
		}

		$this->addError($error);

		return new EventResult(EventResult::ERROR, null, null, $this);
	}

	public function getRefusalError(): ?Error
	{
		if (($this->accessProvider)())
		{
			return null;
		}

		return new Error(
			Loc::getMessage($this->getRefusalMessageKey()),
			self::HTTP_CODE_PAYMENT_REQUIRED,
		);
	}

	private function getRefusalMessageKey(): string
	{
		$region = strtolower(trim(($this->regionProvider)()));
		if ($region === 'ru')
		{
			return self::RUSSIA_MESSAGE_KEY;
		}

		if (RemoteMcpFeature::isBitrixMcpPaidRegion($region))
		{
			return self::CIS_MESSAGE_KEY;
		}

		if ($region !== '' && Loader::includeModule('bitrix24') && \CBitrix24::getAreaConfig($region) !== null)
		{
			return self::VIBE_PLUS_MESSAGE_KEY;
		}

		return self::UNAVAILABLE_MESSAGE_KEY;
	}
}
