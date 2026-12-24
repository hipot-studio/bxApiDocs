<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Logging;

use Bitrix\AiAssistant\Config\Configuration;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Diag\FileLogger;
use Bitrix\Main\Diag\LogFormatter;
use Stringable;

class Logger extends FileLogger
{
	protected TraceIdProvider $traceIdProvider;

	public function __construct(
		Configuration $config,
	)
	{
		$fileName = $config->getValue('log_path') ?? '';
		if (!empty($fileName)) {
			$fileName = $_SERVER['DOCUMENT_ROOT'] . DIRECTORY_SEPARATOR . $fileName;
		}

		parent::__construct($fileName ?? '');
		$this->traceIdProvider = ServiceLocator::getInstance()->get(TraceIdProvider::class);
		$this->setFormatter(new LogFormatter());
	}

	public function log($level, Stringable|string $message, array $context = []): void
	{
		$context['trace-id'] = $this->traceIdProvider->getTraceId();
		parent::log($level, $message, $context);
	}
}
