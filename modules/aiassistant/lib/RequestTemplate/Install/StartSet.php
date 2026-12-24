<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Install;

/**
 * The system records the catalog starts with: the one source both the installer and the agent of
 * the update insert from. StartSetTest checks the data, nothing checks it at install time.
 *
 * Shipped empty: the product release fills it with a migration that only adds records.
 */
final class StartSet
{
	/** @return list<array{code: string, sort: int, titles: array<string, string>}> */
	public static function clusters(): array
	{
		return [];
	}

	/**
	 * Every record names its zones explicitly with exactly one rule: 'only' lists the zones it is
	 * inserted in, 'except' the zones it is not (an empty 'except' means every zone). Zone codes are
	 * lower case. An empty list of surfaces means no limit.
	 *
	 * @return list<array{
	 *     key: string,
	 *     cluster: string,
	 *     sort: int,
	 *     zones: array{only: list<string>}|array{except: list<string>},
	 *     surfaces: list<string>,
	 *     isNew: bool,
	 *     active: bool,
	 *     recommended: bool,
	 *     texts: array<string, array{title: string, instruction: string}>,
	 * }>
	 */
	public static function items(): array
	{
		return [];
	}
}
