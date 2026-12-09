<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

/**
 * A valid code of the observers API. An explicit code names one user by itself (`user_N`, `group_uN`, `group_iuN`,
 * `group_suN`); any other code is resolved through \CBPHelper::extractUsers().
 *
 * @internal
 */
final class ObserverCode
{
	/**
	 * @param string $code the code normalized for the resolution: a role is lower case
	 * @param int|null $explicitUserId the user of an explicit code, null for any other
	 */
	public function __construct(
		public readonly string $code,
		public readonly bool $isExplicit,
		public readonly ?int $explicitUserId,
	)
	{
	}
}
