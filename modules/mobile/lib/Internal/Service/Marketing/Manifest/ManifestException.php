<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Manifest;

/**
 * A node of a manifest that cannot be accepted. The message starts with the path of the node, such as
 * "steps[1].when.allOf[0].op", so the log says where the document went wrong.
 */
final class ManifestException extends \RuntimeException
{
	public function __construct(private readonly string $nodePath, string $reason)
	{
		parent::__construct($nodePath . ': ' . $reason);
	}

	public function getNodePath(): string
	{
		return $this->nodePath;
	}
}
