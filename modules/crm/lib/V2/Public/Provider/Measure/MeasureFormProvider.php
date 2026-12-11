<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Provider\Measure;

use Bitrix\Crm\V2\Internal\Access\Measure\MeasureAccess;
use Bitrix\Crm\V2\Internal\Integration\Catalog\Measure\MeasureFormGateway;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class MeasureFormProvider
{
	public function __construct(
		private readonly MeasureAccess $access = new MeasureAccess(),
		private readonly MeasureFormGateway $gateway = new MeasureFormGateway(),
	)
	{
	}

	public function get(int $id): Result
	{
		if (!$this->access->canEdit())
		{
			return (new Result())->addError(new Error(
				Loc::getMessage('CRM_MEASURE_FORM_ACCESS_DENIED') ?: 'Access denied',
				'ACCESS_DENIED',
			));
		}

		try
		{
			$row = $this->gateway->findById($id);
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error(
				Loc::getMessage('CRM_MEASURE_FORM_LOAD_FAILED') ?: 'Failed to load measure',
				'LOAD_FAILED',
			));
		}

		if ($row === null)
		{
			return (new Result())->addError(new Error(
				Loc::getMessage('CRM_MEASURE_FORM_NOT_FOUND') ?: 'Measure not found',
				'NOT_FOUND',
			));
		}

		return (new Result())->setData(['fields' => $row]);
	}
}
