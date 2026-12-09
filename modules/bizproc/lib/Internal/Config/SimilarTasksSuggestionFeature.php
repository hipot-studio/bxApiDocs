<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Config;

use Bitrix\Bizproc\Public\Feature\Task\SimilarTasksSuggestionFlag;

/**
 * The single source of the rollout flag of the offer of the similar tasks: every gate of the feature reads
 * the flag through this class only, so lifting the flag is one edit and no surface of the feature is left
 * answering while the rest of it is off.
 *
 * Asked inside the request of the user only: outside one there is no current user, the rules the flag is
 * resolved by never match, and the context the answer is remembered in sticks to whoever came first. A
 * background caller that ever needs the answer passes its context explicitly.
 */
final class SimilarTasksSuggestionFeature
{
	public static function isEnabled(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(SimilarTasksSuggestionFlag::class);
	}
}
