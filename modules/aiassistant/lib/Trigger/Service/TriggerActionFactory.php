<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Trigger\Action\BaseAction;
use Psr\Container\ContainerInterface;

final class TriggerActionFactory
{
	public function __construct(
		private readonly ContainerInterface $container,
	) {}

	/**
	 * @param class-string<BaseAction> $actionClass
	 */
	public function create(string $actionClass): BaseAction
	{
		return $this->container->get($actionClass);
	}
}
