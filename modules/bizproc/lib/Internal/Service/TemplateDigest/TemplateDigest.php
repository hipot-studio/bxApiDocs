<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateDigest;

/**
 * What the grid of AI agents needs from the body of a template, independent of its constants, ID and modules.
 */
final class TemplateDigest
{
	/**
	 * @param list<mixed> $botCodes Raw botCode properties of the bot creation activities, in tree order.
	 * @param string|null $revision Revision of the body, null for an empty body.
	 * @param list<string>|null $activeSetupConstantIds Setup constant codes, null - constants are not normalized.
	 */
	public function __construct(
		public readonly array $botCodes,
		public readonly ?string $revision,
		public readonly ?array $activeSetupConstantIds,
	)
	{
	}

	public static function empty(): self
	{
		return new self([], null, null);
	}
}
