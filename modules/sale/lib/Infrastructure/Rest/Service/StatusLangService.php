<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Service;

use Bitrix\Main\Error;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main\ORM\Data\Result as OrmResult;
use Bitrix\Main\Result;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\Status\LangMapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\Status\LangDto;
use Bitrix\Sale\Infrastructure\Rest\Support\DtoFieldsConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\FilterStructureSupport;
use Bitrix\Sale\Infrastructure\Rest\Support\LegacyQueryConverter;
use Bitrix\Sale\Infrastructure\Rest\Support\PaginationSupport;
use Bitrix\Sale\Internals\StatusLangTable;

/**
 * Names and descriptions of statuses in the languages of the portal: sale.status.lang.*.
 *
 * The checks are those of the V1 controller (`Bitrix\Sale\Controller\StatusLang`), and the rows
 * are written by the same table: a row is written in an active language only, its status is not
 * looked for, and a row with no status is listed like any other. Unlike V1, a row is found by its
 * exact key rather than by LIKE, and every refusal of a call is given out, not the first one.
 */
final class StatusLangService
{
	/** The columns of the key of a row, in the order every list ends with. */
	private const KEY_COLUMNS = ['STATUS_ID', 'LID'];

	public function __construct(
		private readonly AccessSupport $accessSupport,
	)
	{
	}

	public function list(
		?FilterStructure $filter = null,
		?OrderStructure $order = null,
		?PaginationStructure $pagination = null,
	): Result
	{
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		if (!PaginationSupport::isLimitAcceptable($pagination))
		{
			return ServiceResult::validation(new Error('The pagination limit must be a positive number'));
		}

		$unsupported = FilterStructureSupport::findUnsupportedSemantics($filter);
		if ($unsupported !== null)
		{
			return ServiceResult::validation($unsupported);
		}

		// The filter is one conjunction, so an empty `in` list leaves it unsatisfiable.
		if (FilterStructureSupport::hasEmptyInCondition($filter))
		{
			return ServiceResult::ok(['items' => []]);
		}

		$legacyOrder = LegacyQueryConverter::orderToLegacy($order, LangMapper::COLUMN_MAP);
		foreach (self::KEY_COLUMNS as $column)
		{
			$legacyOrder[$column] ??= 'ASC';
		}

		$rows = StatusLangTable::getList([
			'select' => array_values(LangMapper::COLUMN_MAP),
			'filter' => LegacyQueryConverter::filterToLegacy($filter, LangMapper::COLUMN_MAP),
			'order' => $legacyOrder,
			'limit' => PaginationSupport::getLimit($pagination),
			'offset' => PaginationSupport::getOffset($pagination),
		]);

		return ServiceResult::ok(['items' => $rows->fetchAll()]);
	}

	/**
	 * V1 `addAction()` and `validate()`: a row taken under the key is refused, and so is a language
	 * that is not an active one of the portal. The formats of the key and the name are those of the
	 * table.
	 */
	public function add(LangDto $dto): Result
	{
		$access = $this->accessSupport->ensureModuleModify();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$values = DtoFieldsConverter::getInitializedValues($dto);
		$statusId = $values['statusId'] ?? null;
		$lid = $values['lid'] ?? null;

		$errors = [];
		if (is_string($statusId) && is_string($lid) && $this->findRow($statusId, $lid) !== null)
		{
			$errors[] = new Error('Duplicate entry for key [statusId, lid]');
		}

		if (!$this->isActiveLanguage($lid))
		{
			$errors[] = new Error('lid out of range');
		}

		if ($errors !== [])
		{
			return ServiceResult::validation($errors);
		}

		$added = StatusLangTable::add(DtoFieldsConverter::toDomainFields($dto, LangMapper::COLUMN_MAP));
		if (!$added->isSuccess())
		{
			return $this->ormRefusal($added);
		}

		return ServiceResult::ok(['item' => $this->findRow((string)$statusId, (string)$lid)]);
	}

	/**
	 * V1 `deleteByFilterAction()`: the language must be an active one, and the row is the one of the
	 * exact key. V1 found the row with LIKE, so a wildcard passed the check and deleted nothing; here
	 * it names no row. The row found is deleted by its stored key, so one row goes, whatever the
	 * collation of the database matches.
	 */
	public function delete(string $statusId, string $lid): Result
	{
		// Parity with V1 sale.statuslang.deletebyfilter: a language row is deleted under the right to read.
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		if (!$this->isActiveLanguage($lid))
		{
			return ServiceResult::validation(new Error('lid out of range'));
		}

		$row = $this->findRow($statusId, $lid);
		if ($row === null)
		{
			return ServiceResult::notFoundByKey($statusId . '/' . $lid);
		}

		$deleted = StatusLangTable::delete([
			'STATUS_ID' => $row['STATUS_ID'],
			'LID' => $row['LID'],
		]);
		if (!$deleted->isSuccess())
		{
			return $this->ormRefusal($deleted);
		}

		return ServiceResult::ok();
	}

	/**
	 * V1 `getListLangsAction()`: every language of the portal, the inactive ones included, in the
	 * order of their codes.
	 */
	public function getLanguages(): Result
	{
		$access = $this->accessSupport->ensureModuleRead();
		if (!$access->isSuccess())
		{
			return $access;
		}

		$languages = [];
		$rows = LanguageTable::getList([
			'select' => ['LID', 'NAME', 'ACTIVE'],
			'order' => ['LID' => 'ASC'],
		]);
		while ($row = $rows->fetch())
		{
			$languages[] = [
				'lid' => (string)$row['LID'],
				'name' => (string)$row['NAME'],
				'active' => $row['ACTIVE'] === 'Y',
			];
		}

		return ServiceResult::ok(['languages' => $languages]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findRow(string $statusId, string $lid): ?array
	{
		$row = StatusLangTable::getList([
			'select' => array_values(LangMapper::COLUMN_MAP),
			'filter' => ['=STATUS_ID' => $statusId, '=LID' => $lid],
			'limit' => 1,
		])->fetch();

		return is_array($row) ? $row : null;
	}

	/**
	 * The code is compared as written, as V1 compares it with the keys of an array.
	 */
	private function isActiveLanguage(mixed $lid): bool
	{
		if (!is_string($lid) || $lid === '')
		{
			return false;
		}

		$rows = LanguageTable::getList([
			'select' => ['LID'],
			'filter' => ['=ACTIVE' => 'Y'],
		]);
		while ($row = $rows->fetch())
		{
			if ($row['LID'] === $lid)
			{
				return true;
			}
		}

		return false;
	}

	private function ormRefusal(OrmResult $result): Result
	{
		$errors = [];
		foreach ($result->getErrorMessages() as $message)
		{
			$errors[] = new Error($message);
		}

		return ServiceResult::validation($errors);
	}
}
