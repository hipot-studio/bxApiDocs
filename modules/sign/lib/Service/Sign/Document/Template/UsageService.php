<?php

namespace Bitrix\Sign\Service\Sign\Document\Template;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Contract\Document\TemplateUsagePlaceFinderInterface;
use Bitrix\Sign\Item\Document\TemplateCollection;
use Bitrix\Sign\Item\Document\TemplateFolder;
use Bitrix\Sign\Item\Document\TemplateFolderCollection;
use Bitrix\Sign\Repository\Document\TemplateFolderRelationRepository;
use Bitrix\Sign\Repository\Document\TemplateFolderRepository;
use Bitrix\Sign\Repository\Document\TemplateRepository;
use Bitrix\Sign\Result\Service\Sign\Document\Template\TemplateUsagesResult;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Type\Template\EntityType;

/**
 * Tells where a template is occupied before it is deleted: the folder holding it and the places in
 * processes. The places come from a port, so an unfinished search is reported as such and never
 * blocks the deletion itself.
 */
final class UsageService
{
	/**
	 * The popup shows a short list, and the search is allowed to stop on the last shown place: the
	 * limit is the cost of the answer, not a display detail.
	 */
	public const PLACES_LIMIT = 5;

	public const ERROR_CODE_TEMPLATE_NOT_FOUND = 'TEMPLATE_NOT_FOUND';

	private readonly TemplateRepository $templateRepository;
	private readonly TemplateFolderRepository $templateFolderRepository;
	private readonly TemplateFolderRelationRepository $templateFolderRelationRepository;
	private readonly AccessService $accessService;
	private readonly TemplateUsagePlaceFinderInterface $placeFinder;

	public function __construct(
		?TemplateRepository $templateRepository = null,
		?TemplateFolderRepository $templateFolderRepository = null,
		?TemplateFolderRelationRepository $templateFolderRelationRepository = null,
		?AccessService $accessService = null,
		?TemplateUsagePlaceFinderInterface $placeFinder = null,
	)
	{
		$container = Container::instance();
		$this->templateRepository = $templateRepository ?? $container->getDocumentTemplateRepository();
		$this->templateFolderRepository = $templateFolderRepository ?? $container->getTemplateFolderRepository();
		$this->templateFolderRelationRepository = $templateFolderRelationRepository
			?? $container->getTemplateFolderRelationRepository();
		$this->accessService = $accessService ?? $container->getTemplateAccessService();
		$this->placeFinder = $placeFinder ?? $container->getTemplateUsagePlaceFinder();
	}

	/**
	 * The right to read the template itself is checked by the entry point: the action carries the
	 * ActionAccess attribute. A new caller brings its own check - the folder title is the only thing
	 * this service guards on its own.
	 */
	public function getUsagesByTemplateId(int $templateId): Main\Result|TemplateUsagesResult
	{
		if ($templateId < 1)
		{
			return (new Main\Result())->addError(
				new Error('Template not found', self::ERROR_CODE_TEMPLATE_NOT_FOUND),
			);
		}

		$template = $this->templateRepository->getById($templateId);
		if ($template === null)
		{
			return (new Main\Result())->addError(
				new Error('Template not found', self::ERROR_CODE_TEMPLATE_NOT_FOUND),
			);
		}

		$folder = $this->resolveVisibleFolder($templateId);
		$search = $this->placeFinder->findByTemplateUid((string)$template->uid, self::PLACES_LIMIT);

		return TemplateUsagesResult::create(
			folderId: $folder?->id,
			folderTitle: $folder?->title,
			places: $search->places,
			placesChecked: $search->checked,
			placesComplete: $search->complete,
		);
	}

	/**
	 * A template can be deleted by a user who is not allowed to read the folder it lies in, so the
	 * title of the folder is served only after a read check of the folder itself.
	 */
	private function resolveVisibleFolder(int $templateId): ?TemplateFolder
	{
		$relation = $this->templateFolderRelationRepository
			->getByEntityIdAndType($templateId, EntityType::TEMPLATE)
		;
		if ($relation === null || $relation->parentId < 1)
		{
			return null;
		}

		$folder = $this->templateFolderRepository->getById($relation->parentId);
		if ($folder === null)
		{
			return null;
		}

		$accessResult = $this->accessService->hasAccessToReadTemplateEntities(
			new TemplateCollection(),
			new TemplateCollection(),
			new TemplateFolderCollection($folder),
		);

		return $accessResult->isSuccess() ? $folder : null;
	}
}
