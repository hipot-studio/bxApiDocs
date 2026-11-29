<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Sign\Item\HandOut\HandOut;

class KitMetadataService
{
	private const FALLBACK_TITLE = 'documents';

	public function __construct(
		private readonly ServiceDocumentService $serviceDocumentService,
		private readonly HandOutTemplateService $templateService,
	)
	{
	}

	/**
	 * @return array{title: string, documentTitles: list<string>, documentTitlesById: array<int, string>}
	 */
	public function get(HandOut $handOut): array
	{
		$documents = $this->serviceDocumentService->listKitComposition($handOut);
		$documentTitles = array_map(
			static fn($document): string => trim((string)$document->title),
			$documents,
		);
		$documentTitlesById = [];
		foreach ($documents as $document)
		{
			if ($document->id !== null)
			{
				$documentTitlesById[$document->id] = trim((string)$document->title);
			}
		}
		$title = trim((string)$this->templateService->resolveFolderTitle($handOut));
		if ($title === '')
		{
			$title = $documentTitles[0] ?? self::FALLBACK_TITLE;
		}

		return [
			'title' => $title === '' ? self::FALLBACK_TITLE : $title,
			'documentTitles' => $documentTitles,
			'documentTitlesById' => $documentTitlesById,
		];
	}
}
