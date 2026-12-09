<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowTemplate;

use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Integration\Intranet\ToolsManager;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotTemplateSettings;
use Bitrix\Bizproc\Public\Entity\Document\Workflow;
use Bitrix\Bizproc\Public\Feature\Node\ManualStartNodeFlag;
use Bitrix\Bizproc\Public\Provider\PilotVisibilityProvider;
use Bitrix\Bizproc\Public\Provider\TemplateAccessProvider;
use Bitrix\Bizproc\Public\Service\WorkflowTemplate\PilotVersionResolver;
use Bitrix\Bizproc\Starter\Dto\ContextDto;
use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateUserOptionTable;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

/**
 * The templates an employee starts by the node of the manual start from the Automation section, without a
 * document. The node is found by its exact code: the other manual start triggers are not its rows.
 */
final class ManualStartNodeService
{
	public const TRIGGER_TYPE = 'AutomationManualStartTrigger';

	private \Closure $isBizprocToolAvailable;

	/** @var array<string, bool> userId|templateId => the employee may start the template */
	private array $startDecisions = [];

	/** @var array<string, string|null> userId|templateId => the name of the node that starts */
	private array $triggerNames = [];

	public function __construct(
		private readonly ManualStartAccessService $manualStartAccess = new ManualStartAccessService(),
		private readonly TemplateAccessProvider $scopeProvider = new TemplateAccessProvider(),
		private readonly PilotVisibilityProvider $pilotVisibility = new PilotVisibilityProvider(),
		private readonly PilotVersionResolver $versionResolver = new PilotVersionResolver(),
		?\Closure $isBizprocToolAvailable = null,
	)
	{
		$this->isBizprocToolAvailable = $isBizprocToolAvailable
			?? static fn(): bool => ToolsManager::getInstance()->isBizprocAvailable()
		;
	}

	public function isAvailableFor(int $userId): bool
	{
		return
			$userId > 0
			&& Feature::isEnabled(ManualStartNodeFlag::class)
			&& \CBPRuntime::isFeatureEnabled()
			&& ($this->isBizprocToolAvailable)()
			&& $this->isIntranetUser($userId)
		;
	}

	/**
	 * @return list<int> ordered by the name of the template
	 */
	public function findStartableTemplateIds(int $userId, string $nameQuery = ''): array
	{
		$query = $this->buildOrderedStartableQuery($userId, $nameQuery);
		if ($query === null)
		{
			return [];
		}

		$result = $query->exec();
		$templateIds = [];
		while ($row = $result->fetch())
		{
			$templateIds[] = (int)$row['ID'];
		}

		return $templateIds;
	}

	/**
	 * @return list<array{ID: int|string, NAME: string, DESCRIPTION: string, USER_ID: int|string,
	 *     PINNED_ID: int|string|null}>
	 */
	public function findStartableTemplateRows(int $userId, string $nameQuery = ''): array
	{
		$query = $this->buildOrderedStartableQuery($userId, $nameQuery);
		if ($query === null)
		{
			return [];
		}

		$query
			->setSelect(['ID', 'NAME', 'DESCRIPTION', 'USER_ID', 'PINNED_ID' => 'PINNED.ID'])
			->registerRuntimeField(
				new Reference(
					'PINNED',
					WorkflowTemplateUserOptionTable::class,
					Join::on('this.ID', 'ref.TEMPLATE_ID')
						->where('ref.USER_ID', $userId)
						->where('ref.OPTION_CODE', WorkflowTemplateUserOptionTable::PINNED)
					,
					['join_type' => Join::TYPE_LEFT],
				),
			)
		;

		$result = $query->exec();
		$rows = [];
		while ($row = $result->fetch())
		{
			$rows[] = $row;
		}

		return $rows;
	}

	private function buildOrderedStartableQuery(int $userId, string $nameQuery): ?Query
	{
		$query = $this->buildStartableQuery($userId);
		if ($query === null)
		{
			return null;
		}

		$nameQuery = trim($nameQuery);
		if ($nameQuery !== '')
		{
			$query->whereLike('NAME', '%' . $nameQuery . '%');
		}

		return $query->setOrder(['NAME' => 'ASC', 'ID' => 'ASC']);
	}

	public function canStart(int $userId, int $templateId): bool
	{
		return $this->startDecisions[$userId . '|' . $templateId] ??= $this->findStartable($userId, $templateId);
	}

	/**
	 * The node that starts the template: the first row of the registry by its name, provided the version that
	 * acts for the employee has it active. The scheme of the template is not loaded.
	 */
	public function resolveTriggerName(int $userId, int $templateId): ?string
	{
		$key = $userId . '|' . $templateId;
		if (!array_key_exists($key, $this->triggerNames))
		{
			$this->triggerNames[$key] = $this->findTriggerName($userId, $templateId);
		}

		return $this->triggerNames[$key];
	}

	/**
	 * The only check of a start without a document the action and the form of the start ask.
	 */
	public function isDocumentlessStartAllowed(
		int $userId,
		int $templateId,
		array $documentType,
		?string $triggerType,
	): bool
	{
		return
			$triggerType === self::TRIGGER_TYPE
			&& count($documentType) === 3
			&& \CBPHelper::isEqualDocument(array_values($documentType), Workflow::getComplexType())
			&& $this->canStart($userId, $templateId)
			&& $this->resolveTriggerName($userId, $templateId) !== null
		;
	}

	private function findStartable(int $userId, int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		$query = $this->buildStartableQuery($userId);
		if ($query === null)
		{
			return false;
		}

		return $query->where('ID', $templateId)->setLimit(1)->exec()->fetch() !== false;
	}

	private function findTriggerName(int $userId, int $templateId): ?string
	{
		if ($templateId <= 0)
		{
			return null;
		}

		[$moduleId, $entity, $type] = Workflow::getComplexType();
		$row = WorkflowTemplateTriggerTable::query()
			->setSelect(['TRIGGER_NAME'])
			->where('TEMPLATE_ID', $templateId)
			->where('TRIGGER_TYPE', self::TRIGGER_TYPE)
			->where('MODULE_ID', $moduleId)
			->where('ENTITY', $entity)
			->where('DOCUMENT_TYPE', $type)
			->setOrder(['TRIGGER_NAME' => 'ASC'])
			->setLimit(1)
			->exec()
			->fetch()
		;
		if (!$row)
		{
			return null;
		}

		$triggerName = (string)$row['TRIGGER_NAME'];
		$version = $this->versionResolver->resolve($templateId, $userId, ManualStartSurface::TriggerButton->value);
		if (!$version->isPilot)
		{
			return $triggerName;
		}

		$nodes = $version->executableFields['TEMPLATE'][0]['Children'] ?? [];

		return $this->hasActiveNode(is_array($nodes) ? $nodes : [], $triggerName) ? $triggerName : null;
	}

	private function hasActiveNode(array $nodes, string $name): bool
	{
		foreach ($nodes as $node)
		{
			if (
				is_array($node)
				&& ($node['Name'] ?? null) === $name
				&& ($node['Type'] ?? null) === self::TRIGGER_TYPE
				&& ($node['Activated'] ?? 'Y') !== 'N'
			)
			{
				return true;
			}
		}

		return false;
	}

	private function buildStartableQuery(int $userId): ?Query
	{
		if (!$this->isAvailableFor($userId))
		{
			return null;
		}

		$documentType = Workflow::getComplexType();
		$scope = $this->getRightsScope($userId, $documentType);
		if ($scope === null)
		{
			return null;
		}

		[$moduleId, $entity, $type] = $documentType;
		$nodeTemplateIds = WorkflowTemplateTriggerTable::query()
			->setSelect(['TEMPLATE_ID'])
			->where('TRIGGER_TYPE', self::TRIGGER_TYPE)
			->where('MODULE_ID', $moduleId)
			->where('ENTITY', $entity)
			->where('DOCUMENT_TYPE', $type)
		;

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID'])
			->whereIn('ID', $nodeTemplateIds)
			->whereNotIn('ID', $this->buildNeverPublishedQuery())
			->where('ACTIVE', 'Y')
			->where('IS_SYSTEM', 'N')
			->where('TYPE', WorkflowTemplateType::Nodes->value)
			->where('AUTO_EXECUTE', '<', \CBPDocumentEventType::Automation)
			->where(
				Query::filter()
					->logic('or')
					->where('CREATE_SOURCE', CreateSource::User->value)
					->whereNull('CREATE_SOURCE')
			)
		;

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

		return $query;
	}

	/**
	 * The templates never published at all: no common version and no pilot either. The pilot visibility rule
	 * narrows only the templates published to a pilot, so the stub the editor creates has to be cut off here.
	 * The common version is read the way a whole list reads it - an empty stored revision means none, while
	 * a missing one belongs to a template written before the revision existed, and saving was publishing then.
	 */
	private function buildNeverPublishedQuery(): Query
	{
		$pilotPublishedIds = WorkflowTemplateSettingsTable::query()
			->setSelect(['TEMPLATE_ID'])
			->where('NAME', PilotTemplateSettings::PILOT_PUBLISHED)
			->where('VALUE', PilotTemplateSettings::PILOT_PUBLISHED_VALUE)
		;

		return WorkflowTemplateSettingsTable::query()
			->setSelect(['TEMPLATE_ID'])
			->where('NAME', PilotTemplateSettings::COMMON_SCHEME_REVISION)
			->where(
				Query::filter()
					->logic('or')
					->where('VALUE', '')
					->whereNull('VALUE')
			)
			->whereNotIn('TEMPLATE_ID', $pilotPublishedIds)
		;
	}

	/**
	 * The area of the templates the employee may start, as a filter of the same query; null when there is none.
	 */
	private function getRightsScope(int $userId, array $documentType): ?array
	{
		$context = ContextDto::manualWebEntry('bizproc', ManualStartSurface::TriggerButton);
		if ($this->manualStartAccess->isModelActiveOn($documentType, $context))
		{
			if (!$this->manualStartAccess->canReachManualStarts($userId, $documentType, null, $context))
			{
				return null;
			}

			$scope = $this->scopeProvider->getEntityFilter(
				$userId,
				PermissionDictionary::BIZPROC_TEMPLATE_MANUAL_START,
			);

			return $scope === TemplateAccessProvider::FAIL_CLOSED_FILTER ? null : $scope;
		}

		$canStart = \CBPDocument::canUserOperateDocumentType(
			\CBPCanUserOperateOperation::StartWorkflow,
			$userId,
			$documentType,
		);

		return $canStart ? [] : null;
	}

	private function isIntranetUser(int $userId): bool
	{
		return !Loader::includeModule('intranet') || \Bitrix\Intranet\Util::isIntranetUser($userId);
	}
}
