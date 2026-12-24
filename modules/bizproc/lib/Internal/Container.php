<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal;

use Bitrix\Bizproc\Internal\Access\Service\TemplateAuthorshipProvider;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugRepository;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugSessionRepository;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugTraceRepository;
use Bitrix\Bizproc\Internal\Repository\Access\AccessRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentAccessRequestRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\ManagedAgentInstanceRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\AiAgent\ManagedAgentResourceRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\Mapper\AccessPermissionMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\AccessRoleMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\ManagedAgentInstanceMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\ManagedAgentResourceMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugOrmMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugSessionOrmMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\DebugTraceOrmMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\DataViewMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\StorageFieldMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\StorageItemMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\StorageTypeMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\TaskArchiveMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\TaskArchiveTasksMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\TaskMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\TaskUserMapper;
use Bitrix\Bizproc\Internal\Repository\Mapper\WorkflowStateMapper;
use Bitrix\Bizproc\Internal\Repository\DataViewRepository\DataViewRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\StorageFieldRepository\StorageFieldRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\StorageItemRepository\StorageItemRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\StorageTypeRepository\StorageTypeRepositoryInterface;
use Bitrix\Bizproc\Internal\Repository\TaskArchiveRepository\TaskArchiveRepository;
use Bitrix\Bizproc\Internal\Repository\TaskArchiveRepository\TaskArchiveTasksRepository;
use Bitrix\Bizproc\Internal\Repository\TaskRepository\TaskRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowStateRepository\WorkflowStateRepository;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\WorkflowTemplateRepository;
use Bitrix\Bizproc\Internal\Service\Debugger\DebugServiceInterface;
use Bitrix\Bizproc\Internal\Service\Debugger\DebugSessionService;
use Bitrix\Bizproc\Internal\Service\Trigger\SectionService;
use Bitrix\Bizproc\Internal\Service\User\Iterator\UserIteratorSourceRegistry;
use Bitrix\Bizproc\Internal\Service\Storage\StorageLimitsService;
use Bitrix\Bizproc\Public\Command\WorkflowState\ClearStuckWorkflowCommand\ClearStuckWorkflowCommandHandler;
use Bitrix\Bizproc\Internal\Service\StorageField\StorageFieldValidatorService;
use Bitrix\Bizproc\Public\Service\Task\ArchiveTaskService;
use Bitrix\Bizproc\Internal\Repository\StorageItemRepository\StorageFieldValueRepository;
use Bitrix\Bizproc\Internal\Model\StorageRecordDataTable;
use Bitrix\Main\DI\ServiceLocator;

class Container
{
	protected array $types = [];

	public static function getInstance(): ?self
	{
		return self::getService('bizproc.internal.container');
	}

	private static function getService(string $name): mixed
	{
		$prefix = 'bizproc.';
		if (mb_strpos($name, $prefix) !== 0)
		{
			$name = $prefix . $name;
		}
		$locator = ServiceLocator::getInstance();

		return $locator->has($name)
			? $locator->get($name)
			: null
		;
	}

	public static function getWorkflowStateRepository(): ?WorkflowStateRepository
	{
		return self::getService('bizproc.workflow.state.repository');
	}

	public static function getWorkflowStatRepositoryMapper(): ?WorkflowStateMapper
	{
		return self::getService('bizproc.workflow.state.repository.mapper');
	}

	public static function getStorageTypeRepository(): ?StorageTypeRepositoryInterface
	{
		return self::getService('bizproc.storage.type.repository');
	}

	public static function getAccessRepository(): ?AccessRepositoryInterface
	{
		return self::getService('bizproc.access.repository');
	}

	public static function getTemplateAuthorshipProvider(): ?TemplateAuthorshipProvider
	{
		return self::getService('bizproc.access.template.authorship.provider');
	}

	public static function getAccessRoleMapper(): ?AccessRoleMapper
	{
		return self::getService('bizproc.access.repository.mapper.role');
	}

	public static function getAccessPermissionMapper(): ?AccessPermissionMapper
	{
		return self::getService('bizproc.access.repository.mapper.permission');
	}

	public static function getStorageItemRepository(): ?StorageItemRepositoryInterface
	{
		return self::getService('bizproc.storage.item.repository');
	}

	public static function getStorageFieldRepository(): ?StorageFieldRepositoryInterface
	{
		return self::getService('bizproc.storage.field.repository');
	}

	public static function getDataViewRepository(): ?DataViewRepositoryInterface
	{
		return self::getService('bizproc.storage.data_view.repository');
	}

	public static function getDataViewRepositoryMapper(): ?DataViewMapper
	{
		return self::getService('bizproc.storage.data_view.repository.mapper');
	}

	public static function getWorkflowTemplateRepository(): ?WorkflowTemplateRepository
	{
		return self::getService('bizproc.workflow.template.repository');
	}

	public static function getSectionService(): SectionService
	{
		return self::getService('bizproc.trigger.section.service');
	}

	public static function getStorageTypeRepositoryMapper(): ?StorageTypeMapper
	{
		return self::getService('bizproc.storage.type.repository.mapper');
	}

	public static function getStorageItemRepositoryMapper(): ?StorageItemMapper
	{
		return self::getService('bizproc.storage.item.repository.mapper');
	}

	public static function getStorageFieldRepositoryMapper(): ?StorageFieldMapper
	{
		return self::getService('bizproc.storage.field.repository.mapper');
	}

	public static function getTaskRepository(): ?TaskRepository
	{
		return self::getService('bizproc.task.repository');
	}

	public static function getTaskRepositoryMapper(): ?TaskMapper
	{
		return self::getService('bizproc.task.repository.mapper');
	}

	public static function getTaskUserRepositoryMapper(): ?TaskUserMapper
	{
		return self::getService('bizproc.task.user.repository.mapper');
	}

	public static function getTaskArchiveRepositoryMapper(): ?TaskArchiveMapper
	{
		return self::getService('bizproc.task.archive.repository.mapper');
	}

	public static function getTaskArchiveRepository(): ?TaskArchiveRepository
	{
		return self::getService('bizproc.task.archive.repository');
	}

	public static function getTaskArchiveTasksRepositoryMapper(): ?TaskArchiveTasksMapper
	{
		return self::getService('bizproc.task.archive.tasks.repository.mapper');
	}

	public static function getTaskArchiveTasksRepository(): ?TaskArchiveTasksRepository
	{
		return self::getService('bizproc.task.archive.tasks.repository');
	}

	public static function getArchiveTaskService(): ?ArchiveTaskService
	{
		return self::getService('bizproc.archive.task.service');
	}

	public static function getClearStuckWorkflowCommandHandler(): ClearStuckWorkflowCommandHandler
	{
		return self::getService('bizproc.clear.stuck.workflow.command.handler');
	}

	public static function getDebugRepositoryMapper(): ?DebugOrmMapper
	{
		return self::getService('bizproc.debugger.debug.repository.mapper');
	}

	public static function getDebugRepository(): ?DebugRepository
	{
		return self::getService('bizproc.debugger.debug.repository');
	}

	public static function getDebugSessionRepositoryMapper(): ?DebugSessionOrmMapper
	{
		return self::getService('bizproc.debugger.debug_session.repository.mapper');
	}

	public static function getDebugSessionRepository(): ?DebugSessionRepository
	{
		return self::getService('bizproc.debugger.debug_session.repository');
	}

	public static function getDebugTraceRepositoryMapper(): ?DebugTraceOrmMapper
	{
		return self::getService('bizproc.debugger.debug_trace.repository.mapper');
	}

	public static function getDebugTraceRepository(): ?DebugTraceRepository
	{
		return self::getService('bizproc.debugger.debug_trace.repository');
	}

	public static function getDebugSessionService(): ?DebugSessionService
	{
		return self::getService('bizproc.debugger.debug_session.service');
	}

	public static function getDebugService(): ?DebugServiceInterface
	{
		return self::getService('bizproc.debugger.debug.service');
	}

	public static function getStorageFieldValueRepository(): ?StorageFieldValueRepository
	{
		return self::getService('bizproc.storage.field.value.repository');
	}

	public static function getStorageFieldValidatorService(): ?StorageFieldValidatorService
	{
		return self::getService('bizproc.storage.field.validator');
	}

	public static function getStorageRecordDataManager(): ?StorageRecordDataTable
	{
		return self::getService('bizproc.storage.item.model');
	}

	public static function getStorageLimitsService(): ?StorageLimitsService
	{
		return self::getService('bizproc.service.storage.limits');
	}

	public static function getManagedAgentInstanceRepositoryMapper(): ?ManagedAgentInstanceMapper
	{
		return self::getService('bizproc.ai_agent.managed_instance.repository.mapper');
	}

	public static function getManagedAgentInstanceRepository(): ?ManagedAgentInstanceRepositoryInterface
	{
		return self::getService('bizproc.ai_agent.managed_instance.repository');
	}

	public static function getManagedAgentResourceRepositoryMapper(): ?ManagedAgentResourceMapper
	{
		return self::getService('bizproc.ai_agent.managed_resource.repository.mapper');
	}

	public static function getManagedAgentResourceRepository(): ?ManagedAgentResourceRepositoryInterface
	{
		return self::getService('bizproc.ai_agent.managed_resource.repository');
	}

	public static function getAgentMembershipRepository(): ?AgentMembershipRepositoryInterface
	{
		return self::getService('bizproc.ai_agent.access.member.repository');
	}

	public static function getAgentAccessRequestRepository(): ?AgentAccessRequestRepositoryInterface
	{
		return self::getService('bizproc.ai_agent.access.request.repository');
	}

	public static function getUserIteratorSourceRegistry(): UserIteratorSourceRegistry
	{
		$name = 'bizproc.user.iterator.source.registry';
		$locator = ServiceLocator::getInstance();
		if (!$locator->has($name))
		{
			$locator->addInstance($name, new UserIteratorSourceRegistry());
		}

		return $locator->get($name);
	}
}
