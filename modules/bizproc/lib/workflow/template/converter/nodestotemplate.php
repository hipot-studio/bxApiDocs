<?php

namespace Bitrix\Bizproc\Workflow\Template\Converter;

use Bitrix\Bizproc\Internal\Entity\TemplateBlock\TemplateBlockDefinitionCollection;
use Bitrix\Bizproc\Internal\Service\TemplateBlock\TemplateBlockMaterializer;
use Bitrix\Bizproc\Public\Service\TemplateBlock\TemplateBlockInputService;
use Bitrix\Main\ArgumentException;

final class NodesToTemplate
{
	public const ROOT_NODE_TYPE = 'NodeWorkflowActivity';
	public const ROOT_NODE_NAME = 'Template';
	public const ELEMENT_TYPE = 'Type';
	public const ELEMENT_NAME = 'Name';
	public const ELEMENT_PROPERTIES = 'Properties';
	public const ELEMENT_CHILDREN = 'Children';
	public const PROPERTY_TITLE = 'Title';
	public const PROPERTY_LINKS = 'Links';
	public const LINK_DELIMITER = ':';
	private array $blocks;
	private array $connections;
	private ?array $templateBlocks;

	public static function createNodeRootActivity(array $links, array $children): array
	{
		$title = \CBPRuntime::getRuntime()->getActivityDescription(self::ROOT_NODE_TYPE)['NAME'] ?? null;

		return [
			self::ELEMENT_TYPE => self::ROOT_NODE_TYPE,
			self::ELEMENT_NAME => self::ROOT_NODE_NAME,
			self::ELEMENT_PROPERTIES => [
				self::PROPERTY_TITLE => $title,
				self::PROPERTY_LINKS => $links,
			],
			self::ELEMENT_CHILDREN => $children,
		];
	}

	/** @param ?array $templateBlocks Editor definitions; null leaves the TemplateBlocks property absent. */
	public function __construct(array $blocks, array $connections, ?array $templateBlocks = null, private readonly ?string $purpose = null)
	{
		$this->blocks = $blocks;
		$this->connections = $connections;
		$this->templateBlocks = $templateBlocks;
	}

	public function convert(): array
	{
		try
		{
			$definitions = $this->createDefinitions();
		}
		catch (ArgumentException $exception)
		{
			if (method_exists($exception, 'getErrors'))
			{
				throw $exception;
			}
			throw new class($exception->getMessage(), $exception->getParameter(), $exception) extends ArgumentException {
				public function getErrors(): array
				{
					return [['code' => in_array($this->getParameter(), ['Sources', 'Targets'], true)
						? 'TemplateBlockEndpoint' : 'TemplateBlockDefinition', 'parameter' => $this->getParameter(),
						'message' => $this->getMessage()]];
				}
			};
		}
		$materializer = new TemplateBlockMaterializer();
		$links = $this->createLinks($this->connections);
		$children = $this->convertBlocks($this->blocks);
		foreach ($children as &$child)
		{
			if ($child['Type'] === 'NodeSubWorkflowActivity' && $this->purpose !== 'transition')
			{
				$id = (string)($child['Properties']['DefinitionId'] ?? '');
				$child = $materializer->materialize(
					$child,
					$definitions->get($id),
					TemplateBlockInputService::connectedPorts($links, $child['Name']),
				);
			}
		}
		unset($child);
		$root = self::createNodeRootActivity($links, $children);
		if ($this->templateBlocks !== null)
		{
			$root[self::ELEMENT_PROPERTIES]['TemplateBlocks'] = $definitions->toArray();
		}

		return [$root];
	}

	private function convertBlocks(array $blocks): array
	{
		$children = array_values(array_filter(array_map(
			fn($child) => $this->convertNodeToActivity($child),
			$blocks,
		)));

		return $children;
	}

	private function createDefinitions(): TemplateBlockDefinitionCollection
	{
		$definitions = [];
		foreach ($this->templateBlocks ?? [] as $id => $definition)
		{
			if (
				!is_array($definition)
				|| !is_array($definition['blocks'] ?? null)
				|| !is_array($definition['connections'] ?? null)
			)
			{
				throw new ArgumentException('Invalid template block canvas definition', 'templateBlocks');
			}
			foreach ($definition['blocks'] as $block)
			{
				if (!is_array($block) || !is_array($block['activity'] ?? null) || !is_string($block['type'] ?? null))
				{
					throw new ArgumentException('Invalid template block canvas node', 'blocks');
				}
			}
			foreach ($definition['connections'] as $connection)
			{
				if (!is_array($connection))
				{
					throw new ArgumentException('Invalid template block canvas connection', 'connections');
				}
				foreach (['sourceBlockId', 'sourcePortId', 'targetBlockId', 'targetPortId'] as $key)
				{
					if (!is_string($connection[$key] ?? null))
					{
						throw new ArgumentException('Invalid template block canvas endpoint', $key);
					}
				}
			}
			$definitions[$id] = [
				'Id' => $definition['id'] ?? null,
				'Title' => $definition['title'] ?? null,
				'Children' => $this->convertBlocks($definition['blocks']),
				'Links' => $this->createLinks($definition['connections']),
				'Contract' => $definition['contract'] ?? null,
			];
			if (array_key_exists('description', $definition))
			{
				$definitions[$id]['Description'] = $definition['description'];
			}
		}

		return TemplateBlockDefinitionCollection::fromTemplate([[
			self::ELEMENT_PROPERTIES => ['TemplateBlocks' => $definitions],
		]], $this->purpose);
	}

	private function convertNodeToActivity(array $node): ?array
	{
		if (!isset($node['activity']))
		{
			return null;
		}
		$activity = $node['activity'];
		unset(
			$node['activity'],
			$node['content'],
			$node['updated'],
			$node['published'],
			$activity['ReturnProperties'],
			$activity['ContentBlock'],
		);
		$activity['Node'] = $node;

		//Todo: tempo
		if ($node['type'] === 'frame')
		{
			$activity['Type'] = 'EmptyBlockActivity';
		}

		return $activity;
	}

	private function createLinks(array $connections): array
	{
		return array_map(
			static function($connection)
			{
				return [
					$connection['sourceBlockId'] . self::LINK_DELIMITER . $connection['sourcePortId'],
					$connection['targetBlockId'] . self::LINK_DELIMITER . $connection['targetPortId'],
					$connection['createdAt'] ?? null,
				];
			},
			$connections,
		);
	}
}
