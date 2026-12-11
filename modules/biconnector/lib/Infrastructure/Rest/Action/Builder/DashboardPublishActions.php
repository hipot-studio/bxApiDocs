<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Action\Builder;

use Bitrix\BIConnector\Infrastructure\Rest\Attribute\FailureCodes;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\Quota;
use Bitrix\BIConnector\Infrastructure\Rest\Attribute\RequiresSuperset;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard\PublishDashboardRequest;
use Bitrix\BIConnector\Infrastructure\Rest\Request\Builder\Dashboard\UnpublishDashboardRequest;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\PublishDashboardOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\PublishPolicy;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\UnpublishDashboardOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Services\Builder\BuilderQuotaClass;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;

/**
 * biconnector.builder.dashboard.publish and .unpublish. REST has no confirmation step: a call is the confirmed
 * publish_dashboard or unpublish_dashboard, so only execute() of the operation is called. Taking a dashboard off
 * publication spends the destructive budget unpublish_dashboard spends.
 */
trait DashboardPublishActions
{
	use BuilderOperationSupport;

	/**
	 * Publishes a custom dashboard that has a time range filter: `id`, `name` and `published`.
	 * A dashboard that is already published is answered the same, without the period check and BI calls.
	 */
	#[Quota(BuilderQuotaClass::Write)]
	#[RequiresSuperset]
	#[FailureCodes(
		FailureCode::NotFound,
		FailureCode::AccessDenied,
		FailureCode::NotCustom,
		FailureCode::FeatureDisabled,
		FailureCode::Unavailable,
		FailureCode::InvalidArgument,
		FailureCode::DomainRule,
		FailureCode::RateLimit,
	)]
	public function publishAction(PublishDashboardRequest $request): ArrayResponse
	{
		$actor = $this->createAvailableActor();

		$result = ServiceLocator::getInstance()->get(PublishDashboardOperation::class)->execute(
			$request->dashboardId,
			$actor,
			PublishPolicy::ThroughDomain,
			publishedAsIs: true,
		);

		return new ArrayResponse($this->requireResultData($result, $request->dashboardId));
	}

	/**
	 * Takes a custom dashboard off publication and revokes its public share links: `id`, `name` and `published`.
	 * An interrupted transition is refused with the steps that did complete in `completed`.
	 */
	#[Quota(BuilderQuotaClass::Write)]
	#[RequiresSuperset]
	#[FailureCodes(
		FailureCode::NotFound,
		FailureCode::AccessDenied,
		FailureCode::NotCustom,
		FailureCode::FeatureDisabled,
		FailureCode::Unavailable,
		FailureCode::InvalidArgument,
		FailureCode::DomainRule,
		FailureCode::DestructiveBudget,
		FailureCode::RateLimit,
	)]
	public function unpublishAction(UnpublishDashboardRequest $request): ArrayResponse
	{
		$actor = $this->createAvailableActor();

		$result = ServiceLocator::getInstance()->get(UnpublishDashboardOperation::class)->execute(
			$request->dashboardId,
			$actor,
		);

		return new ArrayResponse($this->requireResultData($result, $request->dashboardId));
	}
}
