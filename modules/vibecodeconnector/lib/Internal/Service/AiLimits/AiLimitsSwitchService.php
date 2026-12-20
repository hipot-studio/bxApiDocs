<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalMemberId;
use Bitrix\Vibecodeconnector\Internal\Service\Endpoint\BaseEndpointProvider;

final class AiLimitsSwitchService
{
	private const MODULE_ID = 'vibecodeconnector';
	private const OPTION_PREFIX = 'ai_limits_switch_';

	public function __construct(
		private ?AiLimitsClient $client = null,
		private readonly AiLimitsCache $cache = new AiLimitsCache(),
	)
	{
	}

	public function setCompany(bool $on): void
	{
		$this->send('company', $on);
	}

	public function setPersonal(bool $on): void
	{
		$this->send('personal', $on);
	}

	private function send(string $scope, bool $on): void
	{
		$version = $this->saveNextVersion($scope);
		$memberId = (new PortalMemberId())->get();
		if ($memberId === null)
		{
			throw new SystemException('AI limits switch was not confirmed: NO_MEMBER_ID');
		}

		$this->client ??= new AiLimitsClient((new BaseEndpointProvider())->getBaseUrl());
		$result = $this->client->setSwitch($memberId, $scope, $on, $version);
		if (!$result->isSuccess())
		{
			$codes = array_map(static fn (Error $error): string => (string)$error->getCode(), $result->getErrors());
			throw new SystemException('AI limits switch was not confirmed: ' . implode(', ', $codes));
		}

		$part = $result->getData()[$scope] ?? null;
		if (!is_array($part) || !is_bool($part['on'] ?? null) || !is_int($part['version'] ?? null))
		{
			throw new SystemException('Invalid AI limits switch response: PROTOCOL_ERROR');
		}
		$outcome = $part['outcome'] ?? null;
		if (in_array($outcome, ['OLDER', 'CONFLICT'], true))
		{
			throw new SystemException('AI limits switch was not confirmed: AI_LIMITS_SWITCH_' . $outcome);
		}
		if (!in_array($outcome, ['APPLIED', 'DUPLICATE'], true) || $part['on'] !== $on || $part['version'] !== $version)
		{
			throw new SystemException('Invalid AI limits switch response: PROTOCOL_ERROR');
		}

		// switch.set does not publish aiLimitsChanged; both parts are included in portal.get.
		$this->cache->invalidatePortal();
	}

	private function saveNextVersion(string $scope): int
	{
		$optionName = self::OPTION_PREFIX . $scope;
		$previous = (int)Option::get(self::MODULE_ID, $optionName, '0', '');
		$version = max((int)(new DateTime())->format('Uv'), $previous + 1);

		Option::set(self::MODULE_ID, $optionName, (string)$version);

		return $version;
	}
}
