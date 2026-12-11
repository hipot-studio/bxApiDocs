<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Internal\Entity\TableLink;
use Bitrix\BIConnector\Internal\Repository\TableLinkRepository;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Writes the links between tables. The descriptions of the tables are checked first, then the saved links,
 * then the link is saved. Access is checked by the callers.
 */
class TableLinkService
{
	private readonly TableLinkRepository $repository;
	private readonly TableLinkValidator $validator;
	private readonly TableLinkGraph $graph;

	public function __construct(
		?TableLinkRepository $repository = null,
		?TableLinkValidator $validator = null,
		?TableLinkGraph $graph = null,
	)
	{
		$this->repository = $repository ?? new TableLinkRepository();
		$this->validator = $validator ?? new TableLinkValidator();
		$this->graph = $graph ?? new TableLinkGraph($this->repository);
	}

	/**
	 * Builds a link from the fields of a command: tableCode, fieldCode, parentTableCode, parentFieldCode.
	 * Whatever is missing is left empty for the validator to refuse.
	 */
	public static function buildLink(array $fields): TableLink
	{
		return new TableLink(
			self::readString($fields, 'tableCode'),
			self::readString($fields, 'fieldCode'),
			self::readString($fields, 'parentTableCode'),
			self::readString($fields, 'parentFieldCode'),
		);
	}

	/**
	 * @return Result Data: ['link' => TableLink].
	 */
	public function add(TableLink $link, int $userId): Result
	{
		$now = new DateTime();
		$newLink = $this->copyLink($link)
			->setCreatedById($userId)
			->setUpdatedById($userId)
			->setDateCreate($now)
			->setDateModify($now)
		;

		return $this->write($newLink, function () use ($newLink): ?Error {
			if ($this->repository->findByTableCode($newLink->getTableCode()) !== null)
			{
				return TableLinkError::create(
					TableLinkError::ALREADY_EXISTS,
					['tableCode' => $newLink->getTableCode()],
				);
			}

			return null;
		});
	}

	/**
	 * Replaces the link of the table. The ID, the author and the date of creation stay.
	 *
	 * @return Result Data: ['link' => TableLink].
	 */
	public function update(string $tableCode, TableLink $link, int $userId): Result
	{
		if ($link->getTableCode() !== $tableCode)
		{
			return (new Result())->addError(TableLinkError::create(
				TableLinkError::TABLE_CODE_MISMATCH,
				['tableCode' => $tableCode],
			));
		}

		$newLink = $this->copyLink($link)
			->setUpdatedById($userId)
			->setDateModify(new DateTime())
		;

		return $this->write($newLink, function () use ($newLink, $tableCode): ?Error {
			$current = $this->repository->findByTableCode($tableCode);
			if ($current === null)
			{
				return TableLinkError::create(TableLinkError::NOT_FOUND, ['tableCode' => $tableCode]);
			}

			$newLink
				->setId($current->getId())
				->setCreatedById($current->getCreatedById())
				->setDateCreate($current->getDateCreate())
			;

			return null;
		});
	}

	/**
	 * A table without a link is not an error: the result is the same.
	 *
	 * @return Result Data: ['removed' => bool].
	 */
	public function remove(string $tableCode): Result
	{
		$removed = $this->repository->deleteByTableCodes([$tableCode]) > 0;

		return (new Result())->setData(['removed' => $removed]);
	}

	/**
	 * remove() for many tables at once: one deletion, not one per table. A table without a link is not an error.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return Result Data: ['removed' => int] - the number of removed links.
	 */
	public function removeMany(array $tableCodes): Result
	{
		$tableCodes = array_values(array_unique(array_map('strval', $tableCodes)));
		$removed = $tableCodes !== [] ? $this->repository->deleteByTableCodes($tableCodes) : 0;

		return (new Result())->setData(['removed' => $removed]);
	}

	/**
	 * Removes the links of deleted tables. The links where they are parents stay. No checks:
	 * it runs inside the transaction of the deletion.
	 *
	 * @param string[] $tableCodes
	 *
	 * @return int The number of removed links.
	 */
	public function removeForDeletedTables(array $tableCodes): int
	{
		return $this->repository->deleteByTableCodes($tableCodes);
	}

	/**
	 * @param \Closure(): ?Error $checkSaved Checks the saved link of the table.
	 */
	private function write(TableLink $link, \Closure $checkSaved): Result
	{
		$result = $this->validator->validate($link);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$error = $checkSaved() ?? $this->graph->check($link->getTableCode(), $link->getParentTableCode());
		if ($error !== null)
		{
			return $result->addError($error);
		}

		try
		{
			$this->repository->save($link);
		}
		catch (DuplicateEntryException)
		{
			return $result->addError(TableLinkError::create(
				TableLinkError::ALREADY_EXISTS,
				['tableCode' => $link->getTableCode()],
			));
		}

		return $result->setData(['link' => $link]);
	}

	/**
	 * Only the fields of the link itself are taken from the input, the rest is written by the service.
	 */
	private function copyLink(TableLink $link): TableLink
	{
		return new TableLink(
			$link->getTableCode(),
			$link->getFieldCode(),
			$link->getParentTableCode(),
			$link->getParentFieldCode(),
		);
	}

	private static function readString(array $fields, string $key): string
	{
		$value = $fields[$key] ?? '';

		return is_scalar($value) ? trim((string)$value) : '';
	}
}
