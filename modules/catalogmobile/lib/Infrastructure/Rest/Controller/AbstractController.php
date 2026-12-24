<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller;

use Bitrix\CatalogMobile\Infrastructure\Rest\Service\AccessSupport;
use Bitrix\Rest\V3\Controller\RestController;

abstract class AbstractController extends RestController
{
	private ?AccessSupport $accessSupport = null;

	protected function getAccessSupport(): AccessSupport
	{
		$this->accessSupport ??= new AccessSupport();

		return $this->accessSupport;
	}

	protected function getCurrentUserId(): int
	{
		return (int)($this->getCurrentUser()?->getId() ?? 0);
	}
}
