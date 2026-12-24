<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Admission;

use Bitrix\Rest\Internal\Exception\Admission\RestAccessDenialExceptionInterface;

abstract class BaseAdmissionGate implements AdmissionGateInterface
{
	final public function ensureAdmitted(): AdmissionOutcomeDto
	{
		$grantingStrategies = null;
		$liftedDenials = [];

		foreach ($this->getDenialStrategies() as $check => $strategy)
		{
			$verdict = $strategy->resolve();
			if ($verdict === null)
			{
				continue;
			}

			$denial = $verdict->getDenial();
			if ($denial === null)
			{
				return new AdmissionOutcomeDto($check, $liftedDenials);
			}

			$grantingStrategies ??= $this->collectGrantingStrategies();
			$liftedDenials = [
				...$liftedDenials,
				...$this->liftDenial($denial, $check, $grantingStrategies),
			];
		}

		return new AdmissionOutcomeDto(null, $liftedDenials);
	}

	private function collectGrantingStrategies(): array
	{
		$strategies = [];
		foreach ($this->getGrantingStrategies() as $strategy)
		{
			$strategies[] = $strategy;
		}

		return $strategies;
	}

	private function liftDenial(
		RestAccessDenialExceptionInterface $denial,
		AdmissionCheck $deniedBy,
		array $grantingStrategies,
	): array
	{
		foreach ($grantingStrategies as $strategy)
		{
			$liftedDenials = $strategy->lift($denial, $deniedBy);
			if ($liftedDenials !== [])
			{
				return $liftedDenials;
			}
		}

		throw $denial;
	}

	/**
	 * @return iterable<AdmissionCheck, DenialStrategyInterface>
	 */
	abstract protected function getDenialStrategies(): iterable;

	abstract protected function getGrantingStrategies(): iterable;
}
