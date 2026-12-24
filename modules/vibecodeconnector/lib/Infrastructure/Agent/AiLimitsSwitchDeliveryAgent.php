<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Agent;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsSwitchService;

final class AiLimitsSwitchDeliveryAgent
{
	private const MODULE_ID = 'vibecodeconnector';
	public const INTERVAL = 60;

	public static function name(string $scope, bool $on, int $version, int $attempt, ?int $legacyNotBefore = null): string
	{
		$arguments = sprintf('%s,%d', $on ? 'true' : 'false', $attempt);
		if ($legacyNotBefore !== null)
		{
			$arguments .= ',' . $legacyNotBefore . ',$pPERIOD';
		}

		return self::prefix($scope, $version) . $arguments . ');';
	}

	public static function run(string $scope, int $version, bool $on, int $attempt, ?int $legacyNotBefore = null): string
	{
		ServiceLocator::getInstance()->get(AiLimitsSwitchService::class)
			->retry($scope, $on, $version, $attempt, $legacyNotBefore)
		;

		return '';
	}

	public static function backfillPersonal(): string
	{
		ServiceLocator::getInstance()->get(AiLimitsSwitchService::class)->backfillPersonal();

		return '';
	}

	public static function schedule(string $scope, bool $on, int $version, int $attempt, int $notBefore): string
	{
		$name = self::name($scope, $on, $version, $attempt);
		$id = \CAgent::AddAgent(
			$name,
			self::MODULE_ID,
			'N',
			self::INTERVAL,
			next_exec: DateTime::createFromTimestamp($notBefore)->toString(),
			existError: false,
		);
		if (!$id)
		{
			throw new SystemException('Cannot schedule the AI limits switch retry: ' . $scope);
		}

		return $name;
	}

	public static function isRegistered(string $name): bool
	{
		return \CAgent::GetList([], [
			'=NAME' => $name,
			'MODULE_ID' => self::MODULE_ID,
			'USER_ID' => 0,
			'ACTIVE' => 'Y',
			'IS_PERIOD' => 'N',
		])->Fetch() !== false;
	}

	public static function cancel(string $name): void
	{
		\CAgent::RemoveAgent($name, self::MODULE_ID);
	}

	public static function cancelVersion(string $scope, int $version): void
	{
		$prefix = self::prefix($scope, $version);
		$agents = \CAgent::GetList([], ['NAME' => $prefix . '%', 'MODULE_ID' => self::MODULE_ID, 'USER_ID' => 0]);
		while ($row = $agents->Fetch())
		{
			\CAgent::Delete((int)$row['ID']);
		}
	}

	private static function prefix(string $scope, int $version): string
	{
		return self::class . '::run(' . var_export($scope, true) . ',' . $version . ',';
	}
}
