<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3;

use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\ActionFilter\FeatureGate;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\ActionFilter\IntranetCaller;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;

abstract class AbstractRestController extends RestController
{
	private ?ResultExceptionMapper $resultExceptionMapper = null;

	abstract protected function getFeatureAvailability(): RestFeatureAvailability;

	public function setDtoClass(?string $dtoClass): RestController
	{
		return parent::setDtoClass($dtoClass ?? $this->dtoClass);
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IntranetCaller($this->getExternalCallerRefusalReason()),
			new FeatureGate($this->getFeatureAvailability()),
		];
	}

	protected function getExternalCallerRefusalReason(): string
	{
		return RestAccessDeniedException::EXTERNAL;
	}

	protected function getResultExceptionMapper(): ResultExceptionMapper
	{
		return $this->resultExceptionMapper ??= new ResultExceptionMapper();
	}

	protected function getCurrentUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
