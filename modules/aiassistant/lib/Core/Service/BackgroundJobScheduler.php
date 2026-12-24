<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\Main\Application;

class BackgroundJobScheduler
{
	public function __construct(private readonly Application $application)
	{
	}

	public function schedule(callable $job): void
	{
		$this->application->addBackgroundJob($job);
	}
}
