<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission\Strategy;

use Bitrix\Main\Application;
use Bitrix\Main\EventResult;
use Bitrix\Rest\Internal\Exception\Admission\RestAccessDenialExceptionInterface;
use Bitrix\Rest\Internal\Exception\Payment\FeatureNotAvailableOnCurrentPlanException;
use Bitrix\Rest\Internal\Exception\Payment\MarketSubscriptionRequiredException;
use Bitrix\Rest\Internal\Exception\Payment\RestUnavailableException;
use Bitrix\Rest\Internal\Service\Admission\AdmissionCheck;
use Bitrix\Rest\Internal\Service\Admission\GrantingStrategyInterface;
use Bitrix\Rest\Internal\Service\Admission\LiftedDenialDto;
use Bitrix\Rest\Public\Event\RestAccessGrantEvent;

final class EventGrantingStrategy implements GrantingStrategyInterface
{
	private const DENIAL_REASONS = [
		FeatureNotAvailableOnCurrentPlanException::class => RestAccessGrantEvent::REASON_TARIFF,
		MarketSubscriptionRequiredException::class => RestAccessGrantEvent::REASON_MARKET_SUBSCRIPTION,
		RestUnavailableException::class => RestAccessGrantEvent::REASON_TARIFF,
	];

	private readonly ?string $clientId;

	public function __construct(
		private readonly string $authType,
		?string $clientId,
		private readonly ?int $passwordId,
		private readonly ?\CRestServer $restServer,
	)
	{
		$this->clientId = $clientId === '' ? null : $clientId;
	}

	public function lift(RestAccessDenialExceptionInterface $denial, AdmissionCheck $deniedBy): array
	{
		try
		{
			$reason = self::DENIAL_REASONS[$denial::class] ?? null;
			if ($reason === null)
			{
				return [];
			}

			if ($this->restServer === null)
			{
				return [];
			}

			$event = new RestAccessGrantEvent(
				$this->authType,
				$reason,
				$this->clientId,
				$this->passwordId,
				$this->restServer->getMethod(),
			);
			$event->send();

			if (!$event->isGranted())
			{
				return [];
			}

			return $this->collectLiftedDenials($event->getResults(), $deniedBy, $reason);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return [];
		}
	}

	private function collectLiftedDenials(array $results, AdmissionCheck $deniedBy, string $reason): array
	{
		$liftedDenials = [];
		foreach ($results as $eventResult)
		{
			if ($eventResult->getType() === EventResult::SUCCESS)
			{
				$liftedDenials[] = new LiftedDenialDto($deniedBy, $reason, $this->resolveModuleId($eventResult));
			}
		}

		return $liftedDenials;
	}

	private function resolveModuleId(EventResult $eventResult): ?string
	{
		$moduleId = $eventResult->getModuleId();

		return is_string($moduleId) && $moduleId !== '' ? $moduleId : null;
	}
}
