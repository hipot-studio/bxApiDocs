<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller\Duplicate;

use Bitrix\Crm\Controller\Autorun\Base;
use Bitrix\Crm\Controller\Autorun\Contract\OperationHandler;
use Bitrix\Crm\Controller\Autorun\Dto\PreparedData;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionBatchPreparedData;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ExclusionBatchHandler;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\AutoWire\BinderArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Request;
use Bitrix\Main\Result;

final class ExclusionBatch extends Base
{
	public function __construct(
		?Request $request = null,
		private readonly OperationHandler $handler = new ExclusionBatchHandler(),
	)
	{
		parent::__construct($request);
	}

	public function configureActions(): array
	{
		$filters = ['prefilters' => [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
		]];

		return ['prepare' => $filters, 'process' => $filters, 'cancel' => $filters];
	}

	protected function createOperationHandler(): ?OperationHandler
	{
		return $this->handler;
	}

	protected function getPreparedDataDtoClass(): string
	{
		return ExclusionBatchPreparedData::class;
	}

	protected function processItem(Factory $factory, Item $item, PreparedData $data): Result
	{
		throw new \LogicException('Exclusion operations require the handler');
	}

	protected function getActionResponse(Action $action)
	{
		try
		{
			return parent::getActionResponse($action);
		}
		catch (BinderArgumentException | \TypeError)
		{
			$this->addError(new Error(ErrorCode::getGeneralError()->getMessage(), 'INVALID_ARGUMENT'));
		}
		catch (\Throwable)
		{
			$this->addError(new Error(ErrorCode::getGeneralError()->getMessage(), 'EXCLUSION_OPERATION_FAILED'));
		}

		return null;
	}
}
