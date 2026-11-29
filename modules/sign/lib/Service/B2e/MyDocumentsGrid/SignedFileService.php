<?php

namespace Bitrix\Sign\Service\B2e\MyDocumentsGrid;

use Bitrix\Sign\Item\EntityFile;
use Bitrix\Sign\Item\MyDocumentsGrid\File;
use Bitrix\Sign\Item\MyDocumentsGrid\RowFiles;
use Bitrix\Sign\Operation\GetSignedB2eFileUrl;
use Bitrix\Sign\Operation\GetSignedB2eFileUrlForUiViewer;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;

class SignedFileService
{
	private const CODES = [
		EntityFileCode::SIGNED,
		EntityFileCode::PRINT_VERSION,
	];

	private readonly EntityFileRepository $entityFileRepository;
	private readonly FileRepository $fileRepository;

	public function __construct(
		?EntityFileRepository $entityFileRepository = null,
		?FileRepository $fileRepository = null,
	)
	{
		$container = Container::instance();
		$this->entityFileRepository = $entityFileRepository ?? $container->getEntityFileRepository();
		$this->fileRepository = $fileRepository ?? $container->getFileRepository();
	}

	/**
	 * Reads the file set of the given members in two queries regardless of the member and code count.
	 * The view url costs no query: the operation only signs an already built pair of extension and url.
	 *
	 * @param list<int> $memberIds
	 * @return array<int, RowFiles> file set by member id, an empty set for a member without files
	 */
	public function listByMemberIds(array $memberIds): array
	{
		$memberIds = array_values(array_unique(array_filter(
			$memberIds,
			static fn (int $memberId): bool => $memberId > 0,
		)));
		if ($memberIds === [])
		{
			return [];
		}

		$entityFiles = $this->entityFileRepository->listByEntityIdsAndCodes(
			EntityType::MEMBER,
			$memberIds,
			self::CODES,
		);

		$entityFilesByMemberAndCode = [];
		foreach ($entityFiles as $entityFile)
		{
			// a member may have several files of one code: keep the first one by id, as the per-member read did
			$known = $entityFilesByMemberAndCode[$entityFile->entityId][$entityFile->code] ?? null;
			if ($known === null || (int)$entityFile->id < (int)$known->id)
			{
				$entityFilesByMemberAndCode[$entityFile->entityId][$entityFile->code] = $entityFile;
			}
		}

		$fileIds = [];
		foreach ($entityFilesByMemberAndCode as $entityFilesByCode)
		{
			foreach ($entityFilesByCode as $entityFile)
			{
				if ($entityFile->fileId > 0)
				{
					$fileIds[] = $entityFile->fileId;
				}
			}
		}

		$filesById = [];
		foreach ($this->fileRepository->listByIds(array_values(array_unique($fileIds))) as $file)
		{
			$filesById[$file->id] = $file;
		}

		$result = [];
		foreach ($memberIds as $memberId)
		{
			$signed = $this->makeFile(
				$memberId,
				EntityFileCode::SIGNED,
				$entityFilesByMemberAndCode[$memberId][EntityFileCode::SIGNED] ?? null,
				$filesById,
			);
			$printVersion = $this->makeFile(
				$memberId,
				EntityFileCode::PRINT_VERSION,
				$entityFilesByMemberAndCode[$memberId][EntityFileCode::PRINT_VERSION] ?? null,
				$filesById,
			);

			$result[$memberId] = new RowFiles(
				signed: $signed,
				printVersion: $printVersion,
				viewUrl: $this->makeViewUrl($printVersion ?? $signed),
			);
		}

		return $result;
	}

	public function getByMemberId(int $memberId): ?RowFiles
	{
		return $this->listByMemberIds([$memberId])[$memberId] ?? null;
	}

	/**
	 * @param array<int, \Bitrix\Sign\Item\Fs\File> $filesById
	 */
	private function makeFile(int $memberId, int $code, ?EntityFile $entityFile, array $filesById): ?File
	{
		if ($entityFile === null)
		{
			return null;
		}

		$result = GetSignedB2eFileUrl::createByPreloadedFile(
			EntityType::MEMBER,
			$memberId,
			$code,
			$entityFile,
			$filesById[$entityFile->fileId] ?? null,
		)->launch();

		$data = $result->getData();
		if (!$result->isSuccess() || !isset($data['ext'], $data['url']))
		{
			return null;
		}

		return new File(
			$code,
			$data['ext'],
			$data['url'],
			$entityFile->fileId,
		);
	}

	private function makeViewUrl(?File $file): ?string
	{
		if ($file === null)
		{
			return null;
		}

		$result = (new GetSignedB2eFileUrlForUiViewer([
			'ext' => $file->ext,
			'url' => $file->url,
		]))->launch();

		// a file the viewer cannot show is a regular branch: the row keeps the download url and loses the view one
		return $result->isSuccess() ? ($result->getData()['url'] ?? null) : null;
	}
}
