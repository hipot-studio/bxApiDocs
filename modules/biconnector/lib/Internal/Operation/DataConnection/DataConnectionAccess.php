<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

use Bitrix\BIConnector\Access\AccessController;
use Bitrix\BIConnector\Access\ActionDictionary;
use Bitrix\BIConnector\Access\Service\SourceAccessService;
use Bitrix\BIConnector\Access\Table\TableAccessChecker;
use Bitrix\BIConnector\Configuration\Feature;
use Bitrix\BIConnector\ExternalSource\Access\SourceAccessGuard;
use Bitrix\BIConnector\ExternalSource\Dataset\DatasetAddPreparation;
use Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetTable;
use Bitrix\BIConnector\ExternalSource\Type;
use Bitrix\BIConnector\Public\Features\AgentDataConnect;
use Bitrix\BIConnector\Superset\ActionFilter\BIConstructorAccess;
use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Intranet\ActionFilter\IntranetUser;
use Bitrix\Intranet\Util;
use Bitrix\Main\Config;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Result;

class DataConnectionAccess
{
	public function checkReadiness(CallerContext $caller): Result
	{
		return $this->checkUserReadiness($caller->userId);
	}

	public function checkUserReadiness(int $userId): Result
	{
		if (!Feature::isAiAvailable())
		{
			return $this->denied();
		}

		// The caller of MCP is not the current user of the hit, so the flag is checked for the actor itself.
		if (!Config\Feature::isEnabled(AgentDataConnect::class, new Config\Feature\Context($userId)))
		{
			return $this->denied();
		}

		$result = (new BIConstructorAccess())->check($userId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if (!Feature::isExternalEntitiesEnabled())
		{
			return $this->denied();
		}

		if (!AccessController::getInstance($userId)->check(ActionDictionary::ACTION_BIC_EXTERNAL_DASHBOARD_CONFIG))
		{
			return $this->denied();
		}

		if (Loader::includeModule('intranet') && !Util::isIntranetUser($userId))
		{
			return (new Result())->addError(new Error(
				new LocalizableMessage(
					'INTRANET_ACTIONFILTER_ALLOWED_ONLY_INTRANET_USER',
					phraseSrcFile: (new \ReflectionClass(IntranetUser::class))->getFileName(),
				),
				IntranetUser::ERROR_ALLOWED_ONLY_INTRANET_USER,
			));
		}

		return (new Result())->setData([
			'externalDataAdd' => SourceAccessService::getInstance()->canAddExternalData($userId),
		]);
	}

	public function checkAdd(CallerContext $caller): Result
	{
		$result = $this->checkReadiness($caller);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$error = SourceAccessGuard::checkAdd($caller->userId);

		return $error === null ? $result : $result->addError($error);
	}

	public function checkUse(CallerContext $caller, int $sourceId): Result
	{
		$result = $this->checkReadiness($caller);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$error = SourceAccessGuard::checkUse($sourceId, $caller->userId);

		return $error === null ? $result : $result->addError($error);
	}

	public function checkResource(CallerContext $caller, ResourceReference $reference): Result
	{
		return $this->checkResourceAction($caller, $reference, false);
	}

	public function checkManageResource(CallerContext $caller, ResourceReference $reference): Result
	{
		return $this->checkResourceAction($caller, $reference, true);
	}

	public function checkGroups(CallerContext $caller, array $groupIds): Result
	{
		$result = $this->checkReadiness($caller);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$groupResult = DatasetAddPreparation::checkTableGroups($caller->userId, $groupIds);

		return $groupResult->isSuccess() ? new Result() : $groupResult;
	}

	private function checkResourceAction(
		CallerContext $caller,
		ResourceReference $reference,
		bool $manage,
	): Result
	{
		$result = $this->checkReadiness($caller);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($reference->kind === 'file')
		{
			return $this->denied();
		}
		if ($reference->kind === 'external')
		{
			$service = SourceAccessService::getInstance();
			$allowed = $manage
				? $service->canManage($reference->sourceId, $caller->userId)
				: $service->canUse($reference->sourceId, $caller->userId)
			;
		}
		else
		{
			$dataset = ExternalDatasetTable::getById($reference->datasetId)->fetchObject();
			$allowed = $dataset !== null
				&& $dataset->getType() === Type::Csv->value
				&& (new TableAccessChecker($caller->userId))->canDo(
					$manage ? ActionDictionary::ACTION_BIC_TABLE_EDIT : ActionDictionary::ACTION_BIC_TABLE_VIEW,
					$dataset->getName(),
				)
			;
		}

		return $allowed ? $result : $this->denied();
	}

	public function denied(): Result
	{
		return (new Result())->addError(new UserFacingError(
			Loc::getMessage('BICONNECTOR_DATA_CONNECTION_ACCESS_DENIED'),
			BIConstructorAccess::ERROR_ACCESS_DENIED,
		));
	}
}
