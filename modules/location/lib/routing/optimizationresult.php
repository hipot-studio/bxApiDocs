<?php

namespace Bitrix\Location\Routing;

use Bitrix\Main\Result;

final class OptimizationResult extends Result
{
	private ?OptimizationPlan $plan = null;

	public function getPlan(): ?OptimizationPlan
	{
		return $this->plan;
	}

	public function setPlan(OptimizationPlan $plan): static
	{
		$this->plan = $plan;

		return $this;
	}
}
