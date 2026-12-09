<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Analytics;

interface EventSenderInterface
{
	public function send(BizprocEvent $event): void;
}
