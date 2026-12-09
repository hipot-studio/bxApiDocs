<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Internal\Service\Rest;

use Bitrix\Catalog\Controller\ErrorCode;
use Bitrix\Catalog\GroupLangTable;
use Bitrix\Catalog\GroupTable;
use Bitrix\Catalog\Infrastructure\Rest\Dto\PriceTypeLangDto;
use Bitrix\Catalog\Infrastructure\Rest\Repository\CatalogOrmRepository;
use Bitrix\Catalog\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

final readonly class PriceTypeLangService
{
	private CatalogOrmRepository $repository;

	public function __construct(
		private AccessSupport $accessSupport,
	)
	{
		$this->repository = new CatalogOrmRepository(PriceTypeLangDto::class);
	}

	/**
	 * @return Result with data key `languages`
	 */
	public function getLanguages(): Result
	{
		$access = $this->accessSupport->ensurePriceTypeRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$languages = LanguageTable::getList([
			'select' => ['ACTIVE', 'NAME', 'LID'],
			'order' => ['LID' => 'ASC'],
		])->fetchAll();
		foreach ($languages as &$language)
		{
			$language['ACTIVE'] = $language['ACTIVE'] === 'Y';
		}
		unset($language);

		return ServiceResult::success([
			'languages' => $languages,
		]);
	}

	public function add(PriceTypeLangDto $dto): Result
	{
		$access = $this->accessSupport->ensurePriceTypeModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);
		$checkFieldsResult = $this->checkFields($fields);
		if (!$checkFieldsResult->isSuccess())
		{
			return ServiceResult::validation($checkFieldsResult->getErrors());
		}

		$addResult = GroupLangTable::add($fields);
		if (!$addResult->isSuccess())
		{
			return ServiceResult::validation($addResult->getErrors());
		}

		return $this->get((int)$addResult->getId());
	}

	public function update(int $id, PriceTypeLangDto $dto): Result
	{
		$access = $this->accessSupport->ensurePriceTypeModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$row = GroupLangTable::getByPrimary($id)->fetch();
		if (!$row)
		{
			return ServiceResult::notFound($id);
		}

		$fields = DtoFieldsConverter::toOrmFields($dto);
		$checkFieldsResult = $this->checkFields($fields);
		if (!$checkFieldsResult->isSuccess())
		{
			return ServiceResult::validation($checkFieldsResult->getErrors());
		}

		$updateResult = GroupLangTable::update($id, $fields);
		if (!$updateResult->isSuccess())
		{
			return ServiceResult::validation($updateResult->getErrors());
		}

		return $this->get($id);
	}

	public function delete(int $id): Result
	{
		$access = $this->accessSupport->ensurePriceTypeModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$row = GroupLangTable::getByPrimary($id)->fetch();
		if (!$row)
		{
			return ServiceResult::notFound($id);
		}

		$deleteResult = GroupLangTable::delete($id);
		if (!$deleteResult->isSuccess())
		{
			return ServiceResult::validation($deleteResult->getErrors());
		}

		return ServiceResult::success(['result' => true]);
	}

	/**
	 * Read as an array row: `NAME` is nullable in storage, and the object path would turn NULL into ''.
	 *
	 * @return Result with data key `item` (array row)
	 */
	public function get(int $id, ?SelectStructure $select = null): Result
	{
		$access = $this->accessSupport->ensurePriceTypeRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$row = $this->repository->getRowById($id, $select);
		if ($row === null)
		{
			return ServiceResult::notFound($id);
		}

		return ServiceResult::success(['item' => $row]);
	}

	/**
	 * The language is not validated here: a record of a deleted or inactive language is found
	 * by its code as any other one, and an unknown code just matches nothing.
	 *
	 * @return Result with data key `items` (list of array rows)
	 */
	public function list(
		?SelectStructure $select,
		?FilterStructure $filter,
		?OrderStructure $order,
		?PaginationStructure $pagination,
	): Result
	{
		$access = $this->accessSupport->ensurePriceTypeRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		return ServiceResult::success([
			'items' => $this->repository->getRowsWithExtraFilters(
				$select,
				$filter,
				$order,
				$pagination,
			),
		]);
	}

	private function checkFields(array $fields): Result
	{
		$result = new Result();

		if (isset($fields['CATALOG_GROUP_ID']))
		{
			$priceTypeId = (int)$fields['CATALOG_GROUP_ID'];
			$priceType = GroupTable::getById($priceTypeId)->fetch();
			if (!$priceType)
			{
				$result->addError(new Error(
					'The specified price type does not exist',
					ErrorCode::PRICE_TYPE_ENTITY_NOT_EXISTS,
				));
			}
		}

		if (isset($fields['LANG']))
		{
			$language = LanguageTable::getById($fields['LANG'])->fetch();
			if (!$language)
			{
				$result->addError(new Error(
					'The specified language does not exist',
					ErrorCode::PRICE_TYPE_LANG_LANGUAGE_NOT_EXISTS,
				));
			}
		}

		return $result;
	}
}
