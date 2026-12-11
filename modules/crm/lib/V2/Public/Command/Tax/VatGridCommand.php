<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Tax;

use Bitrix\Catalog\Model\Vat;
use Bitrix\Crm\V2\Internal\Service\Tax\VatGridBatchRepository;
use Bitrix\Crm\V2\Internal\Service\Tax\VatGridBatchService;
use Bitrix\Crm\V2\Internal\Service\Tax\VatGridCache;
use Bitrix\Crm\V2\Internal\Service\Tax\VatGridMutationService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

final class VatGridCommand
{
	public function delete(int $id): Result
	{
		if ($id <= 0 || !Loader::includeModule('catalog'))
		{
			return $this->invalidRequest();
		}

		$result = Vat::delete($id);
		if (!$result->isSuccess())
		{
			return $result;
		}
		VatGridCache::clear();

		return (new Result())->setData(['deletedId' => $id]);
	}

	public function setMode(string $mode): Result
	{
		if (!in_array($mode, ['vat', 'document'], true) || !Loader::includeModule('catalog'))
		{
			return $this->invalidRequest();
		}

		$changed = $mode === 'vat' ? \CCrmTax::setVatMode() : \CCrmTax::unSetVatMode();
		if ($changed === false)
		{
			return (new Result())->addError(new Error('Failed to change tax mode.', 'VAT_MODE_FAILED'));
		}
		VatGridCache::clear();

		return (new Result())->setData(['mode' => $mode]);
	}

	public function setProductRowTaxUniform(string $value): Result
	{
		if (!in_array($value, ['Y', 'N'], true))
		{
			return $this->invalidRequest();
		}

		Option::set('crm', 'product_row_tax_uniform', $value);

		return (new Result())->setData(['value' => $value]);
	}

	public function updateSelectedRow(int $id, array $fields): Result
	{
		return (new VatGridMutationService())->updateSelectedRow($id, $fields);
	}

	public function prepareBatch(
		int $userId,
		string $gridId,
		string $token,
		string $kind,
		string $scope,
		array $ids,
		array $fields,
		int $stepNo,
	): Result
	{
		return $this->batchService()->prepare($userId, $gridId, $token, $kind, $scope, $ids, $fields, $stepNo);
	}

	public function processBatch(int $userId, string $gridId, string $token, int $stepNo): Result
	{
		return $this->batchService()->process($userId, $gridId, $token, $stepNo);
	}

	public function cancelBatch(int $userId, string $gridId, string $token): Result
	{
		return $this->batchService()->cancel($userId, $gridId, $token);
	}

	public function denyBatch(int $userId, string $gridId, string $token): Result
	{
		return $this->batchService()->deny($userId, $gridId, $token);
	}

	public function finalizeBatch(int $userId, string $gridId, string $token): Result
	{
		return $this->batchService()->finalize($userId, $gridId, $token);
	}

	private function batchService(): VatGridBatchService
	{
		return new VatGridBatchService(new VatGridBatchRepository(), Application::getInstance()->getSession());
	}

	private function invalidRequest(): Result
	{
		return (new Result())->addError(new Error('Invalid VAT grid request.', 'INVALID_REQUEST'));
	}
}
