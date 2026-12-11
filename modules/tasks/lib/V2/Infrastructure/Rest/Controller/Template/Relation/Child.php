<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template\Relation;

use Bitrix\Main\Command\Exception\CommandValidationException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Idempotent;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\BooleanResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\TemplateDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\TemplateDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\DomainExceptionMap;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\FieldNotSupportedException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\Relation\Child\ListRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\Template\Relation\DeleteBaseRelationsCommand;
use Bitrix\Tasks\V2\Public\Command\Template\Relation\SetBaseRelationsCommand;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\Relation\RelationTemplateByIdsParams;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\Relation\RelationTemplateParams;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\Relation\RelationTemplateSelect;
use Bitrix\Tasks\V2\Public\Provider\Template\Relation\SubTemplateProvider;

#[DtoType(TemplateDto::class)]
class Child extends RestController
{
	protected ?Context $context = null;

	protected int $userId;

	protected function init(): void
	{
		$this->userId = (int)CurrentUser::get()->getId();
		$this->context = new Context($this->userId);

		parent::init();
	}

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new IsEnabledFilter(),
		];
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_LIST_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_LIST_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function listAction(
		ListRequest $request,
		SubTemplateProvider $provider,
		TemplateDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertCanRead($request->templateId, $this->context);
		$this->assertListControlsAreSupported($request);
		$pagination = $this->getPagination($request->pagination);

		$templates = $provider->getTemplates(new RelationTemplateParams(
			userId: $this->userId,
			templateId: $request->templateId,
			pager: new Pager($pagination->getLimit(), $pagination->getOffset()),
			select: $this->buildSelect($request),
			checkRootAccess: false,
			withSubTemplates: true,
		));

		return new ListResponse(
			$mapper->mapTemplateList($templates, $request, TemplateDtoMapper::DEFAULT_LIST_FIELDS),
		);
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_LIST_BY_IDS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_LIST_BY_IDS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function listByIdsAction(
		array $templateIds,
		SubTemplateProvider $provider,
		TemplateDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertBatch($templateIds, TemplateAccessChecker::RULE_READ, $this->userId);
		$templates = $provider->getTemplatesByIds(new RelationTemplateByIdsParams(
			templateIds: $templateIds,
			userId: $this->userId,
			withSubTemplates: true,
		));

		return new ListResponse($mapper->mapTemplateList($templates));
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_IDS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_IDS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function idsAction(
		array $templateIds,
		SubTemplateProvider $provider,
		TemplateDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertBatch($templateIds, TemplateAccessChecker::RULE_READ, $this->userId);

		return new ListResponse(
			$mapper->mapTemplateList($provider->getTemplatesWithSubTemplateIds($templateIds, $this->userId)),
		);
	}

	#[Idempotent]
	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_ADD_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_ADD_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function addAction(
		int $templateId,
		array $templateIds,
		TemplateAccessChecker $accessChecker,
		bool $noOverride = false,
	): BooleanResponse
	{
		$accessChecker->assertCanRead($templateId, $this->context);
		$accessChecker->assertBatch($templateIds, TemplateAccessChecker::RULE_EDIT, $this->userId);

		try
		{
			$result = (new SetBaseRelationsCommand(
				templateIds: $templateIds,
				userId: $this->userId,
				baseTemplateId: $templateId,
				noOverride: $noOverride,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateId);

		return new BooleanResponse();
	}

	#[Title(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_DELETE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_RELATION_CHILD_DELETE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public function deleteAction(
		array $templateIds,
		TemplateAccessChecker $accessChecker,
	): BooleanResponse
	{
		$accessChecker->assertBatch($templateIds, TemplateAccessChecker::RULE_EDIT, $this->userId);

		try
		{
			$result = (new DeleteBaseRelationsCommand(
				templateIds: $templateIds,
				userId: $this->userId,
			))->run();
		}
		catch (CommandValidationException $exception)
		{
			throw new RequestValidationException($exception->getValidationErrors());
		}

		$this->checkCommandResult($result, $templateIds[0] ?? 0);

		return new BooleanResponse();
	}

	private function getPagination(?PaginationStructure $pagination): PaginationStructure
	{
		$pagination ??= PaginationStructure::create([]);
		if ($pagination->getLimit() < 1)
		{
			throw new InvalidPaginationException(['limit' => $pagination->getLimit()]);
		}

		if ($pagination->getOffset() < 0)
		{
			throw new InvalidPaginationException(['offset' => $pagination->getOffset()]);
		}

		return $pagination;
	}

	private function assertListControlsAreSupported(ListRequest $request): void
	{
		if ($request->filter !== null)
		{
			throw new FieldNotSupportedException('filter');
		}
		if ($request->order !== null)
		{
			throw new FieldNotSupportedException('order');
		}
	}

	private function buildSelect(ListRequest $request): RelationTemplateSelect
	{
		$structured = $request->select?->getStructuredList() ?? [];
		if ($structured === [])
		{
			return new RelationTemplateSelect(TemplateDtoMapper::DEFAULT_LIST_FIELDS);
		}

		$fieldMap = [
			'id' => 'id',
			'title' => 'title',
			'responsibleId' => 'responsible',
			'responsibleCollection' => 'responsible',
			'deadlineAfterTs' => 'deadline',
			'matchesWorkTime' => 'matchesWorkTime',
			'tParamType' => 'type',
			'subTemplateIds' => null,
		];
		$select = ['id'];
		foreach ($structured as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (!is_string($name) || !array_key_exists($name, $fieldMap))
			{
				throw new FieldNotSupportedException((string)$name);
			}

			if ($fieldMap[$name] !== null)
			{
				$select[] = $fieldMap[$name];
			}
		}

		return new RelationTemplateSelect(array_values(array_unique($select)));
	}

	private function checkCommandResult(Result $result, int $entityId): void
	{
		if ($result->isSuccess())
		{
			return;
		}

		foreach ($result->getErrors() as $error)
		{
			$exceptionClass = DomainExceptionMap::resolve($error->getCode());
			if ($exceptionClass === null)
			{
				continue;
			}

			throw match ($exceptionClass)
			{
				NotFoundException::class => new NotFoundException($entityId),
				default => new $exceptionClass(),
			};
		}

		throw new DtoValidationException($result->getErrors());
	}
}
