<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Rest\V3\Attribute\McpTool;

/**
 * The tool of MCP of a route, read from the `#[McpTool]` of the action serving it.
 *
 * The schema reads the attribute by reflection for the controllers it discovers by namespace only; a route of
 * {@see \Bitrix\Crm\V2\Infrastructure\Rest\CustomController\SchemaProvider} is told about its tool by the `mcp`
 * array of its config alone. The array is built here from the attribute, so that an action marked as not exported
 * stays so, and an action without the mark is not published as a tool silently.
 */
final class ActionMcpMetadata
{
	/**
	 * @param class-string $controllerFqcn
	 * @param string $method the action without the `Action` suffix, as a route names it
	 * @return array{export: bool, toolSetCode: string, descriptionOverride: string} the `mcp` array of the route
	 * @throws \LogicException the action is not marked with `#[McpTool]`
	 */
	public static function of(
		string $controllerFqcn,
		string $method,
		string $toolSetCode,
		string $description,
	): array
	{
		$actionName = $method . 'Action';
		$attributes = method_exists($controllerFqcn, $actionName)
			? (new \ReflectionMethod($controllerFqcn, $actionName))->getAttributes(McpTool::class)
			: []
		;
		if ($attributes === [])
		{
			throw new \LogicException("{$controllerFqcn}::{$actionName}() is not marked with #[McpTool].");
		}

		/** @var McpTool $tool */
		$tool = $attributes[0]->newInstance();

		return [
			'export' => $tool->export,
			'toolSetCode' => $toolSetCode,
			'descriptionOverride' => $description,
		];
	}
}
