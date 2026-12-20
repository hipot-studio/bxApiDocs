<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

class Action
{
	private function __construct(
		public readonly string $type,
		public readonly ?string $url = null,
		public readonly ?string $code = null,
	)
	{
	}

	public static function slider(string $url): self
	{
		return new self('slider', url: $url);
	}

	public static function helpdesk(string $code): self
	{
		return new self('helpdesk', code: $code);
	}

	public static function mobileAuth(): self
	{
		return new self('mobileAuth');
	}

	public static function desktopDownload(): self
	{
		return new self('desktopDownload');
	}

	public static function open(string $url): self
	{
		return new self('open', url: $url);
	}
}
