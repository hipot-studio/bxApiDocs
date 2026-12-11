<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Exception\Builder;

use Bitrix\BIConnector\Integration\Superset\Integrator\SourceError;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;

/**
 * Answers the FailureCode value in place of the registry code the framework builds from the class name:
 * that one would change with any move or rename of the class, while a client branches on the code.
 *
 * For classes implementing BuilderRefusal.
 */
trait FailureCodeAsRegistryCode
{
	private ?array $sourceError = null;

	public function setSourceError(mixed $sourceError): static
	{
		$this->sourceError = SourceError::normalize(
			$this->getFailureCode() === FailureCode::AccessDenied ? null : $sourceError,
		);

		return $this;
	}

	protected function appendSourceError(array $output): array
	{
		$output['sourceError'] = SourceError::normalize($this->sourceError);

		return $output;
	}

	public function getRegistryCode(): string
	{
		return $this->getFailureCode()->value;
	}
}
