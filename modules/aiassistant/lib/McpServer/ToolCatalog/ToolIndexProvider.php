<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpServer\ToolCatalog;

use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Definition\Tool\ToolNameFormatter;
use Bitrix\AiAssistant\Definition\ToolManager;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroupCatalog;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

/**
 * The walk over DefinitionRegistry the box tool catalog is built from. Controller\Mcp::index no
 * longer shares it: the cloud index is built on ToolManager::listTools.
 *
 * Only tool sets with an effective product group are published here, see isPublishedExternally().
 */
class ToolIndexProvider
{
	/** @var array<string, bool> origin per module id, valid for one request */
	private array $coreModules = [];

	public function __construct(
		private readonly ToolManager $toolManager,
		private readonly TracedLogger $tracedLogger,
	)
	{
	}

	/**
	 * The flat catalog name of a tool: the bare tool name for a tool of a kernel module, and the
	 * module id in front of it for everything else. The name never carries the definition, so the
	 * same class registered in two definitions is one tool. ToolNameFormatter has the last word, so
	 * the result is always a legal MCP name of at most 64 characters.
	 *
	 * ToolNameFormatter::sanitize() replaces every character outside [a-zA-Z0-9_-] with '-', collapses
	 * runs of '-' and of '_', and trims them off the ends. So the prefix of a third-party module is not
	 * the module id verbatim: 'vendor.module' yields 'vendor-module_', not 'vendor_module_'. Module ids
	 * that differ only in those characters therefore share one prefix, and the tools behind them
	 * collide on one catalog name - resolved by the same fail-closed comparator as any other
	 * collision: one class keeps the name, the other is dropped and logged.
	 */
	public function buildToolName(string $moduleId, string $toolName): string
	{
		return ToolNameFormatter::format(
			$this->isCoreModule($moduleId) ? $toolName : $moduleId . '_' . $toolName,
		);
	}

	/**
	 * The one order that decides which class owns a name, used both while building the catalog and
	 * while resolving a call: a kernel module beats a third-party one, a Bitrix class beats a foreign
	 * one, and of two classes left the lexicographically smaller FQCN wins. An FQCN is unique, so
	 * this is a strict total order and never ends in a draw.
	 *
	 * @param array{moduleId: string, className: string} $first
	 * @param array{moduleId: string, className: string} $second
	 */
	public function compareCandidates(array $first, array $second): int
	{
		return $this->candidateRank($first) <=> $this->candidateRank($second);
	}

	/**
	 * @param array{moduleId: string, className: string} $candidate
	 * @return array{0: int, 1: int, 2: string}
	 */
	private function candidateRank(array $candidate): array
	{
		return [
			$this->isCoreModule($candidate['moduleId']) ? 0 : 1,
			str_starts_with($candidate['className'], 'Bitrix\\') ? 0 : 1,
			$candidate['className'],
		];
	}

	/**
	 * Origin is decided physically, not by convention: a module id without a dot that lives in
	 * /bitrix/modules and is not shadowed by /local/modules is a kernel module; everything else is
	 * third-party and carries its module id in every tool name.
	 */
	protected function isCoreModule(string $moduleId): bool
	{
		if (!isset($this->coreModules[$moduleId]))
		{
			$documentRoot = Loader::getDocumentRoot();
			$this->coreModules[$moduleId] = !str_contains($moduleId, '.')
				&& !is_dir($documentRoot . '/local/modules/' . $moduleId)
				&& is_dir($documentRoot . '/bitrix/modules/' . $moduleId);
		}

		return $this->coreModules[$moduleId];
	}

	/**
	 * Full index without any access check.
	 *
	 * @return array<string, array{url: string, serverInfo: array, instructions?: string, tools: array<array{name: string, description: string, className: string, moduleId: string, type: string, definition: string, productGroup: string, inputSchema: object}>}>
	 */
	public function buildStructure(): array
	{
		$servers = [];

		foreach ($this->getModuleDefinitions() as $moduleId => $moduleDefinitions)
		{
			if (!Loader::includeModule($moduleId))
			{
				continue;
			}

			foreach ($moduleDefinitions->getAllDefinitions() as $type => $typeDefinitions)
			{
				foreach ($typeDefinitions as $code => $definition)
				{
					if (empty($definition->tools) || $definition->uri === null)
					{
						continue;
					}

					$productGroup = $this->publishedGroupOf((string)$moduleId, (string)$code, $definition->class);
					if ($productGroup === null)
					{
						continue;
					}

					try
					{
						$definitionInstance = $this->instantiate($definition->class);
						$definitionInstance->loadAdditionalRequiredModules();
					}
					catch (\Throwable)
					{
						continue;
					}

					$tools = [];
					foreach ($definition->tools as $toolName => $toolClassName)
					{
						if (!class_exists($toolClassName))
						{
							continue;
						}

						try
						{
							/** @var ToolContract|SubjectAwareToolContract $tool */
							$tool = $this->instantiate($toolClassName);
							$description = $tool->getFullDescription();
							$tools[] = [
								// DefinitionRegistry already sanitized this key with ToolNameFormatter and
								// ToolManager::callTool resolves by the same key. Do not reintroduce a raw
								// description name that cannot be called back (or can exceed its name limit).
								'name' => (string)$toolName,
								'description' => $description->description,
								'className' => $toolClassName,
								// Coordinates and schema stay inside the structure: the cloud index
								// keeps exposing name and description only.
								'moduleId' => (string)$moduleId,
								'type' => (string)$type,
								'definition' => (string)$code,
								'productGroup' => $productGroup->value,
								'inputSchema' => $description->inputSchema,
							];
						}
						catch (\Throwable $e)
						{
							$this->tracedLogger->error(
								'Failed to load tool {toolName} ({className}) in {moduleId}: {error}',
								[
									'toolName' => $toolName,
									'className' => $toolClassName,
									'moduleId' => $moduleId,
									'error' => $e->getMessage(),
								],
							);
							continue;
						}
					}

					if (empty($tools))
					{
						continue;
					}

					$serverKey = ltrim($definition->uri, '/');
					$server = [
						'url' => $definition->uri,
						'serverInfo' => [
							'name' => $definition->data['name'] ?? $code,
						],
						'tools' => $tools,
					];

					$instructions = $definition->data['description'] ?? null;
					if ($instructions !== null)
					{
						$server['instructions'] = $instructions;
					}

					if (isset($servers[$serverKey]))
					{
						$this->tracedLogger->warning(
							'Duplicate server key {serverKey} in index: definition {moduleId}/{type}/{code} overwrites existing entry',
							[
								'serverKey' => $serverKey,
								'moduleId' => $moduleId,
								'type' => $type,
								'code' => $code,
							],
						);
					}

					$servers[$serverKey] = $server;
				}
			}
		}

		return $servers;
	}

	/**
	 * Filters the structure by tool-level access (canList). The shape of the result is the cloud
	 * index contract: servers with name/description tools only, empty servers dropped.
	 *
	 * @param array $structure Result of buildStructure()
	 */
	public function filterByAccess(array $structure, int $userId, ?RequestSubjectDto $subject = null): array
	{
		$servers = [];
		$canListCache = [];

		foreach ($structure as $serverKey => $server)
		{
			$accessibleTools = [];
			foreach ($server['tools'] as $toolEntry)
			{
				if ($this->canList($toolEntry['className'], $userId, $subject, $canListCache))
				{
					$accessibleTools[] = [
						'name' => $toolEntry['name'],
						'description' => $toolEntry['description'],
					];
				}
			}

			if (!empty($accessibleTools))
			{
				$server['tools'] = $accessibleTools;
				$servers[$serverKey] = $server;
			}
		}

		return $servers;
	}

	/**
	 * Flat list of the tools a user may list, with the coordinates needed to call them back.
	 *
	 * @return array<int, array{moduleId: string, type: string, definition: string, productGroup: string, name: string, className: string, description: string, inputSchema: object}>
	 */
	public function build(int $userId, ?RequestSubjectDto $subject = null): array
	{
		$entries = [];
		$canListCache = [];

		foreach ($this->buildStructure() as $server)
		{
			foreach ($server['tools'] as $toolEntry)
			{
				if (!$this->canList($toolEntry['className'], $userId, $subject, $canListCache))
				{
					continue;
				}

				$entries[] = [
					'moduleId' => $toolEntry['moduleId'],
					'type' => $toolEntry['type'],
					'definition' => $toolEntry['definition'],
					'productGroup' => $toolEntry['productGroup'],
					'name' => $toolEntry['name'],
					'className' => $toolEntry['className'],
					'description' => $toolEntry['description'],
					'inputSchema' => $toolEntry['inputSchema'],
				];
			}
		}

		return $entries;
	}

	/**
	 * Resolve one flat catalog name without constructing the user-visible catalog.  A call is still
	 * checked with the very same canList rule as tools/list: a non-listable tool is indistinguishable
	 * from an unknown one.  The registry's tool key is the stable tool name contract; the full
	 * description/schema remains a tools/list-only cost.
	 *
	 * The name no longer carries a definition, so one name can have several registered coordinates
	 * behind it. This is a deliberate change of semantics: a tool is callable while *any* definition
	 * of its owning class is available, so switching one definition off no longer hides a tool that a
	 * neighbouring definition still exposes. Whether the caller may use it stays a decision of
	 * canList on the tool class, which is the same for every coordinate of that class.
	 *
	 * The owner of the name is decided by the shared candidate order, exactly as in the catalog, and
	 * only its coordinates are ever executed. A class that lost the name is unreachable even when
	 * every definition of the owner is unavailable - then the tool is simply unknown. Falling back to
	 * the loser would run an implementation the caller never saw in tools/list.
	 *
	 * The snapshot of the connection is one more predicate on the coordinate, checked with the same
	 * rule tools/list applies: a coordinate outside it is skipped like a non-listable one, and a name
	 * left without coordinates is unknown.
	 *
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids
	 * @return array{moduleId: string, type: string, definition: string, toolName: string}|null
	 */
	public function resolve(
		int $userId,
		string $name,
		?RequestSubjectDto $subject = null,
		array $accessSnapshot = [],
	): ?array
	{
		if ($name === '')
		{
			return null;
		}

		$candidates = $this->buildNameCandidates()[$name] ?? [];
		$owner = $candidates[0] ?? null;
		if ($owner === null)
		{
			return null;
		}

		$candidates = array_filter(
			$candidates,
			static fn(array $candidate): bool => $candidate['className'] === $owner['className'],
		);

		$canListCache = [];
		foreach ($candidates as $candidate)
		{
			if (!$this->isAllowedBySnapshot($candidate, $accessSnapshot))
			{
				continue;
			}

			if (!Loader::includeModule($candidate['moduleId']))
			{
				continue;
			}

			try
			{
				$definitionInstance = $this->instantiate($candidate['definitionClass']);
				$definitionInstance->loadAdditionalRequiredModules();
			}
			catch (\Throwable)
			{
				continue;
			}

			if (!$this->canList($candidate['className'], $userId, $subject, $canListCache))
			{
				continue;
			}

			return [
				'moduleId' => $candidate['moduleId'],
				'type' => $candidate['type'],
				'definition' => $candidate['definition'],
				'toolName' => $candidate['toolName'],
			];
		}

		return null;
	}

	/**
	 * Every registered coordinate, grouped by its flat name and ordered by the shared candidate
	 * order, so the first coordinate of a name is its owner. This is the single pool both the catalog
	 * and resolve() decide ownership from: deciding it from the user-visible subset instead would let
	 * an invisible owner hand its name to a class the caller must never reach.
	 *
	 * The pool is filtered by the same publication rule as buildStructure(), so the owner of a name is
	 * always a definition the external catalog really offers: an unpublished definition must not take
	 * a name away from a published one and leave the tool listed by nobody.
	 *
	 * No module is included here, but every definition left by the metadata checks is instantiated
	 * once to be asked for its product group; the instances come from the service locator, which the
	 * catalog walk goes through anyway.
	 *
	 * @return array<string, array<int, array{moduleId: string, type: string, definition: string, productGroup: string, toolName: string, className: string, definitionClass: string}>>
	 */
	public function buildNameCandidates(): array
	{
		$candidatesByName = [];

		foreach ($this->getModuleDefinitions() as $moduleId => $moduleDefinitions)
		{
			foreach ($moduleDefinitions->getAllDefinitions() as $type => $typeDefinitions)
			{
				foreach ($typeDefinitions as $code => $definition)
				{
					$productGroup = $this->publishedGroupOf((string)$moduleId, (string)$code, $definition->class);
					if ($productGroup === null)
					{
						continue;
					}

					foreach ($definition->tools as $toolName => $className)
					{
						$name = $this->buildToolName((string)$moduleId, (string)$toolName);
						$candidatesByName[$name][] = [
							'moduleId' => (string)$moduleId,
							'type' => (string)$type,
							'definition' => (string)$code,
							'productGroup' => $productGroup->value,
							'toolName' => (string)$toolName,
							'className' => (string)$className,
							'definitionClass' => $definition->class,
						];
					}
				}
			}
		}

		foreach ($candidatesByName as &$candidates)
		{
			usort($candidates, $this->compareCandidates(...));
		}
		unset($candidates);

		return $candidatesByName;
	}

	/**
	 * The single point both the flat list and the reverse resolution of a name go through, so a name
	 * is never listed without being callable. Null means the definition is not published externally.
	 *
	 * The group travels on with every coordinate it produces: ALG-02 compares it against the group
	 * the connection was granted, and reading it back from another registry projection than the one
	 * this walk uses would answer about a different set of definitions.
	 *
	 * A definition that is not a tool set is refused before the group is computed: the BI fallback of
	 * ALG-03 answers by id alone, and an agent registered under a BI id would otherwise be published.
	 *
	 * The guarantee is one-way: a tool whose getFullDescription() throws is dropped from the listing
	 * (buildStructure logs and skips it) while tools/call still reaches it, because resolution goes by
	 * coordinates and never asks for the description. Access is not bypassed by that - such a call still
	 * passes canList of the definition and the access snapshot of the connection.
	 */
	private function publishedGroupOf(string $moduleId, string $code, string $definitionClass): ?ProductGroup
	{
		try
		{
			$definition = $this->instantiate($definitionClass);
		}
		catch (\Throwable)
		{
			return null;
		}

		if (!$definition instanceof BaseToolSet)
		{
			return null;
		}

		try
		{
			return ProductGroupCatalog::groupOf($moduleId . '.' . $code, $definition);
		}
		catch (\UnexpectedValueException $e)
		{
			// A misconfigured tool set is left unpublished instead of breaking the whole catalog.
			$this->tracedLogger->error(
				'Failed to resolve the product group of tool set {code} in {moduleId}: {error}',
				[
					'code' => $code,
					'moduleId' => $moduleId,
					'error' => $e->getMessage(),
				],
			);

			return null;
		}
	}

	/**
	 * ALG-02: the connection was granted this tool set under a product group, and the set is still in
	 * that group. A set that moved is refused even when the receiving group was granted too, and a set
	 * that is no longer published carries no coordinate here at all. An empty snapshot grants nothing.
	 *
	 * The grant is the *first* group of the snapshot the set appears under, in the order the stored
	 * snapshot fixes; a later entry under another group is not a second chance. The snapshot is built
	 * with a set in exactly one group (ALG-03), so the order only decides the answer for a snapshot
	 * that repeats a set - and there the first grant is the one that was issued.
	 *
	 * @param array{moduleId: string, definition: string, productGroup: string} $coordinate
	 * @param array<string, array<int, string>> $accessSnapshot group code -> tool set ids
	 */
	public function isAllowedBySnapshot(array $coordinate, array $accessSnapshot): bool
	{
		$toolSetId = $coordinate['moduleId'] . '.' . $coordinate['definition'];

		foreach ($accessSnapshot as $groupCode => $toolSetIds)
		{
			if (in_array($toolSetId, $toolSetIds, true))
			{
				return (string)$groupCode === $coordinate['productGroup'];
			}
		}

		return false;
	}

	/**
	 * @return array<string, \Bitrix\AiAssistant\Definition\Dto\ModuleDefinitionsDto>
	 */
	protected function getModuleDefinitions(): array
	{
		return $this->toolManager->getRegistry()->getDefinitions();
	}

	/**
	 * @param array<string, bool> $cache
	 */
	private function canList(string $className, int $userId, ?RequestSubjectDto $subject, array &$cache): bool
	{
		if (isset($cache[$className]))
		{
			return $cache[$className];
		}

		try
		{
			$tool = $this->instantiate($className);
			if ($tool instanceof SubjectAwareToolContract)
			{
				$cache[$className] = $tool->canList($userId, $subject);
			}
			elseif ($tool instanceof ToolContract)
			{
				$cache[$className] = $tool->canList($userId);
			}
			else
			{
				$cache[$className] = false;
			}
		}
		catch (\Throwable $e)
		{
			$this->tracedLogger->error(
				'Failed to check canList for tool {className} (userId={userId}): {error}',
				[
					'className' => $className,
					'userId' => $userId,
					'error' => $e->getMessage(),
				],
			);
			$cache[$className] = false;
		}

		return $cache[$className];
	}

	/**
	 * The one point the walk touches the locator: the class comes from DefinitionRegistry at runtime,
	 * so there is nothing to inject - the same runtime factory ToolManager and BaseDefinition use.
	 */
	private function instantiate(string $className): object
	{
		return ServiceLocator::getInstance()->get($className);
	}
}
