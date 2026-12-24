<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Common;

use Bitrix\AI\Context;
use Bitrix\AI\Engine\IEngine;
use Bitrix\AI\Engine\Cloud\ItSolution;
use Bitrix\AiAssistant\Definition\Dto\PromptSetupDto;
use Bitrix\AiAssistant\Definition\Dto\ToolDescriptionDto;
use Bitrix\AiAssistant\Definition\Tool\Contract\SubjectAwareToolContract;
use Bitrix\AiAssistant\Definition\Tool\Contract\ToolContract;
use Bitrix\AiAssistant\Definition\ToolSet\Contract\ToolProviderDefinitionInterface;
use Bitrix\AI\Payload\Prompt;
use Bitrix\AiAssistant\Request\Dto\RequestSubjectDto;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;

abstract class BaseDefinition implements BaseDefinitionInterface
{
	abstract public function canList(int $userId): bool;

	abstract public function canRun(int $userId): bool;

	/**
	 * Returns a list of module IDs this definition depends on.
	 * @return string[]
	 */
	public function getAdditionalRequiredModules(): array
	{
		return [];
	}

	public function loadAdditionalRequiredModules()
	{
		foreach ($this->getAdditionalRequiredModules() as $moduleId)
		{
			if (!Loader::includeModule($moduleId))
			{
				throw new LoaderException("Module $moduleId can't be included");
			}
		}
	}

	public function getPromptCode(): ?string
	{
		return $this->getSystemPrompt()?->promptCode;
	}

	/**
	 * @return array<string, class-string<ToolContract>>
	 */
	public function getToolMap(): array
	{
		$tools = [];

		if (!isset($this->getUsesTools()->tools))
		{
			return $tools;
		}

		foreach ($this->getUsesTools()->tools as $toolClassName)
		{
			if ($this->isValidToolClass($toolClassName))
			{
				/** @var ToolContract $tool */
				$tool = ServiceLocator::getInstance()->get($toolClassName);
				$tools[$tool->getName()] = $toolClassName;
			}
		}

		return $tools;
	}

	/**
	 * Whether the definition belongs to the internal MCP server index
	 * ({@see \Bitrix\AiAssistant\Controller\Mcp::indexAction()}). Definitions published
	 * only to the external MCP catalog return false; the external path does not use it.
	 */
	public function isVisibleInInternalIndex(): bool
	{
		return true;
	}

	public function getUri(string $moduleId): string
	{
		$type = strtolower($this->getMetadataType()->value);
		$code = $this->getCode();

		return "/$moduleId/$type/$code";
	}

	/**
	 * @return \Generator<ToolDescriptionDto>
	 */
	final public function getToolDefinitionsGenerator(int $userId, ?RequestSubjectDto $subject = null): \Generator
	{
		if (isset($this->getUsesTools()->tools))
		{
			foreach ($this->getUsesTools()->tools as $toolClassName)
			{
				if (!class_exists($toolClassName))
				{
					continue;
				}

				$tool = ServiceLocator::getInstance()->get($toolClassName);

				if ($tool instanceof SubjectAwareToolContract)
				{
					if ($tool->canList($userId, $subject))
					{
						yield $tool->getFullDescription();
					}
					continue;
				}

				if (($tool instanceof ToolContract) && $tool->canList($userId))
				{
					yield $tool->getFullDescription();
				}
			}
		}

		if ($this instanceof ToolProviderDefinitionInterface)
		{
			yield from $this->getProviderToolDefinitionsGenerator($userId, $subject);
		}
	}

	/**
	 * @return array<int, ToolDescriptionDto>
	 */
	public function getToolDefinitions(int $userId, ?RequestSubjectDto $subject = null): array
	{
		return iterator_to_array($this->getToolDefinitionsGenerator($userId, $subject), false);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getFullDescription(int $userId, ?RequestSubjectDto $subject = null): array
	{
		return array_merge(
			$this->getShortDescription(),
			[
				'canRun' => $this->canRun($userId),
				'tools' => $this->getToolDefinitions($userId, $subject),
			],
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getShortDescription(): array
	{
		return (array)$this->getMetadata();
	}

	public function getSystemPromptText(?PromptSetupDto $promptSetupDto = null): ?string
	{
		$systemPrompt = $this->getSystemPrompt();
		if ($systemPrompt === null)
		{
			return null;
		}

		return $systemPrompt->text ?? $this->renderSystemPrompt($promptSetupDto);
	}

	protected function renderSystemPrompt(?PromptSetupDto $promptSetupDto = null): ?string
	{
		if ($promptSetupDto === null)
		{
			$promptSetupDto = $this->getDefaultPromptSetup();
		}

		$prompt = new Prompt($this->getSystemPrompt()->promptCode);

		if ($promptSetupDto->engine)
		{
			$prompt->setEngine($promptSetupDto->engine);
		}

		if ($promptSetupDto->markers)
		{
			$prompt->setMarkers($promptSetupDto->markers);
		}

		if ($promptSetupDto->cost)
		{
			$prompt->setCost($promptSetupDto->cost);
		}

		return $prompt->getData();
	}

	/**
	 * @param class-string $className
	 */
	private function isValidToolClass(string $className): bool
	{
		return class_exists($className)
			&& (
				is_subclass_of($className, ToolContract::class)
				|| is_subclass_of($className, SubjectAwareToolContract::class)
			);
	}

	private function getDefaultPromptSetup(): PromptSetupDto
	{
		return new PromptSetupDto(
			$this->getDefaultEngine(),
		);
	}

	protected function getDefaultEngine(): IEngine
	{
		return new ItSolution($this->getDefaultContext());
	}

	protected function getDefaultContext(): Context
	{
		return new Context('aiassistant', 'definitions');
	}
}
