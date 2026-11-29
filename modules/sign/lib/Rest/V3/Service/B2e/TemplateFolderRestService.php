<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Service\B2e;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\TailResponse;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Operation\Rest\SelectSendableTemplateFolders;
use Bitrix\Sign\Rest\V3\Dto\B2e\TemplateDto;
use Bitrix\Sign\Rest\V3\Dto\B2e\TemplateFolderDto;
use Bitrix\Sign\Rest\V3\Exception\ErrorCode;
use Bitrix\Sign\Rest\V3\Exception\SignRestException;
use Bitrix\Sign\Rest\V3\Request\B2e\GetTemplateFolderRequest;
use Bitrix\Sign\Rest\V3\Request\B2e\TailTemplateFoldersRequest;
use Bitrix\Sign\Result\Operation\Rest\SelectSendableTemplateFoldersResult;

/**
 * The behaviour behind sign.b2e.template.folder.*: the controller admits the call and hands the request over.
 * A page and one bundle are selected by the same rules, so a bundle the page would skip is not found.
 */
final class TemplateFolderRestService
{
	private const CURSOR_FIELD = 'id';

	/** @var \Closure(int, int, ?int): Contract\Operation */
	private readonly \Closure $createSelectOperation;

	/**
	 * @param \Closure(int $limit, int $afterId, ?int $folderId): Contract\Operation|null $createSelectOperation
	 */
	public function __construct(?\Closure $createSelectOperation = null)
	{
		$this->createSelectOperation = $createSelectOperation
			?? static fn(int $limit, int $afterId, ?int $folderId): Contract\Operation =>
				new SelectSendableTemplateFolders($limit, $afterId, $folderId)
		;
	}

	/**
	 * The cursor of the answer is the last examined candidate, a dropped one included.
	 */
	public function tail(TailTemplateFoldersRequest $request): TailResponse
	{
		$result = $this->select($request->getLimit(), $request->getAfterId());

		$folders = new DtoCollection(TemplateFolderDto::class);
		foreach ($result->folders as $folder)
		{
			$folders->add(self::createFolderDto($folder));
		}

		return new TailResponse(
			$folders,
			$result->hasMore,
			self::CURSOR_FIELD,
			$result->lastExaminedId === null ? null : (string)$result->lastExaminedId,
		);
	}

	public function get(GetTemplateFolderRequest $request): GetResponse
	{
		$folder = $this->select(1, folderId: $request->id)->folders[0] ?? null;
		if ($folder === null)
		{
			throw SignRestException::fromCode(ErrorCode::TemplateFolderNotFound);
		}

		$templates = new DtoCollection(TemplateDto::class);
		foreach ($folder['templates'] as $template)
		{
			$templates->add(self::createTemplateDto($template));
		}
		$folderDto = self::createFolderDto($folder);
		$folderDto->templates = $templates;

		return new GetResponse($folderDto);
	}

	private function select(int $limit, int $afterId = 0, ?int $folderId = null): SelectSendableTemplateFoldersResult
	{
		$result = ($this->createSelectOperation)($limit, $afterId, $folderId)->launch();
		if (!$result instanceof SelectSendableTemplateFoldersResult)
		{
			// the operation fails only without a current user, and the admission refuses such a call before
			throw SignRestException::fromCode(ErrorCode::B2eAccessDenied);
		}

		return $result;
	}

	/**
	 * @param array{id: int, title: string, companyId: int, companyName: string, templates: list<array>} $folder
	 */
	private static function createFolderDto(array $folder): TemplateFolderDto
	{
		$folderDto = new TemplateFolderDto();
		$folderDto->id = $folder['id'];
		$folderDto->title = $folder['title'];
		$folderDto->companyId = $folder['companyId'];
		$folderDto->companyName = $folder['companyName'];
		$folderDto->templateCount = count($folder['templates']);

		return $folderDto;
	}

	/**
	 * @param array{
	 *     uid: string,
	 *     title: string,
	 *     companyId: ?int,
	 *     companyName: ?string,
	 *     regionDocumentType: ?string,
	 * } $item
	 */
	private static function createTemplateDto(array $item): TemplateDto
	{
		$template = new TemplateDto();
		$template->uid = $item['uid'];
		$template->title = $item['title'];
		$template->companyId = $item['companyId'];
		$template->companyName = $item['companyName'];
		$template->regionDocumentType = $item['regionDocumentType'];

		return $template;
	}
}
