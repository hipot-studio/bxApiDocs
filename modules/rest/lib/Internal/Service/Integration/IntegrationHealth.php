<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Type\Date;
use Bitrix\Rest\APAuth\PasswordTable;
use Bitrix\Rest\AppTable;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Internal\Entity\Integration\ProblemType;
use Bitrix\Rest\Internal\Service\IncomingWebhook\ExpirationChecker;

/**
 * Finds integration parts that no longer work: the incoming webhook and the application.
 * Works on an integration row with PASSWORD_DATA_* and APPLICATION_DATA_* fields,
 * the shape returned by \Bitrix\Rest\Preset\Provider::getIntegration().
 */
final class IntegrationHealth
{
	private const WEBHOOK_KEYS = [
		'PASSWORD_DATA_ID',
		'PASSWORD_DATA_ACTIVE',
		'PASSWORD_DATA_DATE_EXPIRE',
	];
	private const APPLICATION_KEYS = [
		'APPLICATION_DATA_ID',
		'APPLICATION_DATA_ACTIVE',
		'APPLICATION_DATA_INSTALLED',
	];
	private const REINSTALL_KEYS = [
		'APPLICATION_DATA_URL_INSTALL',
		'APPLICATION_DATA_INSTALL_COMPLETION_MODE',
		'APPLICATION_DATA_INSTALLED',
	];

	/**
	 * Returns the problems of the integration parts in use; empty when every part works.
	 * PASSWORD_DATA_* keys are required when PASSWORD_ID is set, APPLICATION_DATA_* keys
	 * when the application or the widget is enabled and APP_ID is set.
	 *
	 * @param array{
	 *     PASSWORD_ID?: int|string|null,
	 *     PASSWORD_DATA_ID?: int|string|null,
	 *     PASSWORD_DATA_ACTIVE?: string|null,
	 *     PASSWORD_DATA_DATE_EXPIRE?: Date|null,
	 *     APP_ID?: int|string|null,
	 *     APPLICATION_NEEDED?: string|null,
	 *     WIDGET_NEEDED?: string|null,
	 *     APPLICATION_DATA_ID?: int|string|null,
	 *     APPLICATION_DATA_ACTIVE?: string|null,
	 *     APPLICATION_DATA_INSTALLED?: string|null,
	 *     ...
	 * } $integration
	 * @return ProblemType[]
	 * @throws ArgumentException When a required key is missing.
	 */
	public static function getProblems(array $integration): array
	{
		return array_values(array_filter(
			[
				self::getWebhookProblem($integration),
				self::getApplicationProblem($integration),
			],
			static fn(?ProblemType $problem): bool => $problem !== null,
		));
	}

	/**
	 * Returns the expiration date of the integration webhook; null when the webhook does not expire.
	 */
	public static function getWebhookExpireDate(array $integration): ?Date
	{
		$expireDate = $integration['PASSWORD_DATA_DATE_EXPIRE'] ?? null;

		return $expireDate instanceof Date ? $expireDate : null;
	}

	/**
	 * Tells whether the integration card offers to reinstall the application: the application has an install URL,
	 * or it completes installation immediately and is not installed. Mirrors the reinstall button condition
	 * of the rest.integration.edit template.
	 *
	 * @throws ArgumentException When a required key is missing.
	 */
	public static function canReinstallApplication(array $integration): bool
	{
		self::ensureKeys($integration, self::REINSTALL_KEYS);

		if (!empty($integration['APPLICATION_DATA_URL_INSTALL']))
		{
			return true;
		}

		$completionMode = AppInstallCompletionMode::tryFrom(
			(string)$integration['APPLICATION_DATA_INSTALL_COMPLETION_MODE'],
		) ?? AppInstallCompletionMode::Immediate;

		return $completionMode === AppInstallCompletionMode::Immediate
			&& $integration['APPLICATION_DATA_INSTALLED'] !== AppTable::INSTALLED
		;
	}

	private static function getWebhookProblem(array $integration): ?ProblemType
	{
		if ((int)($integration['PASSWORD_ID'] ?? 0) <= 0)
		{
			return null;
		}

		self::ensureKeys($integration, self::WEBHOOK_KEYS);

		if ((int)$integration['PASSWORD_DATA_ID'] <= 0)
		{
			return ProblemType::WebhookDeleted;
		}

		$expireDate = self::getWebhookExpireDate($integration);
		if ($expireDate !== null && (new ExpirationChecker())->isExpired(['DATE_EXPIRE' => $expireDate]))
		{
			return ProblemType::WebhookExpired;
		}

		if ($integration['PASSWORD_DATA_ACTIVE'] === PasswordTable::INACTIVE)
		{
			return ProblemType::WebhookInactive;
		}

		return null;
	}

	private static function getApplicationProblem(array $integration): ?ProblemType
	{
		// An application switched off in the integration form is not a failure.
		$isApplicationUsed = ($integration['APPLICATION_NEEDED'] ?? null) === 'Y'
			|| ($integration['WIDGET_NEEDED'] ?? null) === 'Y'
		;
		if (!$isApplicationUsed || (int)($integration['APP_ID'] ?? 0) <= 0)
		{
			return null;
		}

		self::ensureKeys($integration, self::APPLICATION_KEYS);

		if ((int)$integration['APPLICATION_DATA_ID'] <= 0)
		{
			return ProblemType::ApplicationDeleted;
		}

		if ($integration['APPLICATION_DATA_ACTIVE'] === AppTable::INACTIVE)
		{
			return ProblemType::ApplicationInactive;
		}

		if ($integration['APPLICATION_DATA_INSTALLED'] === AppTable::NOT_INSTALLED)
		{
			return ProblemType::ApplicationNotInstalled;
		}

		return null;
	}

	/**
	 * @param string[] $keys
	 * @throws ArgumentException
	 */
	private static function ensureKeys(array $integration, array $keys): void
	{
		foreach ($keys as $key)
		{
			if (!array_key_exists($key, $integration))
			{
				throw new ArgumentException("The integration row has no {$key} key.", $key);
			}
		}
	}
}
