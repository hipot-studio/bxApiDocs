<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Diag\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Writes a refusal of a process control handler to its channel. The channel is on by default: the registry
 * option is not asked, the configuration of the loggers alone decides where the record goes.
 *
 * The logger of the channel is created once per process and again only when its configuration is replaced.
 */
class RefusalLogger
{
	private static ?LoggerInterface $logger = null;
	private static mixed $loggerConfiguration = null;

	/**
	 * @param array{
	 *     handlerTemplateId?: int,
	 *     triggerName?: ?string,
	 *     sourceWorkflowId?: ?string,
	 *     sourceTemplateId?: ?int,
	 *     kind?: ?string,
	 * } $context
	 */
	public function log(string $code, array $context): void
	{
		self::getLogger()?->warning(
			'Process control handler {handlerTemplateId} is refused: {code}',
			[
				'code' => $code,
				'handlerTemplateId' => $context['handlerTemplateId'] ?? null,
				'triggerName' => $context['triggerName'] ?? null,
				'sourceWorkflowId' => $context['sourceWorkflowId'] ?? null,
				'sourceTemplateId' => $context['sourceTemplateId'] ?? null,
				'kind' => $context['kind'] ?? null,
			],
		);
	}

	private static function getLogger(): ?LoggerInterface
	{
		$configuration = Configuration::getValue('loggers')[ProcessControlTrigger::LOG_CHANNEL] ?? null;
		if (self::$logger === null || $configuration !== self::$loggerConfiguration)
		{
			self::$loggerConfiguration = $configuration;
			self::$logger = (new LoggerFactory())->createById(
				ProcessControlTrigger::LOG_CHANNEL,
				[],
				isCheckEnabledFromRegistry: false,
			);
		}

		return self::$logger;
	}
}
