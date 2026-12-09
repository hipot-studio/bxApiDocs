<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\App;

use Bitrix\Vibecodeconnector\Internal\Config\ModuleOptions;
use Bitrix\Vibecodeconnector\Internal\Entity\Catalog\ExternalToken;

final class AppApiKeyVersion
{
	private const OPTION = 'app_api_key_version';
	private const DEFAULT_VERSION = 1;

	public function __construct(private readonly ModuleOptions $options = new ModuleOptions())
	{
	}

	public function get(): int
	{
		return (int)$this->options->get(self::OPTION, (string)self::DEFAULT_VERSION);
	}

	public function raise(): void
	{
		$this->options->set(self::OPTION, (string)($this->get() + 1));
	}

	public function isCurrent(ExternalToken $token): bool
	{
		return $token->getKeyVersion() === $this->get();
	}
}
