<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Exceptions\AccessDeniedException;
use Bitrix\AiAssistant\Exceptions\ObjectNotFoundException;
use Bitrix\BIConnector\Internal\Operation\DataConnection\DataConnectionArgumentContract;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\V3\Mcp\Schema\ToolInputSchema;
use Bitrix\Rest\V3\Mcp\Tool\RestMethodTool;
use Bitrix\Rest\V3\Schema\MethodDescription;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\Rest\V3\Mcp\Description\ToolDescriptionBuilder;
use Bitrix\Rest\V3\Mcp\Execution\RestMethodInvoker;
use Bitrix\Rest\V3\Schema\SchemaManager;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\BIConnector\Infrastructure\Rest\Access\DataConnectionAccessChecker;
use Bitrix\Rest\V3\Mcp\Access\MethodAccessCheckerInterface;
use Bitrix\Rest\V3\Mcp\ToolSet\RestToolSetProvider;

final class DataConnectionToolSet extends RestToolSetProvider
{
	private const METHODS = [
		'get_connection_capabilities' => 'biconnector.connection.capabilities.get',
		'get_data_connection_skill' => 'biconnector.connection.skill.get',
		'list_connections' => 'biconnector.connection.list',
		'get_connection' => 'biconnector.connection.get',
		'prepare_connection' => 'biconnector.connection.prepare',
		'get_connection_schema' => 'biconnector.connection.schema.get',
		'get_connection_sample' => 'biconnector.connection.sample.get',
		'verify_connection' => 'biconnector.connection.verify',
		'create_external_table' => 'biconnector.connectiontable.add',
	];
	private readonly MethodAccessCheckerInterface $methodChecker;
	private readonly RestMethodInvoker $nativeInvoker;
	private ?DataConnectionAccessChecker $familyChecker = null;

	public function __construct(
		?SchemaManager $schemaManager = null,
		?ToolDescriptionBuilder $toolDescriptionBuilder = null,
		?RestMethodInvoker $restMethodInvoker = null,
		private readonly ?TracedLogger $tracedLogger = null,
		?MethodAccessCheckerInterface $accessChecker = null,
	)
	{
		$this->methodChecker = $accessChecker ?? new DataConnectionAccessChecker();
		$this->nativeInvoker = $restMethodInvoker ?? new RestMethodInvoker();
		parent::__construct($schemaManager, $toolDescriptionBuilder, $this->nativeInvoker,
			$tracedLogger, $this->methodChecker);
	}

	public function getCode(): string
	{
		return 'bi_data_connection';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto('BI Data Connection', 'Connect native data sources to BI.');
	}

	public function canList(int $userId): bool
	{
		$checker = $this->getAccessChecker();
		$this->familyChecker ??= $checker instanceof DataConnectionAccessChecker
			? $checker : new DataConnectionAccessChecker();

		return $this->familyChecker->isAvailable($userId);
	}

	public function canRun(int $userId): bool
	{
		return $this->canList($userId);
	}

	public function getProviderToolDefinitionsGenerator(
		int $userId,
		?RequestSubjectDto $subject = null,
	): \Generator
	{
		if (!$this->canList($userId))
		{
			return;
		}
		foreach (parent::getProviderToolDefinitionsGenerator($userId, $subject) as $description)
		{
			$method = $this->findAcceptedMethod($description->name);
			if ($method !== null && $this->getAccessChecker()->canAccess($method, $userId))
			{
				yield $this->withArgumentSchema($description, $method->actionUri);
			}
		}
	}

	public function getProviderToolDescription(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ?ToolDescriptionDto
	{
		if (!isset(self::METHODS[$toolName]) || !$this->canList($userId))
		{
			return null;
		}
		$description = parent::getProviderToolDescription($toolName, $userId, $subject);
		$method = $this->findAcceptedMethod($toolName);

		return $description !== null && $method !== null && $this->getAccessChecker()->canAccess($method, $userId)
			? $this->withArgumentSchema($description, $method->actionUri) : null;
	}

	public function getProviderToolExecutor(
		string $toolName,
		int $userId,
		?RequestSubjectDto $subject = null,
	): ToolContract|SubjectAwareToolContract
	{
		if (!$this->canRun($userId))
		{
			throw new AccessDeniedException();
		}

		if (!isset(self::METHODS[$toolName]))
		{
			throw new ObjectNotFoundException("Tool {$toolName} not found.");
		}
		$executor = parent::getProviderToolExecutor($toolName, $userId, $subject);
		$method = $this->findAcceptedMethod($toolName);
		if ($method === null)
		{
			throw new ObjectNotFoundException("Tool {$toolName} not found.");
		}
		if (!$this->getAccessChecker()->canAccess($method, $userId))
		{
			throw new AccessDeniedException();
		}

		return new RestMethodTool(
			$this->tracedLogger ?? ServiceLocator::getInstance()->get(TracedLogger::class),
			$this->withArgumentSchema($executor->getFullDescription(), $method->actionUri),
			$method,
			$this->nativeInvoker,
			$this->getAccessChecker(),
		);
	}

	public function getRegistryToolNames(): array
	{
		return array_values(array_filter(parent::getRegistryToolNames(),
			fn(string $name): bool => $this->findAcceptedMethod($name) !== null));
	}

	private function findAcceptedMethod(string $toolName): ?MethodDescription
	{
		$uri = self::METHODS[$toolName] ?? null;
		if ($uri === null)
		{
			return null;
		}
		$method = $this->getAllMethodDescriptions()[$uri] ?? null;
		if (
			$method === null || $method->module !== $this->getOwnerModuleId() || $method->actionUri !== $uri
			|| $method->isMcpExportSuppressed() || $method->mcpTool === null || !$method->mcpTool->export
			|| $method->mcpTool->toolSetCode !== $this->getCode() || $method->mcpTool->nameOverride !== $toolName
		)
		{
			return null;
		}

		return $method;
	}

	private function withArgumentSchema(ToolDescriptionDto $description, string $uri): ToolDescriptionDto
	{
		return new ToolDescriptionDto($description->name, $description->description,
			new ToolInputSchema(['type' => 'object'] + DataConnectionArgumentContract::forMethod($uri)),
			$description->annotations);
	}

	protected function getOwnerModuleId(): string
	{
		return 'biconnector';
	}

	protected function getAccessChecker(): MethodAccessCheckerInterface
	{
		return $this->methodChecker;
	}
}
