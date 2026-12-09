<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Template\Fragment\Stock;

/**
 * The token of one copy of a stock fragment. A package writes the storage it creates under a code with a
 * placeholder ({@see StockFragmentCatalog::COPY_TOKEN_PLACEHOLDER}), and every preparation of an insertion
 * puts a token of its own in its place: two copies on one scheme, or a copy in a process that already has
 * a storage of the same package, never share one.
 *
 * The token is also what the barrier of the settings trusts the creation of a storage by
 * ({@see \Bitrix\Bizproc\Workflow\Template\Fragment\SettingsBarrier}): it is issued on the server for this
 * very preparation and nobody knows it in advance, so a fragment of the library cannot carry it.
 */
final class StockCopyBinding
{
	private const TOKEN_BYTES = 6;
	private const TEMPLATE_ID_TOKEN = '{=Workflow:TemplateId}';

	public function __construct(public readonly string $token)
	{
	}

	public static function issue(): self
	{
		return new self(bin2hex(random_bytes(self::TOKEN_BYTES)));
	}

	/**
	 * The placeholder of the copy replaced with the token in every string value of the nodes, at any depth.
	 * The keys are left as they are: the placeholder names no setting.
	 */
	public function apply(array $nodes): array
	{
		array_walk_recursive(
			$nodes,
			function (mixed &$value): void
			{
				if (is_string($value) && str_contains($value, StockFragmentCatalog::COPY_TOKEN_PLACEHOLDER))
				{
					$value = str_replace(StockFragmentCatalog::COPY_TOKEN_PLACEHOLDER, $this->token, $value);
				}
			},
		);

		return $nodes;
	}

	/**
	 * Whether a code of a storage carries the token of this copy in the place a package puts its placeholder:
	 * right before the per-template token, as in `BP_STOCK_MEMORY_<token>_{=Workflow:TemplateId}`. The token
	 * anywhere else in the code marks nothing.
	 */
	public function marks(string $code): bool
	{
		if ($this->token === '')
		{
			return false;
		}

		$suffix = '_' . $this->token . '_' . self::TEMPLATE_ID_TOKEN;

		return strlen($code) > strlen($suffix) && str_ends_with($code, $suffix);
	}
}
