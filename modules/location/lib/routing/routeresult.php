<?php

namespace Bitrix\Location\Routing;

use Bitrix\Main\Result;

final class RouteResult extends Result
{
	private ?Route $route = null;

	public function getRoute(): ?Route
	{
		return $this->route;
	}

	public function setRoute(Route $route): static
	{
		$this->route = $route;

		return $this;
	}
}
