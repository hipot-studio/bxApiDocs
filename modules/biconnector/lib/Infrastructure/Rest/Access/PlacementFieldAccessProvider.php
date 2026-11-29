<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Access;

use Bitrix\BIConnector\Internal\Feature\FlagGate;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Access\FieldAccessContext;
use Bitrix\Rest\V3\Access\FieldAccessProvider;

/**
 * Closes the field methods of the dashboard placement resource unless the builder family is open for the caller.
 *
 * The field methods are served by the system controller of REST and never pass the entry point of
 * the builder controllers, so the flags are asked here, on every call.
 */
final class PlacementFieldAccessProvider implements FieldAccessProvider
{
	public const ERROR_NOT_PUBLISHED = 'BICONNECTOR_BUILDER_DASHBOARD_PLACEMENT_FIELDS_NOT_PUBLISHED';

	private readonly BuilderFieldAccessProvider $provider;

	public function __construct(?FlagGate $flagGate = null)
	{
		$this->provider = new BuilderFieldAccessProvider($flagGate);
	}

	public function decide(FieldAccessContext $context): Result
	{
		$result = $this->provider->decide($context);
		if ($result->isSuccess())
		{
			return $result;
		}
		$decision = new Result();
		foreach ($result->getErrors() as $error)
		{
			$decision->addError(new Error(
				$error->getMessage(),
				$error->getCode() === BuilderFieldAccessProvider::ERROR_NOT_PUBLISHED
					? self::ERROR_NOT_PUBLISHED : $error->getCode(),
				$error->getCustomData(),
			));
		}

		return $decision;
	}
}
