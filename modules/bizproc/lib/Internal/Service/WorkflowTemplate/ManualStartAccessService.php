<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Integration\Crm\AutomatedSolutionLock;
use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Internal\Access\ManualStartRightsOption;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Provider\PilotVisibilityProvider;
use Bitrix\Bizproc\Public\Provider\TemplateAccessProvider;
use Bitrix\Bizproc\Public\Service\Document\InspectorService;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

final class ManualStartAccessService
{
	/** module => the only entity of the module under the model, null for any entity */
	private const SUPPORTED_DOCUMENTS = [
		'crm' => null,
		'disk' => null,
		'bizproc' => Workflow::class,
	];

	private array $templateTypes = [];

	private array $documentReadAccess = [];

	private array $actualDocumentTypes = [];

	private array $documentCategories = [];

	private array $documentModes = [];

	private array $documentModeAccess = [];

	public function __construct(
		private readonly ManualStartTemplateAvailabilityService $availability
			= new ManualStartTemplateAvailabilityService(),
		private readonly TemplateAccessService $templateAccess = new TemplateAccessService(),
		private readonly AutomatedSolutionLock $solutionLock = new AutomatedSolutionLock(),
		private readonly InspectorService $inspector = new InspectorService(),
		private readonly TemplateAccessProvider $scopeProvider = new TemplateAccessProvider(),
		private readonly PilotVisibilityProvider $pilotVisibility = new PilotVisibilityProvider(),
		private readonly StartListCategoryCondition $categoryCondition = new StartListCategoryCondition(),
	)
	{}

	public function isPolicyApplied(
		int $templateId,
		array $documentType,
		?ContextDto $context,
		?string $templateType = null,
	): bool
	{
		if ($templateId <= 0 || !$this->isModelActiveOn($documentType, $context))
		{
			return false;
		}

		if ($this->templateTypeOf($templateId, $templateType) !== WorkflowTemplateType::Nodes->value)
		{
			return false;
		}

		return $this->hasManualTrigger($templateId, $documentType);
	}

	/**
	 * Reads for the whole list what canStart() of $userId would otherwise read per template: the manual
	 * trigger and, for the "own" scope of the right, the authorship.
	 */
	public function prewarm(int $userId, array $templateTypes, array $documentType, ?ContextDto $context): void
	{
		if (count($documentType) !== 3 || !$this->isModelActiveOn($documentType, $context))
		{
			return;
		}

		$nodeTemplateDocumentTypes = [];
		foreach ($templateTypes as $templateId => $templateType)
		{
			$templateId = (int)$templateId;
			$templateType = (string)$templateType;

			if (
				$templateId > 0
				&& $templateType !== ''
				&& $this->templateTypeOf($templateId, $templateType) === WorkflowTemplateType::Nodes->value
			)
			{
				$nodeTemplateDocumentTypes[$templateId] = $documentType;
			}
		}

		if (!$nodeTemplateDocumentTypes)
		{
			return;
		}

		$availableTemplateIds = $this->availability->getAvailableTemplateIds($nodeTemplateDocumentTypes);
		if ($userId <= 0 || !$availableTemplateIds)
		{
			return;
		}

		$this->templateAccess->warmupAuthorshipForPermission(
			$availableTemplateIds,
			PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START,
			$userId,
		);
	}

	public function isModelActiveOn(array $documentType, ?ContextDto $context): bool
	{
		return
			ManualStartRightsOption::isEnabled()
			&& $context !== null
			&& $context->isManualWebEntry()
			&& $this->isSupportedDocument($documentType)
		;
	}

	public function canReachManualStarts(
		int $userId,
		array $documentType,
		?array $documentId,
		?ContextDto $context,
		array $parameters = [],
	): bool
	{
		if (
			$userId <= 0
			|| !$this->isModelActiveOn($documentType, $context)
			|| $this->isSolutionLocked($documentType, $documentId)
		)
		{
			return false;
		}

		return
			AccessController::getInstance($userId)->isAdmin()
			|| $this->canStartByDocument($userId, $documentType, $documentId)
			|| $this->canReadDocument($userId, $documentType, $documentId, $parameters);
	}

	/**
	 * Whether the start list of the document offers $userId, by the manual start right, a template of the
	 * document type in its default view. One query whatever the number of templates; the templates the list
	 * reaches through the section of a trigger of another document type are not asked about.
	 */
	public function hasStartableTemplate(
		int $userId,
		array $documentType,
		?array $documentId,
		?ContextDto $context,
		array $parameters = [],
	): bool
	{
		if (
			count($documentType) !== 3
			|| !$this->canReachManualStarts($userId, $documentType, $documentId, $context, $parameters)
		)
		{
			return false;
		}

		$scope = $this->canStartByDocument($userId, $documentType, $documentId)
			? []
			: $this->scopeProvider->getEntityFilter($userId, PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START);
		if ($scope === TemplateAccessProvider::FAIL_CLOSED_FILTER)
		{
			return false;
		}

		[$moduleId, $entity, $type] = array_values($documentType);
		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->where('MODULE_ID', $moduleId)
			->where('ENTITY', $entity)
			->where('DOCUMENT_TYPE', $type)
			->where('ACTIVE', 'Y')
			->where('IS_SYSTEM', 'N')
			->where('AUTO_EXECUTE', '<', \CBPDocumentEventType::Automation)
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->setLimit(1)
		;
		$this->availability->restrictToManualStartOn($query, $documentType);

		$categoryId = $this->categoryOf($documentId);
		if ($categoryId !== null)
		{
			$query->where($this->categoryCondition->apply(
				$query,
				$categoryId,
				documentSection: $moduleId . '|' . $type,
			));
		}

		foreach ($this->pilotVisibility->getVisibilityFilter($userId) as $field => $value)
		{
			$query->addFilter($field, $value);
		}

		foreach ($scope as $field => $value)
		{
			if ($field === TemplateAccessProvider::SCOPE_CONDITION_KEY)
			{
				$query->where($value);

				continue;
			}

			$query->addFilter($field, $value);
		}

		return $query->exec()->fetch() !== false;
	}

	public function canStart(
		int $userId,
		int $templateId,
		array $documentType,
		?array $documentId = null,
		array $parameters = [],
	): bool
	{
		if ($userId <= 0 || $templateId <= 0 || $this->isSolutionLocked($documentType, $documentId))
		{
			return false;
		}

		if (AccessController::getInstance($userId)->isAdmin())
		{
			return true;
		}

		return $this->canStartByDocument($userId, $documentType, $documentId)
			|| ($this->canReadDocument($userId, $documentType, $documentId, $parameters)
				&& $this->templateAccess->canManualStart($templateId, $userId));
	}

	private function canStartByDocument(int $userId, array $documentType, ?array $documentId): bool
	{
		if (
			!ManualStartRightsOption::isEnabled()
			|| !$this->isSupportedDocument($documentType)
			|| count($documentType) !== 3
			|| $documentId === null
			|| count($documentId) !== 3
		)
		{
			return false;
		}

		$modes = $this->documentModesOf($userId);
		$readMode = isset($modes[PermissionDictionary::VALUE_VARIATION_DOCUMENT_READ]);
		$writeMode = isset($modes[PermissionDictionary::VALUE_VARIATION_DOCUMENT_WRITE]);
		if (!$readMode && !$writeMode)
		{
			return false;
		}

		$key = serialize([$userId, $documentId, $documentType]);
		if (array_key_exists($key, $this->documentModeAccess))
		{
			return $this->documentModeAccess[$key];
		}

		$this->documentModeAccess[$key] = false;
		try
		{
			$documentService = \CBPRuntime::getRuntime()->getDocumentService();
			if (
				is_a((string)($documentId[1] ?? ''), Workflow::class, true)
				|| !$documentService->isDocumentExists($documentId)
				|| !$this->isDocumentOfType($documentId, $documentType)
			)
			{
				return false;
			}

			$parameters = $this->withDocumentCategory($documentId, []);
			$canRead = $readMode && \CBPDocument::canUserOperateDocument(
				\CBPCanUserOperateOperation::ReadDocument,
				$userId,
				$documentId,
				$parameters,
			);
			$this->documentModeAccess[$key] = $canRead || \CBPDocument::canUserOperateDocument(
				\CBPCanUserOperateOperation::WriteDocument,
				$userId,
				$documentId,
				$parameters,
			);
		}
		catch (\Throwable)
		{
			return false;
		}

		return $this->documentModeAccess[$key];
	}

	private function documentModesOf(int $userId): array
	{
		if (!array_key_exists($userId, $this->documentModes))
		{
			$this->documentModes[$userId] = [];
			$roles = AccessController::getInstance($userId)->getUser()->getRoles();
			foreach (Container::getAccessRepository()->getPermissionsByRoleIds($roles) as $permission)
			{
				if ((int)$permission->getPermissionId() === PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START)
				{
					$this->documentModes[$userId][(int)$permission->getValue()] = true;
				}
			}
		}

		return $this->documentModes[$userId];
	}

	private function isSolutionLocked(array $documentType, ?array $documentId): bool
	{
		if ($this->solutionLock->isLocked($documentType))
		{
			return true;
		}

		return !empty($documentId) && $this->solutionLock->isDocumentLocked($documentId);
	}

	public function canReadDocument(
		int $userId,
		array $documentType,
		?array $documentId,
		array $parameters = [],
	): bool
	{
		$operation = \CBPCanUserOperateOperation::ReadDocument;
		$isDocument = !empty($documentId);
		$key = $userId
			. '@' . ($isDocument ? 'id@' . implode('|', $documentId) . '#' : 'type@')
			. implode('|', $documentType)
		;

		try
		{
			return $this->documentReadAccess[$key] ??= $isDocument
				? $this->isDocumentOfType($documentId, $documentType)
					&& \CBPDocument::canUserOperateDocument(
						$operation,
						$userId,
						$documentId,
						$this->withDocumentCategory($documentId, $parameters),
					)
				: \CBPDocument::canUserOperateDocumentType($operation, $userId, $documentType, $parameters)
			;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * Hands the category read for the start list to the CRM check of the right, which reads it once more otherwise.
	 */
	private function withDocumentCategory(array $documentId, array $parameters): array
	{
		if (!array_key_exists('DocumentCategoryId', $parameters))
		{
			$categoryId = $this->categoryOf($documentId);
			if ($categoryId !== null)
			{
				$parameters['DocumentCategoryId'] = $categoryId;
			}
		}

		return $parameters;
	}

	/**
	 * The category the start list reads for a CRM document, null for any other one.
	 */
	private function categoryOf(?array $documentId): ?int
	{
		if (($documentId[0] ?? null) !== 'crm')
		{
			return null;
		}

		$key = implode('|', $documentId);
		if (!array_key_exists($key, $this->documentCategories))
		{
			$this->documentCategories[$key] = \CBPRuntime::getRuntime()
				->getDocumentService()
				->getDocumentCategoryId($documentId)
			;
		}

		return $this->documentCategories[$key];
	}

	private function isDocumentOfType(array $documentId, array $documentType): bool
	{
		if (count($documentType) !== 3)
		{
			return false;
		}

		$actualType = $this->actualTypeOf($documentId);

		return $actualType !== null && \CBPHelper::isEqualDocument($actualType, $documentType);
	}

	private function actualTypeOf(array $documentId): ?array
	{
		$key = implode('|', $documentId);
		if (!array_key_exists($key, $this->actualDocumentTypes))
		{
			$this->actualDocumentTypes[$key] = $this->inspector->getComplexType($documentId);
		}

		return $this->actualDocumentTypes[$key];
	}

	private function isSupportedDocument(array $documentType): bool
	{
		$moduleId = (string)($documentType[0] ?? '');
		if (!array_key_exists($moduleId, self::SUPPORTED_DOCUMENTS))
		{
			return false;
		}

		$entity = self::SUPPORTED_DOCUMENTS[$moduleId];

		return $entity === null || (string)($documentType[1] ?? '') === $entity;
	}

	private function hasManualTrigger(int $templateId, array $documentType): bool
	{
		if (count($documentType) !== 3)
		{
			return false;
		}

		return $this->availability->getAvailableTemplateIds([$templateId => $documentType]) !== [];
	}

	private function templateTypeOf(int $templateId, ?string $knownType): string
	{
		if ($knownType !== null)
		{
			return $this->templateTypes[$templateId] = $knownType;
		}

		if (!array_key_exists($templateId, $this->templateTypes))
		{
			$row =
				WorkflowTemplateTable::query()
					->setSelect(['TYPE'])
					->where('ID', $templateId)
					->setLimit(1)
					->exec()
					->fetch()
			;

			$this->templateTypes[$templateId] = (string)($row['TYPE'] ?? '');
		}

		return $this->templateTypes[$templateId];
	}
}
