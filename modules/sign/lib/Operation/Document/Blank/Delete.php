<?php

namespace Bitrix\Sign\Operation\Document\Blank;

use Bitrix\Main;
use Bitrix\Sign\Contract\Operation;
use Bitrix\Sign\Item\Blank;
use Bitrix\Sign\Item\BlockCollection;
use Bitrix\Sign\Internal;
use Bitrix\Sign\Repository\Blank\ResourceRepository;
use Bitrix\Sign\Repository\BlankRepository;
use Bitrix\Sign\Repository\BlockRepository;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Result\Result;
use Bitrix\Sign\Service\Container;

class Delete implements Operation
{
	public const ERROR_BLANK_USED_FOR_RESENT_DOCUMENTS = 'BLANK_USED_FOR_RESENT_DOCUMENTS';
	public const ERROR_BLANK_USED_IN_DOCUMENTS = 'BLANK_USED_IN_DOCUMENTS';

	private readonly DocumentRepository $documentRepository;
	private readonly BlockRepository $blockRepository;
	private readonly BlankRepository $blankRepository;
	private readonly FileRepository $fileRepository;
	private readonly ResourceRepository $blankResourceRepository;

	public function __construct(
		private readonly Blank $blank,
		private readonly bool $skipForTemplateCheck = false,
		?DocumentRepository $documentRepository = null,
		?BlockRepository $blockRepository = null,
		?BlankRepository $blankRepository = null,
		?FileRepository $fileRepository = null,
		?ResourceRepository $blankResourceRepository = null,
	)
	{
		$container = Container::instance();

		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->blockRepository = $blockRepository ?? $container->getBlockRepository();
		$this->blankRepository = $blankRepository ?? $container->getBlankRepository();
		$this->fileRepository = $fileRepository ?? $container->getFileRepository();
		$this->blankResourceRepository = $blankResourceRepository ?? $container->getBlankResourceRepository();
	}

	public function launch(): Main\Result
	{
		$result = $this->deleteDatabaseRecords();
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $this->cleanupFiles($result->getData()['fileIds'] ?? []);
	}

	public function deleteDatabaseRecords(): Main\Result
	{
		if ($this->blank->id === null)
		{
			return Result::createByErrorData(message: 'Blank not found');
		}

		if (!$this->skipForTemplateCheck && !$this->blank->forTemplate)
		{
			return Result::createByErrorData(
				"Blank used for resent documents",
				self::ERROR_BLANK_USED_FOR_RESENT_DOCUMENTS,
			);
		}

		if ($this->documentRepository->getCountByBlankId($this->blank->id) > 0)
		{
			return Result::createByErrorData(
				"Blank is used in documents",
				self::ERROR_BLANK_USED_IN_DOCUMENTS,
			);
		}

		if ($this->blank->blockCollection === null)
		{
			$this->blockRepository->loadBlocks($this->blank);
		}
		$blocks = $this->blank->blockCollection ?? new BlockCollection();

		$blankRow = Internal\BlankTable::query()
			->setSelect(['FILE_ID'])
			->where('ID', $this->blank->id)
			->fetch()
		;
		$fileIds = array_values(array_filter(
			array_map('intval', (array)($blankRow['FILE_ID'] ?? [])),
			static fn(int $fileId): bool => $fileId > 0,
		));
		foreach ($blocks as $block)
		{
			$fileId = $block->data['fileId'] ?? null;
			if (is_numeric($fileId))
			{
				$fileIds[] = (int)$fileId;
			}
		}
		$fileIds = array_values(array_unique(array_merge(
			$fileIds,
			$this->blankResourceRepository->listFileIdsByBlankId($this->blank->id),
		)));

		$blockIds = $blocks->getIds();
		if (!empty($blockIds))
		{
			$result = $this->blockRepository->deleteByIds($blockIds);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		$result = $this->blankResourceRepository->deleteByBlankId($this->blank->id);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($blankRow !== false)
		{
			$result = Internal\BlankTable::update($this->blank->id, ['FILE_ID' => [0]]);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		$result = $this->blankRepository->delete($this->blank->id);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $result->setData(['fileIds' => $fileIds]);
	}

	/** @param list<int> $fileIds */
	public function cleanupFiles(array $fileIds): Main\Result
	{
		$fileIds = $this->filterUnreferencedFileIds($fileIds);

		return $fileIds === [] ? new Main\Result() : $this->fileRepository->deleteByIds($fileIds);
	}

	/** @param list<int> $fileIds
	 * @return list<int>
	 */
	private function filterUnreferencedFileIds(array $fileIds): array
	{
		$pending = array_fill_keys(array_values(array_unique(array_filter(
			array_map('intval', $fileIds),
			static fn(int $fileId): bool => $fileId > 0,
		))), true);
		if ($pending === [])
		{
			return [];
		}

		foreach (Internal\Blank\ResourceTable::query()
			->setSelect(['FILE_ID'])
			->whereIn('FILE_ID', array_keys($pending))
			->fetchAll() as $row)
		{
			unset($pending[(int)$row['FILE_ID']]);
		}
		if ($pending === [])
		{
			return [];
		}

		$this->removeBlankFileReferences($pending);
		$this->removeBlockFileReferences($pending);

		return array_keys($pending);
	}

	/** @param array<int, true> $pending */
	private function removeBlankFileReferences(array &$pending): void
	{
		$filter = (new Main\ORM\Query\Filter\ConditionTree())
			->logic(Main\ORM\Query\Filter\ConditionTree::LOGIC_OR)
		;
		foreach (array_keys($pending) as $fileId)
		{
			$filter->whereLike('FILE_ID', '%' . $fileId . '%');
		}
		foreach (Internal\BlankTable::query()->setSelect(['FILE_ID'])->where($filter)->fetchAll() as $row)
		{
			foreach ((array)$row['FILE_ID'] as $fileId)
			{
				unset($pending[(int)$fileId]);
			}
		}
	}

	/** @param array<int, true> $pending */
	private function removeBlockFileReferences(array &$pending): void
	{
		if ($pending === [])
		{
			return;
		}
		$filter = (new Main\ORM\Query\Filter\ConditionTree())
			->logic(Main\ORM\Query\Filter\ConditionTree::LOGIC_OR)
		;
		foreach (array_keys($pending) as $fileId)
		{
			$filter->whereLike('DATA', '%' . $fileId . '%');
		}
		foreach (Internal\BlockTable::query()->setSelect(['DATA'])->where($filter)->fetchAll() as $row)
		{
			$fileId = is_array($row['DATA'] ?? null) ? (int)($row['DATA']['fileId'] ?? 0) : 0;
			unset($pending[$fileId]);
		}
	}
}
