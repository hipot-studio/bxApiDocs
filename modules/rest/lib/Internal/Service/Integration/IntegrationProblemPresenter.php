<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\Internal\Entity\Integration\ProblemType;

/**
 * Describes the integration problems found by IntegrationHealth in plain text.
 */
final class IntegrationProblemPresenter
{
	/**
	 * Returns a plain-text description of every integration problem; empty when every part works.
	 *
	 * @param array $integration Integration row in the shape described by IntegrationHealth::getProblems();
	 *     an application that is not installed also needs the keys of IntegrationHealth::canReinstallApplication().
	 * @return string[]
	 * @throws ArgumentException When a required key is missing.
	 */
	public static function getMessages(array $integration): array
	{
		return array_map(
			static fn(ProblemType $problem): string => self::getMessage($problem, $integration),
			IntegrationHealth::getProblems($integration),
		);
	}

	private static function getMessage(ProblemType $problem, array $integration): string
	{
		return (string)match ($problem)
		{
			ProblemType::WebhookDeleted => Loc::getMessage(
				'REST_INTEGRATION_PROBLEM_WEBHOOK_DELETED',
			),
			ProblemType::WebhookExpired => Loc::getMessage(
				'REST_INTEGRATION_PROBLEM_WEBHOOK_EXPIRED',
				['#DATE#' => IntegrationHealth::getWebhookExpireDate($integration)?->toString() ?? ''],
			),
			ProblemType::WebhookInactive => Loc::getMessage(
				'REST_INTEGRATION_PROBLEM_WEBHOOK_INACTIVE',
			),
			ProblemType::ApplicationDeleted => Loc::getMessage(
				'REST_INTEGRATION_PROBLEM_APPLICATION_DELETED',
			),
			ProblemType::ApplicationInactive => Loc::getMessage(
				'REST_INTEGRATION_PROBLEM_APPLICATION_INACTIVE',
			),
			ProblemType::ApplicationNotInstalled => IntegrationHealth::canReinstallApplication($integration)
				? Loc::getMessage('REST_INTEGRATION_PROBLEM_APPLICATION_NOT_INSTALLED')
				: Loc::getMessage('REST_INTEGRATION_PROBLEM_APPLICATION_NOT_CONFIRMED'),
		};
	}
}
