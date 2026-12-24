<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Infrastructure\Controller\VibecodePort;

use Bitrix\Main\Engine\Response;
use Bitrix\Main\Request;
use Bitrix\Vibecodeconnector\Internal\Integration\Bitrix24\PortalIntegrator;

class Integrator extends Base
{
	private PortalIntegrator $integrator;

	public function __construct(?Request $request = null, ?PortalIntegrator $integrator = null)
	{
		$this->integrator = $integrator ?? new PortalIntegrator();
		parent::__construct($request);
	}

	public function getAction(): Response\AjaxJson
	{
		return Response\AjaxJson::createSuccess($this->integrator->get());
	}
}
