<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Controller\Builder\Dashboard;

use Bitrix\BIConnector\Infrastructure\Rest\Action\Builder\BuilderOperationSupport;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\FailureCodes;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\Quota;
use Bitrix\BIConnector\Infrastructure\Rest\Controller\AbstractBuilderController;
use Bitrix\BIConnector\Infrastructure\Rest\Dto\Builder\DashboardPlacementDto;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard\GetPlacementRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard\GetPlacementOptionsRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard\SetPlacementRequest;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\GetPlacementOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\GetPlacementOptionsOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\PlacementCommand;
use Bitrix\BIConnector\Internal\Operation\Builder\Placement\SetPlacementOperation;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaClass;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

#[DtoType(DashboardPlacementDto::class)]
final class Placement extends AbstractBuilderController
{
	use BuilderOperationSupport;

	#[Quota(BuilderQuotaClass::Read)]
	#[FailureCodes(
		FailureCode::NotFound, FailureCode::AccessDenied, FailureCode::InvalidArgument,
		FailureCode::FeatureDisabled, FailureCode::Unavailable, FailureCode::RateLimit,
	)]
	public function getAction(GetPlacementRequest $request): ArrayResponse
	{
		$result = ServiceLocator::getInstance()->get(GetPlacementOperation::class)->execute(
			$request->dashboardId, $this->createActor(),
		);

		return new ArrayResponse($this->requireResultData($result, $request->dashboardId));
	}

	#[Quota(BuilderQuotaClass::Read)]
	#[FailureCodes(
		FailureCode::NotFound, FailureCode::AccessDenied, FailureCode::InvalidArgument,
		FailureCode::FeatureDisabled, FailureCode::Unavailable, FailureCode::RateLimit,
	)]
	public function optionsAction(GetPlacementOptionsRequest $request): ArrayResponse
	{
		$result = ServiceLocator::getInstance()->get(GetPlacementOptionsOperation::class)->execute(
			$request->dashboardId, $this->createActor(), $request->contextGroupId,
		);

		return new ArrayResponse($this->requireResultData($result, $request->dashboardId));
	}

	#[Quota(BuilderQuotaClass::Write)]
	#[FailureCodes(
		FailureCode::NotFound, FailureCode::AccessDenied, FailureCode::InvalidArgument, FailureCode::DomainRule,
		FailureCode::FeatureDisabled, FailureCode::Unavailable, FailureCode::RateLimit,
	)]
	public function updateAction(SetPlacementRequest $request): ArrayResponse
	{
		$parsed = PlacementCommand::fromArray($request->toCommandInput());
		$data = $this->requireResultData($parsed, $request->dashboardId);
		$result = ServiceLocator::getInstance()->get(SetPlacementOperation::class)->execute(
			$data['command'], $this->createActor(),
		);

		return new ArrayResponse($this->requireResultData($this->withSafeProposal($result), $request->dashboardId));
	}

	private function withSafeProposal(Result $result): Result
	{
		if ($result->isSuccess() || $result->getErrors()[0]->getCode() !== FailureCode::DomainRule->value)
		{
			return $result;
		}
		$preview = $result->getData()['preview'] ?? [];
		$data = [];
		foreach (['dashboardId' => 'integer', 'changed' => 'boolean'] as $key => $type)
		{
			if (isset($preview[$key]) && gettype($preview[$key]) === $type)
			{
				$data[$key] = $preview[$key];
			}
		}
		foreach (['groupIds' => 'integer', 'scopeCodes' => 'string'] as $key => $type)
		{
			if (isset($preview[$key]) && is_array($preview[$key]))
			{
				$data[$key] = array_values(array_filter(
					$preview[$key], static fn(mixed $value): bool => gettype($value) === $type,
				));
			}
		}

		return (new Result())->addErrors($result->getErrors())->setData($data);
	}
}
